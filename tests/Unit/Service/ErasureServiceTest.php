<?php
declare(strict_types=1);

namespace OCA\SurveyCheck\Tests\Unit\Service;

use OCA\SurveyCheck\Db\AlertRuleMapper;
use OCA\SurveyCheck\Db\AssignmentMapper;
use OCA\SurveyCheck\Db\DraftMapper;
use OCA\SurveyCheck\Db\Invitation;
use OCA\SurveyCheck\Db\InvitationMapper;
use OCA\SurveyCheck\Db\OutcomeMapper;
use OCA\SurveyCheck\Db\OutboxMapper;
use OCA\SurveyCheck\Db\Participation;
use OCA\SurveyCheck\Db\ParticipationMapper;
use OCA\SurveyCheck\Db\QuestionMapper;
use OCA\SurveyCheck\Db\Response;
use OCA\SurveyCheck\Db\ResponseMapper;
use OCA\SurveyCheck\Db\ShareLinkMapper;
use OCA\SurveyCheck\Db\Survey;
use OCA\SurveyCheck\Db\SurveyAclMapper;
use OCA\SurveyCheck\Db\SurveyMapper;
use OCA\SurveyCheck\Db\SvcOptionMapper;
use OCA\SurveyCheck\Db\TrigEventMapper;
use OCA\SurveyCheck\Db\TriggerMapper;
use OCA\SurveyCheck\Db\VoteCodeMapper;
use OCA\SurveyCheck\Service\AuditService;
use OCA\SurveyCheck\Service\ErasureService;
use OCA\SurveyCheck\Service\ParticipationService;
use OCP\IDBConnection;
use PHPUnit\Framework\TestCase;

/**
 * GDPR erasure correctness: pending rows are deleted, answered rows are
 * scrubbed (never deleted — turnout math depends on them), tier-derived
 * keys are recomputed, and delivery/mail identity leaves with the person.
 */
final class ErasureServiceTest extends TestCase
{
	private function service(array $o): ErasureService
	{
		return new ErasureService(
			$o['participations'] ?? $this->createMock(ParticipationMapper::class),
			$o['invitations'] ?? $this->createMock(InvitationMapper::class),
			$o['responses'] ?? $this->createMock(ResponseMapper::class),
			$o['answers'] ?? $this->createMock(\OCA\SurveyCheck\Db\AnswerMapper::class),
			$o['aiJobs'] ?? $this->createMock(\OCA\SurveyCheck\Db\AiJobMapper::class),
			$o['drafts'] ?? $this->createMock(DraftMapper::class),
			$o['surveys'] ?? $this->createMock(SurveyMapper::class),
			$o['questions'] ?? $this->createMock(QuestionMapper::class),
			$o['options'] ?? $this->createMock(SvcOptionMapper::class),
			$o['assignments'] ?? $this->createMock(AssignmentMapper::class),
			$o['acl'] ?? $this->createMock(SurveyAclMapper::class),
			$o['links'] ?? $this->createMock(ShareLinkMapper::class),
			$o['codes'] ?? $this->createMock(VoteCodeMapper::class),
			$o['triggers'] ?? $this->createMock(TriggerMapper::class),
			$o['trigEvents'] ?? $this->createMock(TrigEventMapper::class),
			$o['alertRules'] ?? $this->createMock(AlertRuleMapper::class),
			$o['outcomes'] ?? $this->createMock(OutcomeMapper::class),
			$o['outbox'] ?? $this->createMock(OutboxMapper::class),
			$o['audit'] ?? $this->createMock(AuditService::class),
			$o['participationKeys'] ?? $this->createMock(ParticipationService::class),
			$o['panelMembers'] ?? $this->createMock(\OCA\SurveyCheck\Db\PanelMemberMapper::class),
			$o['panels'] ?? $this->createMock(\OCA\SurveyCheck\Db\PanelMapper::class),
			$o['db'] ?? $this->createMock(IDBConnection::class),
		);
	}

	private function participation(string $status, ?string $uid = 'alice', string $key = 'uid:alice'): Participation
	{
		$p = new Participation();
		$p->setId(random_int(1, 99999));
		$p->setSurveyId(7);
		$p->setStatus($status);
		$p->setRespondentUid($uid);
		$p->setRespondentKey($key);
		return $p;
	}

	public function testPendingParticipationRowsAreDeletedOnce(): void
	{
		$participations = $this->createMock(ParticipationMapper::class);
		$participations->method('listForRespondent')->willReturn([$this->participation('pending')]);
		$participations->expects(self::once())->method('deleteById');
		$participations->expects(self::never())->method('update');

		$out = $this->service(['participations' => $participations])->eraseIdentity('alice', 'uid');
		self::assertSame(1, $out['participations']);
	}

