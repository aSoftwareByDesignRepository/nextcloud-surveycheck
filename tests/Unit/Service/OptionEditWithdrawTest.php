<?php

declare(strict_types=1);

namespace OCA\SurveyCheck\Tests\Unit\Service;

use OCA\SurveyCheck\Db\AnswerMapper;
use OCA\SurveyCheck\Db\Question;
use OCA\SurveyCheck\Db\Survey;
use OCA\SurveyCheck\Db\SvcOption;
use OCA\SurveyCheck\Db\SvcOptionMapper;
use OCA\SurveyCheck\Exception\DomainException;
use OCA\SurveyCheck\Exception\ValidationException;
use OCA\SurveyCheck\Service\AuditService;
use OCA\SurveyCheck\Service\OptionService;
use OCA\SurveyCheck\Service\SanitizeService;
use PHPUnit\Framework\TestCase;

/**
 * US-027 owner edit/withdraw gates: pending always editable, approved
 * only while zero votes cast, never a row delete, votes never rewritten.
 */
final class OptionEditWithdrawTest extends TestCase
{
	/**
	 * @param list<string> $answerValues value_json rows for the question
	 * @return array{0:OptionService,1:SvcOptionMapper&\PHPUnit\Framework\MockObject\MockObject}
	 */
	private function service(array $answerValues): array
	{
		$options = $this->createMock(SvcOptionMapper::class);
		$answers = $this->createMock(AnswerMapper::class);
		$answers->method('listValuesForQuestion')->willReturn($answerValues);
		$sanitize = $this->createMock(SanitizeService::class);
		$sanitize->method('suggestionText')->willReturnCallback(
			static fn(string $text, int $max): string => trim(mb_substr($text, 0, $max)));
		$db = $this->createMock(\OCP\IDBConnection::class);
		$surveys = $this->createMock(\OCA\SurveyCheck\Db\SurveyMapper::class);
		$surveys->method('findForUpdate')->willReturn(self::survey());
		$svc = new OptionService($options, $sanitize, $this->createMock(AuditService::class), $answers, $db, $surveys, $this->createMock(\OCA\SurveyCheck\Db\QuestionMapper::class));
		return [$svc, $options];
	}

	private static function option(string $status, string $source = 'suggested'): SvcOption
	{
		$o = new SvcOption();
		$o->setId(42);
		$o->setQuestionId(9);
		$o->setSource($source);
		$o->setText('original');
		$o->setStatus($status);
		return $o;
	}

	private static function question(): Question
	{
		$q = new Question();
		$q->setId(9);
		$q->setPayloadJson((string)json_encode(['suggest' => ['max_len' => 120]]));
		return $q;
	}

	private static function survey(): Survey
	{
		$s = new Survey();
		$s->setId(7);
		return $s;
	}

	public function testVotesCastCountsChoiceBallots(): void
	{
		[$svc] = $this->service([
			(string)json_encode(['option_ids' => ['42', '43'], 'v' => 1]),
			(string)json_encode(['option_ids' => ['43'], 'v' => 1]),
		]);
		self::assertSame(1, $svc->votesCast(9, 42));
		self::assertSame(2, $svc->votesCast(9, 43));
		self::assertSame(0, $svc->votesCast(9, 44));
	}

	public function testVotesCastCountsScheduleBallots(): void
	{
		[$svc] = $this->service([
			(string)json_encode(['votes' => ['42' => 'yes', '43' => 'no'], 'v' => 1]),
		]);
		self::assertSame(1, $svc->votesCast(9, 42));
	}

	public function testVotesCastIsFailClosedWithoutAnswerMapper(): void
	{
		$svc = new OptionService(
			$this->createMock(SvcOptionMapper::class),
			$this->createMock(SanitizeService::class),
			$this->createMock(AuditService::class),
			null,
			$this->createMock(\OCP\IDBConnection::class),
			$this->createMock(\OCA\SurveyCheck\Db\SurveyMapper::class),
			$this->createMock(\OCA\SurveyCheck\Db\QuestionMapper::class));
		self::assertSame(PHP_INT_MAX, $svc->votesCast(9, 42));
	}

	public function testEditPendingSuggestionSucceeds(): void
	{
		[$svc, $options] = $this->service([]);
		$options->expects(self::once())->method('updateTextCas')
			->with(42, 'pending', 'better text', null)->willReturn(1);
		$out = $svc->editOwn(self::option('pending'), self::question(), self::survey(), 'better text', 'uid1');
		self::assertSame('better text', $out->getText());
	}

	public function testEditApprovedWithZeroVotesSucceeds(): void
	{
		[$svc, $options] = $this->service([]);
		$options->expects(self::once())->method('updateTextCas')->willReturn(1);
		$svc->editOwn(self::option('approved'), self::question(), self::survey(), 'copy edit', 'uid1');
	}

	public function testEditApprovedWithVotesIsRefusedWithMergeCopyPath(): void
	{
		[$svc, $options] = $this->service([
			(string)json_encode(['option_ids' => ['42'], 'v' => 1]),
		]);
		$options->expects(self::never())->method('updateTextCas');
		try {
			$svc->editOwn(self::option('approved'), self::question(), self::survey(), 'rewrite', 'uid1');
			self::fail('expected suggestion_locked');
		} catch (DomainException $e) {
			self::assertSame('suggestion_locked', $e->errorCode);
			self::assertSame(409, $e->httpStatus);
			// AC-2: the refusal must explain the merge/copy path.
			self::assertStringContainsString('copy', $e->getMessage());
		}
	}

