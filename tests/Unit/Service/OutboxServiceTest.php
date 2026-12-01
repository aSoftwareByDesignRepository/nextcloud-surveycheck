<?php
declare(strict_types=1);

namespace OCA\SurveyCheck\Tests\Unit\Service;

use OCA\SurveyCheck\Db\Outbox;
use OCA\SurveyCheck\Db\OutboxMapper;
use OCA\SurveyCheck\Service\OptOutService;
use OCA\SurveyCheck\Service\OutboxService;
use PHPUnit\Framework\TestCase;

/**
 * Mail durability contract: nothing is lost silently, opt-out is honored at
 * enqueue, retries back off, terminal failure is terminal.
 */
final class OutboxServiceTest extends TestCase
{
	private function service(?OutboxMapper $mapper = null, ?OptOutService $optOut = null): OutboxService
	{
		return new OutboxService(
			$mapper ?? $this->createMock(OutboxMapper::class),
			$optOut ?? $this->optOut(false),
		);
	}

	private function optOut(bool $suppressed): OptOutService
	{
		$optOut = $this->createMock(OptOutService::class);
		$optOut->method('isSuppressed')->willReturn($suppressed);
		return $optOut;
	}

	public function testEnqueueSuppressedAddressWritesNothing(): void
	{
		$mapper = $this->createMock(OutboxMapper::class);
		$mapper->expects(self::never())->method('insert');
		$id = $this->service($mapper, $this->optOut(true))
			->enqueue(OutboxService::KIND_INVITE, 'a@x.de', ['survey_id' => 1], 'k1');
		self::assertNull($id);
	}

	public function testEnqueuePersistsPendingRowWithZeroAttempts(): void
	{
		$mapper = $this->createMock(OutboxMapper::class);
		$mapper->expects(self::once())->method('insert')
			->with(self::callback(static function (Outbox $row): bool {
				return $row->getStatus() === 'pending'
					&& $row->getAttempts() === 0
					&& $row->getDedupeKey() === 'k2'
					&& $row->getToEmail() === 'a@x.de';
			}))
			->willReturnCallback(static function (Outbox $row): Outbox {
				$row->setId(5);
				return $row;
			});
		$id = $this->service($mapper)->enqueue(OutboxService::KIND_INVITE, 'a@x.de', [], 'k2');
		self::assertSame(5, $id);
	}

	public function testClaimDueOnlyReturnsRowsWonByCas(): void
	{
		// Two overlapping workers both listDue the same rows; only the CAS
		// winner may send — otherwise every mail goes out twice.
		$rowA = new Outbox();
		$rowA->setId(1);
		$rowB = new Outbox();
		$rowB->setId(2);
		$mapper = $this->createMock(OutboxMapper::class);
		$mapper->method('listDue')->willReturn([$rowA, $rowB]);
		$mapper->method('claim')->willReturnCallback(
			static fn (int $id): int => $id === 1 ? 1 : 0); // row B lost the race

		$claimed = $this->service($mapper)->claimDue();
		self::assertCount(1, $claimed);
		self::assertSame(1, $claimed[0]->getId());
	}

	public function testMarkFailedRetriesWithBackoffBeforeMaxAttempts(): void
	{
		$mapper = $this->createMock(OutboxMapper::class);
		$mapper->expects(self::once())->method('markFailed')
			->with(9, 'smtp error', self::callback(static function (?\DateTime $retry): bool {
				// backoff means a FUTURE retry time, not immediate and not null
				return $retry !== null && $retry->getTimestamp() > time();
			}));
		$this->service($mapper)->markFailed(9, 'smtp error', 1);
	}

	public function testMarkFailedAtMaxAttemptsIsTerminal(): void
	{
		$mapper = $this->createMock(OutboxMapper::class);
		$mapper->expects(self::once())->method('markFailed')
			->with(9, 'smtp error', null); // null retry = terminal, never mailed again
		$this->service($mapper)->markFailed(9, 'smtp error', 5);
	}

	public function testBackoffGrowsWithAttempts(): void
	{
		$times = [];
		$mapper = $this->createMock(OutboxMapper::class);
		$mapper->method('markFailed')->willReturnCallback(
			static function (int $id, string $err, ?\DateTime $retry) use (&$times): void {
				$times[] = $retry?->getTimestamp() - time();
			});
		$svc = $this->service($mapper);
		$svc->markFailed(1, 'e', 0);
		$svc->markFailed(1, 'e', 2);
		// attempt 0 → 60s, attempt 2 → 240s: retry delay must increase
		self::assertGreaterThan($times[0], $times[1]);
	}
}
