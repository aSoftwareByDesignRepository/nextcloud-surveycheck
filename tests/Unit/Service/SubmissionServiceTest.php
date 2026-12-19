<?php

declare(strict_types=1);

namespace OCA\SurveyCheck\Tests\Unit\Service;

use OCA\SurveyCheck\Db\AnswerMapper;
use OCA\SurveyCheck\Db\InvitationMapper;
use OCA\SurveyCheck\Db\ParticipationMapper;
use OCA\SurveyCheck\Db\QuestionMapper;
use OCA\SurveyCheck\Db\ResponseMapper;
use OCA\SurveyCheck\Db\Survey;
use OCA\SurveyCheck\Db\SurveyMapper;
use OCA\SurveyCheck\Db\SvcOptionMapper;
use OCA\SurveyCheck\Service\AuditService;
use OCA\SurveyCheck\Service\IdempotencyService;
use OCA\SurveyCheck\Service\QuestionTypeRegistry;
use OCA\SurveyCheck\Service\SubmissionContext;
use OCA\SurveyCheck\Service\SubmissionService;
use OCA\SurveyCheck\Service\SurveyService;
use OCA\SurveyCheck\Service\VotingCodeService;
use OCP\IDBConnection;
use PHPUnit\Framework\TestCase;

final class SubmissionServiceTest extends TestCase
{
	private array $dependencies = [];

	private function dependency(string $class): \PHPUnit\Framework\MockObject\MockObject
	{
		return $this->dependencies[$class] ??= $this->createMock($class);
	}

	public function testUS034ReceiptLookupIsScopedToSurveyCredentialAndClientKey(): void
	{
		$keys = [];
		$idem = $this->createMock(IdempotencyService::class);
		$idem->expects(self::exactly(5))->method('lookup')->willReturnCallback(
			static function (string $key) use (&$keys): int {
				$keys[] = $key;
				return 73;
			});
		$db = $this->createMock(IDBConnection::class);
		$db->expects(self::never())->method('beginTransaction');
		$service = $this->service($db, $idem);
		foreach ([[7, 'alice', 'retry'], [7, 'alice', 'retry'], [8, 'alice', 'retry'],
			[7, 'bob', 'retry'], [7, 'alice', 'different']] as [$id, $credential, $clientKey]) {
			$survey = new Survey();
			$survey->setId($id);
			self::assertSame(['response_id' => 73, 'amended' => false, 'replayed' => true],
				$service->submit($survey, [], $clientKey, new SubmissionContext(credentialHash: $credential)));
		}
		self::assertSame($keys[0], $keys[1]);
		self::assertCount(4, array_unique($keys));
		self::assertSame(64, strlen($keys[0]));
		self::assertStringNotContainsString('alice', $keys[0]);
	}

	public function testMissingCredentialCannotLookUpAReceipt(): void
	{
		$db = $this->createMock(IDBConnection::class);
		$idem = $this->createMock(IdempotencyService::class);
		$idem->expects(self::never())->method('lookup');
		$db->expects(self::never())->method('beginTransaction');
		$this->expectException(\OCA\SurveyCheck\Exception\ValidationException::class);
		$this->service($db, $idem)->submit(new Survey(), [], 'retry', new SubmissionContext());
	}