	public function testEditNeverTouchesVotedTextEvenWhenCasWouldPass(): void
	{
		// Mutation guard: removing the votesCast check must fail this test.
		[$svc, $options] = $this->service([
			(string)json_encode(['votes' => ['42' => 'ifneeded'], 'v' => 1]),
		]);
		$options->expects(self::never())->method('updateTextCas');
		$this->expectException(DomainException::class);
		$svc->editOwn(self::option('approved'), self::question(), self::survey(), 'rewrite', 'uid1');
	}

	public function testEditRejectsEmptyText(): void
	{
		[$svc] = $this->service([]);
		$this->expectException(ValidationException::class);
		$svc->editOwn(self::option('pending'), self::question(), self::survey(), '   ', 'uid1');
	}

	public function testEditRejectsSeedOptions(): void
	{
		[$svc] = $this->service([]);
		try {
			$svc->editOwn(self::option('pending', 'seed'), self::question(), self::survey(), 'x', 'uid1');
			self::fail('expected not_found');
		} catch (DomainException $e) {
			// uniform-404 collapse: notFound() is a DomainException by design
			self::assertSame('not_found', $e->errorCode);
			self::assertSame(404, $e->httpStatus);
		}
	}

	public function testEditRejectsTerminalStates(): void
	{
		foreach (['removed', 'merged', 'withdrawn'] as $status) {
			[$svc] = $this->service([]);
			try {
				$svc->editOwn(self::option($status), self::question(), self::survey(), 'x', 'uid1');
				self::fail('expected state_conflict for ' . $status);
			} catch (DomainException $e) {
				self::assertSame('state_conflict', $e->errorCode);
			}
		}
	}

	public function testEditCasLossIsAConflict(): void
	{
		[$svc, $options] = $this->service([]);
		$options->method('updateTextCas')->willReturn(0); // racing moderation act won
		try {
			$svc->editOwn(self::option('pending'), self::question(), self::survey(), 'x', 'uid1');
			self::fail('expected state_conflict');
		} catch (DomainException $e) {
			self::assertSame('state_conflict', $e->errorCode);
		}
	}

	public function testEditScheduleSuggestionRequiresAndPersistsDate(): void
	{
		[$svc, $options] = $this->service([]);
		$q = self::question();
		$q->setType('suggest_schedule');
		$date = new \DateTime('2027-01-15', new \DateTimeZone('UTC'));
		$options->expects(self::once())->method('updateTextCas')
			->with(42, 'pending', 'better date label', $date)->willReturn(1);
		$out = $svc->editOwn(self::option('pending'), $q, self::survey(), 'better date label', 'uid1', $date);
		self::assertSame('2027-01-15', $out->getDateValue()?->format('Y-m-d'));
	}

	public function testEditScheduleSuggestionRejectsMissingDate(): void
	{
		[$svc] = $this->service([]);
		$q = self::question();
		$q->setType('suggest_schedule');
		$this->expectException(ValidationException::class);
		$svc->editOwn(self::option('pending'), $q, self::survey(), 'label', 'uid1');
	}

	public function testListOwnForQuestionReturnsOnlyLiveOwnedRows(): void
	{
		[$svc, $options] = $this->service([]);
		$mine = self::option('pending');
		$mine->setProposedByPart(11);
		$other = self::option('pending');
		$other->setId(43);
		$other->setProposedByPart(12);
		$withdrawn = self::option('withdrawn');
		$withdrawn->setId(44);
		$withdrawn->setProposedByPart(11);
		$options->method('listForQuestion')->willReturn([$mine, $other, $withdrawn]);
		$rows = $svc->listOwnForQuestion(self::question(), 11);
		self::assertSame([42], array_map(static fn(SvcOption $o): int => (int)$o->getId(), $rows));
	}

	public function testWithdrawPendingTransitionsToWithdrawn(): void
	{
		[$svc, $options] = $this->service([]);
		$options->expects(self::once())->method('transitionStatus')
			->with(42, 'pending', 'withdrawn')->willReturn(1);
		$svc->withdrawOwn(self::option('pending'), self::survey(), 'uid1');
	}

	public function testWithdrawApprovedWithZeroVotesSucceeds(): void
	{
		[$svc, $options] = $this->service([]);
		$options->expects(self::once())->method('transitionStatus')
			->with(42, 'approved', 'withdrawn')->willReturn(1);
		$svc->withdrawOwn(self::option('approved'), self::survey(), 'uid1');
	}

	public function testWithdrawApprovedWithVotesIsRefused(): void
	{
		[$svc, $options] = $this->service([
			(string)json_encode(['option_ids' => ['42'], 'v' => 1]),
		]);
		// The row must survive — votes are live history.
		$options->expects(self::never())->method('transitionStatus');
		try {
			$svc->withdrawOwn(self::option('approved'), self::survey(), 'uid1');
			self::fail('expected suggestion_locked');
		} catch (DomainException $e) {
			self::assertSame('suggestion_locked', $e->errorCode);
		}
	}

	public function testWithdrawIsIdempotentAgainstSecondClick(): void
	{
		// Row already withdrawn (or moderated away) → honest 409, no error dump.
		[$svc] = $this->service([]);
		try {
			$svc->withdrawOwn(self::option('withdrawn'), self::survey(), 'uid1');
			self::fail('expected state_conflict');
		} catch (DomainException $e) {
			self::assertSame('state_conflict', $e->errorCode);
		}
	}
}