	public function testAnsweredParticipationIsScrubbedNotDeleted(): void
	{
		$row = $this->participation('answered');
		$participations = $this->createMock(ParticipationMapper::class);
		$participations->method('listForRespondent')->willReturn([$row]);
		$participations->expects(self::never())->method('deleteById');
		$participations->expects(self::once())->method('update')
			->with(self::callback(static function (Participation $p): bool {
				if ($p->getRespondentUid() !== null) {
					return false;
				}
				$key = (string)$p->getRespondentKey();
				return str_starts_with($key, 'e:')
					&& !str_contains($key, 'alice')
					&& strlen($key) === 2 + 32;
			}));

		$this->service(['participations' => $participations])->eraseIdentity('alice', 'uid');
	}

	public function testEraseSurveyDeletesAnswersBeforeResponsesAndAiJobs(): void
	{
		$order = [];
		$answers = $this->createMock(\OCA\SurveyCheck\Db\AnswerMapper::class);
		$answers->expects(self::once())->method('deleteForSurvey')
			->with(7)->willReturnCallback(static function () use (&$order): void {
				$order[] = 'answers';
			});
		$responses = $this->createMock(ResponseMapper::class);
		$responses->expects(self::once())->method('deleteForSurvey')
			->with(7)->willReturnCallback(static function () use (&$order): void {
				$order[] = 'responses';
			});
		$aiJobs = $this->createMock(\OCA\SurveyCheck\Db\AiJobMapper::class);
		$aiJobs->expects(self::once())->method('deleteForSurvey')->with(7);
		$questions = $this->createMock(QuestionMapper::class);
		$questions->method('listForSurvey')->willReturn([]);

		$survey = new Survey();
		$survey->setId(7);
		$this->service([
			'answers' => $answers, 'responses' => $responses, 'aiJobs' => $aiJobs,
			'questions' => $questions,
		])->eraseSurvey($survey, 'admin');

		self::assertSame(['answers', 'responses'], $order,
			'answers must be deleted before their response rows');
	}

	public function testTierDerivedResponseIdentityKeysAreNulled(): void
	{
		$survey = new Survey();
		$survey->setId(7);
		$surveys = $this->createMock(SurveyMapper::class);
		$surveys->method('listAll')->willReturn([$survey]);
		$keys = $this->createMock(ParticipationService::class);
		$keys->method('respondentKey')->willReturnCallback(
			static fn (Survey $s, string $type, string $identity): string => $type . ':' . $identity
		);

		$response = new Response();
		$response->setIdentityKey('uid:alice');
		$responses = $this->createMock(ResponseMapper::class);
		$responses->method('listForIdentityKey')->willReturnCallback(
			static fn (string $key): array => $key === 'uid:alice' ? [$response] : []
		);
		$responses->expects(self::once())->method('update')
			->with(self::callback(static fn (Response $r): bool => $r->getIdentityKey() === null));

		$out = $this->service([
			'surveys' => $surveys,
			'participationKeys' => $keys,
			'responses' => $responses,
		])->eraseIdentity('alice');
		self::assertSame(1, $out['response_keys']);
	}

	public function testInvitationRowsAndMailFootprintAreErasedForEmailIdentity(): void
	{
		$invitation = new Invitation();
		$invitation->setId(44);
		$invitations = $this->createMock(InvitationMapper::class);
		$invitations->expects(self::once())->method('listForEmail')
			->with('alice@example.org')->willReturn([$invitation]);
		$invitations->expects(self::once())->method('deleteById')->with(44);
		$outbox = $this->createMock(OutboxMapper::class);
		$outbox->expects(self::once())->method('deleteForErasure')
			->with('alice@example.org', null, [], [44])
			->willReturn(3);

		$out = $this->service([
			'invitations' => $invitations,
			'outbox' => $outbox,
		])->eraseIdentity('Alice@Example.org', 'email');

		self::assertSame(1, $out['invitations']);
		self::assertSame(3, $out['outbox']);
	}