	public function testUS034ConcurrentClaimRollsBackBeforeReadingWinningReceipt(): void
	{
		$order = [];
		$db = $this->createMock(IDBConnection::class);
		$db->expects(self::once())->method('beginTransaction');
		$db->expects(self::never())->method('commit');
		$db->expects(self::once())->method('rollBack')->willReturnCallback(static function () use (&$order): void {
			$order[] = 'rollback';
		});
		$error = $this->createMock(\OCP\DB\Exception::class);
		$error->method('getReason')->willReturn(\OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION);
		$idem = $this->createMock(IdempotencyService::class);
		$idem->expects(self::exactly(3))->method('lookup')->willReturnCallback(static function () use (&$order): ?int {
			$order[] = 'lookup';
			return count($order) < 3 ? null : 91;
		});
		$idem->expects(self::once())->method('store')->with(self::anything(), 'submit', 92)->willThrowException($error);
		$responses = $this->createMock(ResponseMapper::class);
		$responses->expects(self::once())->method('insert')->willReturnCallback(static function ($response) {
			$response->setId(92);
			return $response;
		});
		$survey = new Survey();
		$survey->setId(7);
		$survey->setStatus('open');
		$survey->setTier('anonymous');
		$this->dependency(SurveyMapper::class)->method('findForUpdate')->willReturn($survey);
		$this->dependency(SurveyMapper::class)->method('recordResponse')->willReturn(1);
		try {
			$result = $this->service($db, $idem, $responses)->submit($survey, [], 'retry',
				new SubmissionContext(openLinkKey: 'a:ballot', shareLinkId: 3, credentialHash: 'credential'));
		} catch (\Throwable $failure) {
			self::fail('A concurrent claim must replay after rollback: ' . get_class($failure));
		}
		self::assertSame(['response_id' => 91, 'amended' => false, 'replayed' => true], $result);
		self::assertSame(['lookup', 'lookup', 'rollback', 'lookup'], $order);
	}

	public function testConcurrentRetryRechecksReceiptAfterAcquiringSurveyLock(): void
	{
		$survey = $this->openSurvey();
		$db = $this->createMock(IDBConnection::class);
		$db->expects(self::once())->method('commit');
		$db->expects(self::never())->method('rollBack');
		$idem = $this->createMock(IdempotencyService::class);
		$idem->expects(self::exactly(2))->method('lookup')->willReturnOnConsecutiveCalls(null, 31);
		$idem->expects(self::never())->method('store');
		$this->dependency(SurveyMapper::class)->expects(self::once())->method('findForUpdate')->willReturn($survey);
		$this->dependency(ResponseMapper::class)->expects(self::never())->method('insert');
		$result = $this->service($db, $idem)->submit($survey, [], 'retry',
			new SubmissionContext(openLinkKey: 'a:ballot', shareLinkId: 3, credentialHash: 'credential'));
		self::assertSame(['response_id' => 31, 'amended' => false, 'replayed' => true], $result);
	}

	public function testCloseAfterControllerResolutionRejectsBeforeAnyBallotWrite(): void
	{
		$stale = $this->openSurvey();
		$fresh = clone $stale;
		$fresh->setStatus('closed');
		$db = $this->createMock(IDBConnection::class);
		$db->expects(self::once())->method('beginTransaction');
		$db->expects(self::once())->method('rollBack');
		$db->expects(self::never())->method('commit');
		$this->dependency(SurveyMapper::class)->expects(self::once())->method('findForUpdate')->with(7)->willReturn($fresh);
		$this->dependency(ResponseMapper::class)->expects(self::never())->method('insert');
		$this->dependency(QuestionMapper::class)->expects(self::never())->method('listForSurvey');
		$this->expectException(\OCA\SurveyCheck\Exception\DomainException::class);
		$this->service($db, $this->createMock(IdempotencyService::class))->submit($stale, [], null,
			new SubmissionContext(openLinkKey: 'a:ballot', shareLinkId: 3, credentialHash: 'link'));
	}

	public function testChangedPrivacyTierRequiresAFreshBallotContext(): void
	{
		$stale = $this->openSurvey();
		$fresh = clone $stale;
		$fresh->setTier('identified');
		$db = $this->createMock(IDBConnection::class);
		$db->expects(self::once())->method('rollBack');
		$db->expects(self::never())->method('commit');
		$this->dependency(SurveyMapper::class)->method('findForUpdate')->willReturn($fresh);
		$this->dependency(ResponseMapper::class)->expects(self::never())->method('insert');
		try {
			$this->service($db, $this->createMock(IdempotencyService::class))->submit($stale, [], null,
				new SubmissionContext(openLinkKey: 'a:ballot', shareLinkId: 3, credentialHash: 'credential'));
			self::fail('Changed privacy terms require reloading the ballot context.');
		} catch (\OCA\SurveyCheck\Exception\DomainException $error) {
			self::assertSame('state_conflict', $error->errorCode);
		}
	}

