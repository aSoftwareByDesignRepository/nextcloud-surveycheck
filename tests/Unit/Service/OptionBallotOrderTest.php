<?php

declare(strict_types=1);

namespace OCA\SurveyCheck\Tests\Unit\Service;

use OCA\SurveyCheck\Db\Question;
use OCA\SurveyCheck\Db\SvcOption;
use OCA\SurveyCheck\Db\SvcOptionMapper;
use OCA\SurveyCheck\Service\AuditService;
use OCA\SurveyCheck\Service\OptionService;
use OCA\SurveyCheck\Service\SanitizeService;
use PHPUnit\Framework\TestCase;

/** NN-14 suggestion-pool ballot ordering and pin_seed contract. */
final class OptionBallotOrderTest extends TestCase
{
	/**
	 * @param list<SvcOption> $rows
	 * @return array{0:OptionService,1:SvcOptionMapper&\PHPUnit\Framework\MockObject\MockObject}
	 */
	private function service(array $rows): array
	{
		$options = $this->createMock(SvcOptionMapper::class);
		$options->method('listApproved')->willReturn($rows);
		$sanitize = $this->createMock(SanitizeService::class);
		$sanitize->method('suggestionText')->willReturnCallback(
			static fn(string $text): string => trim($text));
		$svc = new OptionService($options, $sanitize, $this->createMock(AuditService::class), null, $this->createMock(\OCP\IDBConnection::class), $this->createMock(\OCA\SurveyCheck\Db\SurveyMapper::class), $this->createMock(\OCA\SurveyCheck\Db\QuestionMapper::class));
		return [$svc, $options];
	}

	private static function question(): Question
	{
		$q = new Question();
		$q->setId(9);
		return $q;
	}

	private static function option(int $id, string $source, int $pinned, int $ord): SvcOption
	{
		$o = new SvcOption();
		$o->setId($id);
		$o->setQuestionId(9);
		$o->setSource($source);
		$o->setText('option ' . $id);
		$o->setStatus('approved');
		$o->setPinned($pinned);
		$o->setOrd($ord);
		return $o;
	}

	/** @param list<SvcOption> $rows @return list<int> */
	private static function ids(array $rows): array
	{
		return array_map(static fn(SvcOption $o): int => (int)$o->getId(), $rows);
	}

	public function testUnpinnedOrderIsDeterministicPerRespondentAndNotInsertionOrder(): void
	{
		$rows = [
			self::option(101, 'suggested', 0, 0),
			self::option(102, 'suggested', 0, 0),
			self::option(103, 'suggested', 0, 0),
			self::option(104, 'suggested', 0, 0),
		];
		[$svc] = $this->service($rows);

		$alpha = self::ids($svc->ballotOrder(self::question(), 'alpha', false));
		self::assertSame([102, 103, 104, 101], $alpha);
		self::assertSame($alpha, self::ids($svc->ballotOrder(self::question(), 'alpha', false)));
		self::assertSame([102, 104, 101, 103], self::ids($svc->ballotOrder(self::question(), 'beta', false)));
		self::assertNotSame([101, 102, 103, 104], $alpha);
	}

	public function testPinnedSeedsAreFirstInAuthorOrderAndLegacySeedRowsAreCovered(): void
	{
		$rows = [
			self::option(101, 'suggested', 0, 0),
			// pinned=0 models rows created before seedOptions wrote the flag;
			// source=seed must still honor pin_seed for those existing rows.
			self::option(103, 'seed', 0, 0),
			self::option(102, 'seed', 1, 1),
			self::option(104, 'suggested', 0, 0),
		];
		[$svc] = $this->service($rows);

		self::assertSame([103, 102, 104, 101],
			self::ids($svc->ballotOrder(self::question(), 'alpha', true)));
	}

	public function testPinSeedFalseLeavesSeedsInsideTheFairShuffle(): void
	{
		$rows = [
			self::option(101, 'suggested', 0, 0),
			self::option(102, 'seed', 0, 0),
			self::option(103, 'seed', 0, 1),
			self::option(104, 'suggested', 0, 0),
		];
		[$svc] = $this->service($rows);

		self::assertSame([104, 102, 103, 101],
			self::ids($svc->ballotOrder(self::question(), 'gamma', false)));
	}

	public function testSeedOptionsPersistPinnedFlagFromQuestionConfig(): void
	{
		foreach ([true, false] as $pinSeeds) {
			$options = $this->createMock(SvcOptionMapper::class);
			$inserted = [];
			$options->expects(self::exactly(2))->method('insert')
				->willReturnCallback(static function (SvcOption $row) use (&$inserted): SvcOption {
					$inserted[] = $row;
					return $row;
				});
			$sanitize = $this->createMock(SanitizeService::class);
			$sanitize->method('suggestionText')->willReturnArgument(0);
			$svc = new OptionService($options, $sanitize, $this->createMock(AuditService::class), null, $this->createMock(\OCP\IDBConnection::class), $this->createMock(\OCA\SurveyCheck\Db\SurveyMapper::class), $this->createMock(\OCA\SurveyCheck\Db\QuestionMapper::class));
			$q = self::question();
			$q->setPayloadJson((string)json_encode(['suggest' => ['pin_seed' => $pinSeeds]]));

			$svc->seedOptions($q, ['first', 'second']);

			self::assertSame($pinSeeds ? [1, 1] : [0, 0],
				array_map(static fn(SvcOption $row): int => $row->getPinned(), $inserted));
			self::assertSame([0, 1],
				array_map(static fn(SvcOption $row): int => $row->getOrd(), $inserted));
		}
	}
}