	public function testDerivedParticipationKeyFindsInvitationChannelRowsAndDrafts(): void
	{
		$survey = new Survey();
		$survey->setId(7);
		$surveys = $this->createMock(SurveyMapper::class);
		$surveys->method('listAll')->willReturn([$survey]);
		$keys = $this->createMock(ParticipationService::class);
		$keys->method('respondentKey')->willReturn('h:derived');
		$row = $this->participation('pending', null, 'h:derived');
		$participations = $this->createMock(ParticipationMapper::class);
		$participations->method('findByKey')->with(7, 'h:derived')->willReturn($row);
		$participations->expects(self::once())->method('deleteById');
		$drafts = $this->createMock(DraftMapper::class);
		$drafts->expects(self::once())->method('deleteByKey')->with(7, 'h:derived')->willReturn(1);

		$out = $this->service([
			'surveys' => $surveys,
			'participationKeys' => $keys,
			'participations' => $participations,
			'drafts' => $drafts,
		])->eraseIdentity('alice@example.org', 'email');

		self::assertSame(1, $out['participations']);
		self::assertSame(1, $out['drafts']);
	}

	public function testPanelMembersAreErasedByUidAndEmail(): void
	{
		$panelMembers = $this->createMock(\OCA\SurveyCheck\Db\PanelMemberMapper::class);
		$panelMembers->expects(self::once())->method('deleteForUid')
			->with('alice')->willReturn(2);
		// kind=uid: no e-mail sweep — the identity is not an address.
		$panelMembers->expects(self::never())->method('deleteForEmail');

		$out = $this->service(['panelMembers' => $panelMembers])->eraseIdentity('alice', 'uid');
		self::assertSame(2, $out['panel_members']);
	}

	public function testPanelMembersAreErasedByEmail(): void
	{
		$panelMembers = $this->createMock(\OCA\SurveyCheck\Db\PanelMemberMapper::class);
		$panelMembers->expects(self::once())->method('deleteForEmail')
			->with('alice@example.org')->willReturn(3);
		$panelMembers->expects(self::never())->method('deleteForUid');

		$out = $this->service(['panelMembers' => $panelMembers])
			->eraseIdentity('Alice@Example.org', 'email');
		self::assertSame(3, $out['panel_members']);
	}

	public function testEraseUserRunsEveryIsolatedStepAndMergesCounts(): void
	{
		$svc = $this->partialService();

		$svc->expects(self::exactly(2))->method('eraseIdentity')
			->willReturnCallback(static function (string $identity, ?string $kind = null): array {
				if ($kind === 'em') {
					return ['invitations' => 4, 'panel_members' => 1];
				}
				return ['participations' => 2, 'panel_members' => 3];
			});
		$svc->expects(self::once())->method('transferOwnerlessSurveys')
			->with('alice', ['rootadmin'])->willReturn(5);
		$svc->expects(self::once())->method('transferOwnerlessPanels')
			->with('alice', ['rootadmin'])->willReturn(1);
		$scrub = ['acl_grants' => 2, 'ai_ack' => 1];
		foreach (['svc_assignment','svc_invitation','svc_sharelink','svc_outcome','svc_theme','svc_trigger','svc_aijob','svc_alert_rule','svc_survey_acl'] as $t) {
			$scrub[$t] = 1;
		}
		$svc->expects(self::once())->method('scrubOperationalUidReferences')
			->with('alice')->willReturn($scrub);

		$out = $svc->eraseUser('alice', ['rootadmin'], 'system', 'alice@example.org');

		self::assertSame(2, $out['participations']);
		self::assertSame(4, $out['invitations']);
		self::assertSame(4, $out['panel_members']);
		self::assertSame(5, $out['transferred']);
		self::assertSame(1, $out['panels_transferred']);
		self::assertSame(2, $out['acl_grants']);
		self::assertSame(1, $out['ai_ack']);
		self::assertSame(9, $out['provenance_rows']);
		self::assertSame([], $out['errors']);
	}

	public function testEraseUserStepFailureNeverSkipsRemainingSteps(): void
	{
		$svc = $this->partialService();
		$svc->method('eraseIdentity')
			->willThrowException(new \RuntimeException('db gone'));
		$svc->expects(self::once())->method('transferOwnerlessSurveys')->willReturn(1);
		$svc->expects(self::once())->method('transferOwnerlessPanels')->willReturn(0);
		$svc->expects(self::once())->method('scrubOperationalUidReferences')
			->willReturn(['acl_grants' => 0, 'ai_ack' => 0]
				+ array_fill_keys(['svc_assignment','svc_invitation','svc_sharelink','svc_outcome','svc_theme','svc_trigger','svc_aijob','svc_alert_rule','svc_survey_acl'], 0));

		$out = $svc->eraseUser('alice', ['rootadmin'], 'system');

		self::assertSame(1, $out['transferred'],
			'a failed identity sweep must not skip ownership transfer');
		self::assertNotEmpty($out['errors']);
		self::assertStringContainsString('db gone', implode(' ', $out['errors']));
	}