	public function testDeletedSurveyCannotReceiveAnOrphanBallot(): void
	{
		$db = $this->createMock(IDBConnection::class);
		$db->expects(self::once())->method('rollBack');
		$this->dependency(SurveyMapper::class)->expects(self::once())->method('findForUpdate')->willReturn(null);
		$this->dependency(ResponseMapper::class)->expects(self::never())->method('insert');
		$this->expectException(\OCA\SurveyCheck\Exception\DomainException::class);
		$this->service($db, $this->createMock(IdempotencyService::class))->submit($this->openSurvey(), [], null,
			new SubmissionContext(openLinkKey: 'a:ballot', shareLinkId: 3, credentialHash: 'link'));
	}

	public function testUS062AmendmentKeepsOneLiveBallotAndDoesNotIncreaseTurnout(): void
	{
		$survey = $this->openSurvey();
		$survey->setAllowChange(1);
		$p = new \OCA\SurveyCheck\Db\Participation();
		$p->setId(5);
		$p->setSurveyId(7);
		$p->setStatus('answered');
		$p->setRespondentKey('ah:respondent');
		$prior = new \OCA\SurveyCheck\Db\Response();
		$prior->setId(41);
		$db = $this->createMock(IDBConnection::class);
		$db->expects(self::once())->method('commit');
		$db->expects(self::never())->method('rollBack');
		$this->dependency(SurveyMapper::class)->method('findForUpdate')->willReturn($survey);
		$this->dependency(SurveyMapper::class)->expects(self::never())->method('recordResponse');
		$this->dependency(ParticipationMapper::class)->method('find')->with(5)->willReturn($p);
		$this->dependency(ParticipationMapper::class)->expects(self::once())->method('reopenForAmend')->with(5)->willReturn(1);
		$this->dependency(ParticipationMapper::class)->method('claimAnswered')->willReturn(1);
		$this->dependency(ResponseMapper::class)->method('findLiveByHandle')->with(7, hash('sha256', 'svc-amend-key-v1|change-key'))->willReturn($prior);
		$this->dependency(ResponseMapper::class)->expects(self::once())->method('insert')->willReturnCallback(static function ($r) {
			self::assertNull($r->getIdentityKey());
			$r->setId(42);
			return $r;
		});
		$this->dependency(ResponseMapper::class)->expects(self::once())->method('markSuperseded')->with(41, 42, self::anything())->willReturn(1);
		$result = $this->service($db, $this->createMock(IdempotencyService::class))->submit($survey, [], null,
			new SubmissionContext(participation: $p, respondentKey: 'ah:respondent', credentialHash: 'credential', amendKey: 'change-key'));
		self::assertSame(['response_id' => 42, 'amended' => true, 'replayed' => false], $result);
	}

	public function testStalePendingParticipationUsesCurrentAnsweredState(): void
	{
		$survey = $this->openSurvey();
		$stale = new \OCA\SurveyCheck\Db\Participation();
		$stale->setId(5);
		$stale->setSurveyId(7);
		$stale->setRespondentKey('ah:respondent');
		$stale->setStatus('pending');
		$fresh = clone $stale;
		$fresh->setStatus('answered');
		$db = $this->createMock(IDBConnection::class);
		$db->expects(self::once())->method('rollBack');
		$this->dependency(SurveyMapper::class)->method('findForUpdate')->willReturn($survey);
		$this->dependency(ParticipationMapper::class)->method('find')->willReturn($fresh);
		$this->dependency(ParticipationMapper::class)->expects(self::never())->method('claimAnswered');
		$this->dependency(ResponseMapper::class)->expects(self::never())->method('insert');
		$this->expectException(\OCA\SurveyCheck\Exception\DomainException::class);
		$this->service($db, $this->createMock(IdempotencyService::class))->submit($survey, [], null,
			new SubmissionContext(participation: $stale, credentialHash: 'credential'));
	}

	public function testMissingPriorBallotCannotTurnAnAmendmentIntoANewVote(): void
	{
		$this->assertAmendmentConflict(false);
	}

	public function testFailedSupersedeRollsBackTheNewBallot(): void
	{
		$this->assertAmendmentConflict(true);
	}

	private function assertAmendmentConflict(bool $hasPrior): void
	{
		$survey = $this->openSurvey();
		$survey->setAllowChange(1);
		$p = new \OCA\SurveyCheck\Db\Participation();
		$p->setId(5);
		$p->setSurveyId(7);
		$p->setStatus('answered');
		$p->setRespondentKey('ah:respondent');
		$prior = new \OCA\SurveyCheck\Db\Response();
		$prior->setId(41);
		$db = $this->createMock(IDBConnection::class);
		$db->expects(self::once())->method('rollBack');
		$db->expects(self::never())->method('commit');
		$this->dependency(SurveyMapper::class)->method('findForUpdate')->willReturn($survey);
		$this->dependency(SurveyMapper::class)->expects(self::never())->method('recordResponse');
		$this->dependency(ParticipationMapper::class)->method('find')->willReturn($p);
		$this->dependency(ParticipationMapper::class)->method('reopenForAmend')->willReturn(1);
		$this->dependency(ParticipationMapper::class)->method('claimAnswered')->willReturn(1);
		$this->dependency(ResponseMapper::class)->method('findLiveByHandle')->willReturn($hasPrior ? $prior : null);
		$this->dependency(ResponseMapper::class)->expects($hasPrior ? self::once() : self::never())->method('insert')->willReturnCallback(static function ($r) {
			$r->setId(42);
			return $r;
		});
		$this->dependency(ResponseMapper::class)->expects($hasPrior ? self::once() : self::never())->method('markSuperseded')->willReturn(0);
		try {
			$this->service($db, $this->createMock(IdempotencyService::class))->submit($survey, [], null,
				new SubmissionContext(participation: $p, credentialHash: 'credential', amendKey: 'change-key'));
			self::fail('An amendment must atomically replace an existing live ballot.');
		} catch (\OCA\SurveyCheck\Exception\DomainException $error) {
			self::assertSame($hasPrior ? 'state_conflict' : 'amend_key_invalid', $error->errorCode);
		}
	}

	public function testNonAnonymousMissingPriorBallotCannotBecomeANewVote(): void
	{
		$survey = $this->openSurvey();
		$survey->setTier('confidential');
		$survey->setAllowChange(1);
		$p = new \OCA\SurveyCheck\Db\Participation();
		$p->setId(5);
		$p->setSurveyId(7);
		$p->setStatus('answered');
		$p->setRespondentKey('ah:respondent');
		$db = $this->createMock(IDBConnection::class);
		$db->expects(self::once())->method('rollBack');
		$this->dependency(SurveyMapper::class)->method('findForUpdate')->willReturn($survey);
		$this->dependency(ParticipationMapper::class)->method('find')->willReturn($p);
		$this->dependency(ParticipationMapper::class)->method('reopenForAmend')->willReturn(1);
		$this->dependency(ParticipationMapper::class)->method('claimAnswered')->willReturn(1);
		$this->dependency(ResponseMapper::class)->method('findLiveByIdentity')->with(7, 'ah:respondent')->willReturn(null);
		$this->dependency(ResponseMapper::class)->expects(self::never())->method('insert');
		try {
			$this->service($db, $this->createMock(IdempotencyService::class))->submit($survey, [], null,
				new SubmissionContext(participation: $p, respondentKey: 'ah:respondent', credentialHash: 'credential'));
			self::fail('A missing confidential prior ballot must not become a second vote.');
		} catch (\OCA\SurveyCheck\Exception\DomainException $error) {
			self::assertSame('state_conflict', $error->errorCode);
		}
	}

	public function testQuorumCloseHappensBeforeBallotCommit(): void
	{
		$this->assertQuorumSubmission(false);
	}

	public function testQuorumCloseFailureRollsBackInsteadOfAcceptingAnotherBallot(): void
	{
		$this->assertQuorumSubmission(true);
	}