	public function testEraseUserSkipsEmailSweepWhenEmailMatchesUid(): void
	{
		$svc = $this->partialService();
		// uid that IS an e-mail address: one sweep, not two.
		$svc->expects(self::once())->method('eraseIdentity')->willReturn([]);
		$svc->method('transferOwnerlessSurveys')->willReturn(0);
		$svc->method('transferOwnerlessPanels')->willReturn(0);
		$svc->method('scrubOperationalUidReferences')
			->willReturn(['acl_grants' => 0, 'ai_ack' => 0]
				+ array_fill_keys(['svc_assignment','svc_invitation','svc_sharelink','svc_outcome','svc_theme','svc_trigger','svc_aijob','svc_alert_rule','svc_survey_acl'], 0));

		$out = $svc->eraseUser('alice@example.org', [], 'system', 'Alice@example.org');
		self::assertSame([], $out['errors']);
	}

	public function testScrubOperationalUidReferencesTombstonesEveryProvenanceTable(): void
	{
		$updates = [];
		$deletes = [];
		$qb = $this->createMock(\OCP\DB\QueryBuilder\IQueryBuilder::class);
		$expr = $this->createMock(\OCP\DB\QueryBuilder\IExpressionBuilder::class);
		$expr->method('eq')->willReturn('cond');
		$qb->method('expr')->willReturn($expr);
		$qb->method('createNamedParameter')->willReturn('param');
		$qb->method('update')->willReturnCallback(static function (string $table) use (&$updates, $qb) {
			$updates[] = $table;
			return $qb;
		});
		$qb->method('delete')->willReturnCallback(static function (string $table) use (&$deletes, $qb) {
			$deletes[] = $table;
			return $qb;
		});
		$qb->method('set')->willReturnSelf();
		$qb->method('where')->willReturnSelf();
		$qb->method('andWhere')->willReturnSelf();
		$qb->method('executeStatement')->willReturn(1);
		$db = $this->createMock(IDBConnection::class);
		$db->method('getQueryBuilder')->willReturn($qb);

		$out = $this->service(['db' => $db])->scrubOperationalUidReferences('alice');

		self::assertSame(['svc_survey_acl'], $deletes);
		foreach (['svc_assignment','svc_invitation','svc_sharelink','svc_outcome','svc_theme','svc_trigger','svc_aijob','svc_alert_rule','svc_survey_acl','svc_survey'] as $t) {
			self::assertContains($t, $updates);
		}
		// svc_survey may only appear for the ai_ack nulling, never as a
		// provenance tombstone — owner transfer is a separate concern.
		self::assertSame(1, $out['ai_ack']);
		self::assertSame(1, $out['acl_grants']);
		foreach (['svc_assignment','svc_invitation','svc_sharelink','svc_outcome','svc_theme','svc_trigger','svc_aijob','svc_alert_rule','svc_survey_acl'] as $t) {
			self::assertSame(1, $out[$t]);
		}
	}

	/** @return ErasureService&\PHPUnit\Framework\MockObject\MockObject */
	private function partialService(): ErasureService
	{
		return $this->getMockBuilder(ErasureService::class)
			->setConstructorArgs([
				$this->createMock(ParticipationMapper::class),
				$this->createMock(InvitationMapper::class),
				$this->createMock(ResponseMapper::class),
				$this->createMock(\OCA\SurveyCheck\Db\AnswerMapper::class),
				$this->createMock(\OCA\SurveyCheck\Db\AiJobMapper::class),
				$this->createMock(DraftMapper::class),
				$this->createMock(SurveyMapper::class),
				$this->createMock(QuestionMapper::class),
				$this->createMock(SvcOptionMapper::class),
				$this->createMock(AssignmentMapper::class),
				$this->createMock(SurveyAclMapper::class),
				$this->createMock(ShareLinkMapper::class),
				$this->createMock(VoteCodeMapper::class),
				$this->createMock(TriggerMapper::class),
				$this->createMock(TrigEventMapper::class),
				$this->createMock(AlertRuleMapper::class),
				$this->createMock(OutcomeMapper::class),
				$this->createMock(OutboxMapper::class),
				$this->createMock(AuditService::class),
				$this->createMock(ParticipationService::class),
				$this->createMock(\OCA\SurveyCheck\Db\PanelMemberMapper::class),
				$this->createMock(\OCA\SurveyCheck\Db\PanelMapper::class),
				$this->createMock(IDBConnection::class),
			])
			->onlyMethods(['eraseIdentity', 'transferOwnerlessSurveys', 'transferOwnerlessPanels', 'scrubOperationalUidReferences'])
			->getMock();
	}
}