	private function assertQuorumSubmission(bool $failClose): void
	{
		$survey = $this->openSurvey();
		$survey->setQuorumCount(1);
		$fresh = clone $survey;
		$fresh->setResponseCount(1);
		$committed = false;
		$db = $this->createMock(IDBConnection::class);
		$db->expects($failClose ? self::never() : self::once())->method('commit')->willReturnCallback(static function () use (&$committed): void {
			$committed = true;
		});
		$db->expects($failClose ? self::once() : self::never())->method('rollBack');
		$this->dependency(SurveyMapper::class)->method('findForUpdate')->willReturn($survey);
		$this->dependency(SurveyMapper::class)->method('find')->willReturn($fresh);
		$this->dependency(SurveyMapper::class)->method('recordResponse')->willReturn(1);
		$this->dependency(ResponseMapper::class)->method('insert')->willReturnCallback(static function ($r) {
			$r->setId(42);
			return $r;
		});
		$this->dependency(SurveyService::class)->expects(self::once())->method('transition')
			->with($fresh, ['open'], 'closed', 'system')->willReturnCallback(static function () use (&$committed, $failClose): void {
				self::assertFalse($committed, 'The survey must close while the ballot transaction still owns its lock.');
				if ($failClose) {
					throw new \OCA\SurveyCheck\Exception\DomainException('audit_busy', 'Retry later.', 503);
				}
			});
		try {
			$result = $this->service($db, $this->createMock(IdempotencyService::class))->submit($survey, [], null,
				new SubmissionContext(openLinkKey: 'a:ballot', shareLinkId: 3, credentialHash: 'link'));
			self::assertFalse($failClose, 'A failed close must not commit a ballot.');
			self::assertSame(42, $result['response_id']);
		} catch (\OCA\SurveyCheck\Exception\DomainException $error) {
			self::assertTrue($failClose);
			self::assertSame('audit_busy', $error->errorCode);
		}
	}

	public function testMissingRequiredAnswerRejectsBeforeAnyBallotWrite(): void
	{
		$question = $this->question(11, 'text_short', 1, '{"max_len":100}');
		$db = $this->createMock(IDBConnection::class);
		$db->expects(self::once())->method('rollBack');
		$db->expects(self::never())->method('commit');
		$this->dependency(SurveyMapper::class)->method('findForUpdate')->willReturn($this->openSurvey());
		$this->dependency(QuestionMapper::class)->method('listForSurvey')->willReturn([$question]);
		$this->dependency(ResponseMapper::class)->expects(self::never())->method('insert');
		$this->expectException(\OCA\SurveyCheck\Exception\ValidationException::class);
		$this->service($db, $this->createMock(IdempotencyService::class), null, $this->realTypes())
			->submit($this->openSurvey(), [], null,
				new SubmissionContext(openLinkKey: 'a:ballot', shareLinkId: 3, credentialHash: 'link'));
	}

	public function testInfoQuestionNeverStoresAnAnswerAndAnonymousResponseCarriesNoIdentityOrExactTime(): void
	{
		$question = $this->question(11, 'info', 0, '{"body":"read me"}');
		$db = $this->createMock(IDBConnection::class);
		$db->expects(self::once())->method('commit');
		$this->dependency(SurveyMapper::class)->method('findForUpdate')->willReturn($this->openSurvey());
		$this->dependency(SurveyMapper::class)->method('recordResponse')->willReturn(1);
		$this->dependency(QuestionMapper::class)->method('listForSurvey')->willReturn([$question]);
		$this->dependency(ResponseMapper::class)->expects(self::once())->method('insert')->willReturnCallback(static function ($response) {
			self::assertNull($response->getIdentityKey());
			self::assertNull($response->getSubmittedAt());
			$response->setId(42);
			return $response;
		});
		$this->dependency(AnswerMapper::class)->expects(self::never())->method('insert');
		$this->dependency(ParticipationMapper::class)->expects(self::once())->method('insert');
		$result = $this->service($db, $this->createMock(IdempotencyService::class), null, $this->realTypes())
			->submit($this->openSurvey(), [11 => ['text' => 'must not persist']], null,
				new SubmissionContext(openLinkKey: 'a:ballot', shareLinkId: 3, credentialHash: 'link'));
		self::assertSame(['response_id' => 42, 'amended' => false, 'replayed' => false], $result);
	}

	public function testSkippedOptionalTextPostsAnEmptyShellAndIsTreatedAsUnanswered(): void
	{
		// A blank optional control still posts (text: '', date: '', dropdown: '').
		// That must be "not answered", never an invalid-answer rejection.
		$question = $this->question(11, 'text_short', 0, '{}');
		$db = $this->createMock(IDBConnection::class);
		$db->expects(self::once())->method('commit');
		$this->dependency(SurveyMapper::class)->method('findForUpdate')->willReturn($this->openSurvey());
		$this->dependency(SurveyMapper::class)->method('recordResponse')->willReturn(1);
		$this->dependency(QuestionMapper::class)->method('listForSurvey')->willReturn([$question]);
		$this->dependency(ResponseMapper::class)->expects(self::once())->method('insert')->willReturnCallback(static function ($response) {
			$response->setId(43);
			return $response;
		});
		$this->dependency(AnswerMapper::class)->expects(self::never())->method('insert');
		$this->dependency(ParticipationMapper::class)->expects(self::once())->method('insert');
		$result = $this->service($db, $this->createMock(IdempotencyService::class), null, $this->realTypes())
			->submit($this->openSurvey(), [11 => ['text' => '']], null,
				new SubmissionContext(openLinkKey: 'a:ballot', shareLinkId: 3, credentialHash: 'link'));
		self::assertSame(43, $result['response_id']);
	}

	public function testSuggestChoiceRejectsAnOptionOutsideTheApprovedPoolBeforeWriting(): void
	{
		$question = $this->question(11, 'suggest_choice', 1, '{"suggest":{"vote_mode":"multi"}}');
		$approved = new \OCA\SurveyCheck\Db\SvcOption();
		$approved->setId(20);
		$db = $this->createMock(IDBConnection::class);
		$db->expects(self::once())->method('rollBack');
		$this->dependency(SurveyMapper::class)->method('findForUpdate')->willReturn($this->openSurvey());
		$this->dependency(QuestionMapper::class)->method('listForSurvey')->willReturn([$question]);
		$this->dependency(SvcOptionMapper::class)->method('listApproved')->with(11)->willReturn([$approved]);
		$this->dependency(ResponseMapper::class)->expects(self::never())->method('insert');
		$this->expectException(\OCA\SurveyCheck\Exception\ValidationException::class);
		$this->service($db, $this->createMock(IdempotencyService::class), null, $this->realTypes())
			->submit($this->openSurvey(), [11 => ['option_ids' => ['99']]], null,
				new SubmissionContext(openLinkKey: 'a:ballot', shareLinkId: 3, credentialHash: 'link'));
	}

	private function question(int $id, string $type, int $required, string $payload): \OCA\SurveyCheck\Db\Question
	{
		$q = new \OCA\SurveyCheck\Db\Question();
		$q->setId($id);
		$q->setSurveyId(7);
		$q->setType($type);
		$q->setTitle('Question');
		$q->setRequired($required);
		$q->setPayloadJson($payload);
		return $q;
	}

	private function realTypes(): QuestionTypeRegistry
	{
		return new QuestionTypeRegistry(new \OCA\SurveyCheck\Service\SanitizeService());
	}

	private function openSurvey(): Survey
	{
		$survey = new Survey();
		$survey->setId(7);
		$survey->setStatus('open');
		$survey->setTier('anonymous');
		$survey->setAllowChange(0);
		return $survey;
	}

	private function service(IDBConnection $db, IdempotencyService $idem, ?ResponseMapper $responses = null, ?QuestionTypeRegistry $types = null): SubmissionService
	{
		return new SubmissionService(
			$db,
			$this->dependency(SurveyMapper::class),
			$this->dependency(QuestionMapper::class),
			$responses ?? $this->dependency(ResponseMapper::class),
			$this->dependency(AnswerMapper::class),
			$this->dependency(ParticipationMapper::class),
			$this->dependency(InvitationMapper::class),
			$this->dependency(SvcOptionMapper::class),
			$types ?? $this->dependency(QuestionTypeRegistry::class),
			$idem,
			$this->dependency(VotingCodeService::class),
			$this->dependency(AuditService::class),
			$this->dependency(SurveyService::class),
			$this->dependency(\OCA\SurveyCheck\Service\OutboxService::class),
			$this->dependency(\OCP\IUserManager::class),
		);
	}
}
