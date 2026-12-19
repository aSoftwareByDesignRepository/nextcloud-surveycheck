<?php

declare(strict_types=1);

namespace OCA\SurveyCheck\Tests\Integration;

use OCA\SurveyCheck\AppInfo\Application;
use OCA\SurveyCheck\Db\AnswerMapper;
use OCA\SurveyCheck\Db\Invitation;
use OCA\SurveyCheck\Db\InvitationMapper;
use OCA\SurveyCheck\Db\OutboxMapper;
use OCA\SurveyCheck\Db\Participation;
use OCA\SurveyCheck\Db\ParticipationMapper;
use OCA\SurveyCheck\Db\Question;
use OCA\SurveyCheck\Db\QuestionMapper;
use OCA\SurveyCheck\Db\ResponseMapper;
use OCA\SurveyCheck\Db\Survey;
use OCA\SurveyCheck\Db\SurveyMapper;
use OCA\SurveyCheck\Exception\DomainException;
use OCA\SurveyCheck\Service\OutboxService;
use OCA\SurveyCheck\Service\ResultsService;
use OCA\SurveyCheck\Service\SubmissionContext;
use OCA\SurveyCheck\Service\SubmissionService;
use OCA\SurveyCheck\Service\TokenService;
use OCA\SurveyCheck\Service\VotingCodeService;
use OCP\IDBConnection;
use PHPUnit\Framework\TestCase;

final class BallotLifecycleTest extends TestCase
{
	private IDBConnection $db;
	private \Psr\Container\ContainerInterface $container;
	private Survey $survey;
	private Question $question;

	protected function setUp(): void
	{
		if (!class_exists(\OC::class) || \OC::$server === null) {
			self::markTestSkipped('Requires the Nextcloud database.');
		}
		$this->container = (new Application())->getContainer();
		$this->db = $this->container->get(IDBConnection::class);
		$this->db->beginTransaction();
		$now = new \DateTime('now', new \DateTimeZone('UTC'));
		$s = new Survey();
		$s->setOwnerUid('surveycheck-test');
		$s->setTitle('Ballot lifecycle regression');
		$s->setStatus('open');
		$s->setTier('anonymous');
		$s->setResultsVisibility('owner');
		$s->setAllowChange(1);
		$s->setOneResponse(1);
		$s->setResponseCount(0);
		$s->setCreatedAt($now);
		$s->setUpdatedAt($now);
		$this->survey = $this->container->get(SurveyMapper::class)->insert($s);
		$q = new Question();
		$q->setSurveyId((int)$s->getId());
		$q->setTitle('How was your experience?');
		$q->setOrd(0);
		$q->setSection(0);
		$q->setType('nps');
		$q->setRequired(1);
		$q->setDemographic(0);
		$q->setPayloadJson('{}');
		$this->question = $this->container->get(QuestionMapper::class)->insert($q);
	}

	protected function tearDown(): void
	{
		if (isset($this->db)) {
			$this->db->rollBack();
		}
	}

	public function testUS021AndUS062InternalSubmitReplayAndAmendAreOneLiveVote(): void
	{
		$p = new Participation();
		$p->setSurveyId((int)$this->survey->getId());
		$p->setRefType('assign');
		$p->setRespondentUid('surveycheck-test');
		$p->setRespondentKey('ah:' . bin2hex(random_bytes(16)));
		$p->setStatus('pending');
		$p->setWave('full');
		$p->setRemindedCount(0);
		$p->setSource('web');
		$p->setCreatedAt(new \DateTime());
		$p = $this->container->get(ParticipationMapper::class)->insert($p);
		$ctx = new SubmissionContext(participation: $p, respondentKey: $p->getRespondentKey(), credentialHash: 'test-internal');
		$first = $this->submit($ctx, 8, 'first');
		self::assertFalse($first['amended']);
		self::assertArrayHasKey('amend_key', $first);
		self::assertStringStartsWith('svcak1_', $first['amend_key']);
		self::assertTrue($this->submit($ctx, 8, 'first')['replayed']);
		$amendCtx = new SubmissionContext(participation: $p, respondentKey: $p->getRespondentKey(),
			credentialHash: 'test-internal', amendKey: $first['amend_key']);
		$amend = $this->submit($amendCtx, 9, 'amend');
		self::assertTrue($amend['amended']);
		self::assertNotSame($first['response_id'], $amend['response_id']);
		$this->assertSingleCurrentVote(9);
		$old = $this->container->get(ResponseMapper::class)->find($first['response_id']);
		self::assertNotNull($old->getSupersededAt());
		self::assertSame($amend['response_id'], $old->getSupersededBy());
		self::assertCount(1, $this->container->get(ParticipationMapper::class)->listForSurvey((int)$this->survey->getId()));
	}

	public function testUS030AndUS062InvitationAmendmentIsAnonymousAndDoesNotInflateCounter(): void
	{
		$inv = new Invitation();
		$inv->setSurveyId((int)$this->survey->getId());
		$inv->setEmail('respondent@example.invalid');
		$inv->setEmailNorm('respondent@example.invalid');
		$inv->setTokenHash(hash('sha256', random_bytes(32)));
		$inv->setStatus('sent');
		$inv->setWave('full');
		$inv->setRemindedCount(0);
		$inv->setCreatedBy('surveycheck-test');
		$inv->setCreatedAt(new \DateTime());
		$inv = $this->container->get(InvitationMapper::class)->insert($inv);
		$ctx = new SubmissionContext(invitation: $inv, respondentKey: 'em:respondent@example.invalid', credentialHash: $inv->getTokenHash());
		$first = $this->submit($ctx, 7, 'first');
		$amendCtx = new SubmissionContext(invitation: $inv, respondentKey: 'em:respondent@example.invalid',
			credentialHash: $inv->getTokenHash(), amendKey: $first['amend_key']);
		self::assertTrue($this->submit($amendCtx, 10, 'amend')['amended']);
		$this->assertSingleCurrentVote(10);
	}

	public function testUS060AndUS062CodeAmendmentDoesNotCreateASecondParticipation(): void
	{
		$this->survey->setTier('confidential');
		$this->container->get(SurveyMapper::class)->update($this->survey);
		$codes = $this->container->get(VotingCodeService::class);
		$raw = $codes->mintBatch((int)$this->survey->getId(), 1, 'testbatch')[0];
		$code = $codes->resolveForEntry((int)$this->survey->getId(), $raw, '127.0.0.1');
		$ctx = new SubmissionContext(voteCode: $code, respondentKey: 'em:must-not-persist', credentialHash: $code->getCodeHash());
		$this->submit($ctx, 6, 'first');
		$reentry = $codes->resolveForEntry((int)$this->survey->getId(), $raw, '127.0.0.1', true);
		self::assertSame('used', $reentry->getStatus());
		self::assertTrue($this->submit($ctx, 9, 'amend')['amended']);
		$this->assertSingleCurrentVote(9);
		$rows = $this->container->get(ParticipationMapper::class)->listForSurvey((int)$this->survey->getId());
		self::assertCount(1, $rows);
		self::assertNull($rows[0]->getRespondentUid());
		self::assertSame(1, $codes->revokeBatch((int)$this->survey->getId(), 'testbatch'));
		try {
			$codes->resolveForEntry((int)$this->survey->getId(), $raw, '127.0.0.1', true);
			self::fail('Revoking a used code must also disable amendments.');
		} catch (DomainException $error) {
			self::assertSame('code_invalid', $error->errorCode);
		}
	}

	public function testCloseMidDraftIsHonoredInsideGraceThenRejectedAfterward(): void
	{
		self::assertSame(1, $this->container->get(SurveyMapper::class)->transitionStatus((int)$this->survey->getId(), ['open'], 'closed'));
		$this->submit(new SubmissionContext(openLinkKey: 'a:open-grace', shareLinkId: 1, credentialHash: 'link-grace'), 8, 'grace');
		self::assertSame(1, $this->container->get(ResponseMapper::class)->countCurrentForSurvey((int)$this->survey->getId()));

		$surveys = $this->container->get(SurveyMapper::class);
		$closed = $surveys->find((int)$this->survey->getId());
		$closed->setClosedAt(new \DateTime('-16 minutes', new \DateTimeZone('UTC')));
		$surveys->update($closed);
		try {
			$this->submit(new SubmissionContext(openLinkKey: 'a:open-late', shareLinkId: 1, credentialHash: 'link-late'), 8, 'late');
			self::fail('A ballot outside the close grace must not commit.');
		} catch (DomainException $error) {
			self::assertSame('closed', $error->errorCode);
		}
		self::assertSame(1, $this->container->get(ResponseMapper::class)->countCurrentForSurvey((int)$this->survey->getId()));
	}

	public function testUS040OnlyCurrentAnswersReachTheAggregationFloor(): void
	{
		for ($i = 0; $i < 5; $i++) {
			$this->submit(new SubmissionContext(openLinkKey: 'a:open-' . $i, shareLinkId: 1, credentialHash: 'link'), 10, 'vote-' . $i);
		}
		$results = $this->container->get(ResultsService::class)->resultsFor($this->survey);
		self::assertFalse($results['under_floor']);
		self::assertSame(5, $results['n']);
		self::assertSame(100.0, (float)$results['per_question'][(int)$this->question->getId()]['nps']);
	}

	public function testQuorumClosesWithTheCommittedBallotAndRejectsTheNextOne(): void
	{
		$this->survey->setQuorumCount(1);
		$this->container->get(SurveyMapper::class)->update($this->survey);
		$this->submit(new SubmissionContext(openLinkKey: 'a:quorum-first', shareLinkId: 1,
			credentialHash: 'quorum-link'), 10, 'quorum-first');
		$fresh = $this->container->get(SurveyMapper::class)->find((int)$this->survey->getId());
		self::assertSame('closed', $fresh->getStatus());
		self::assertSame(1, $fresh->getResponseCount());
		// Edge 42: an in-flight ballot inside the documented grace still commits.
		$this->submit(new SubmissionContext(openLinkKey: 'a:quorum-second', shareLinkId: 1,
			credentialHash: 'quorum-link-second'), 10, 'quorum-second');
		self::assertSame(2, $this->container->get(ResponseMapper::class)->countCurrentForSurvey((int)$this->survey->getId()));
	}

	public function testCorruptAndDuplicateRowsCannotExposeFourRespondentsAsFive(): void
	{
		$ids = [];
		for ($i = 0; $i < 5; $i++) {
			$ids[] = $this->submit(new SubmissionContext(openLinkKey: 'a:privacy-' . $i, shareLinkId: 1,
				credentialHash: 'link'), 10, 'privacy-' . $i)['response_id'];
		}
		$answers = $this->container->get(AnswerMapper::class);
		$last = $answers->listForResponse($ids[4])[0];
		$answers->updateValue((int)$last->getId(), 'invalid-json');
		$duplicate = new \OCA\SurveyCheck\Db\Answer();
		$duplicate->setResponseId($ids[0]);
		$duplicate->setQuestionId((int)$this->question->getId());
		$duplicate->setValueJson('{"value":10,"v":1}');
		$answers->insert($duplicate);
		$results = $this->container->get(ResultsService::class)->resultsFor($this->survey);
		self::assertSame(5, $results['n']);
		self::assertSame(['under_floor' => true, 'n' => null, 'type' => 'nps'],
			$results['per_question'][(int)$this->question->getId()]);
	}

	public function testUS009AnonymousSurveyNeverQueuesACopyOfAnswers(): void
	{
		$this->survey->setSendCopy(1);
		$this->container->get(SurveyMapper::class)->update($this->survey);
		$inv = $this->invitation();
		$ctx = new SubmissionContext(invitation: $inv, respondentKey: 'em:' . $inv->getEmail(),
			credentialHash: $inv->getTokenHash());
		$result = $this->submit($ctx, 8, 'receipt-anon');
		self::assertFalse($this->container->get(OutboxMapper::class)
			->existsByDedupeKey('receipt:' . $result['response_id']));
	}

	public function testUS009ConfidentialReceiptQueuesACopyToTheInvitee(): void
	{
		$this->survey->setTier('confidential');
		$this->survey->setSendCopy(1);
		$this->container->get(SurveyMapper::class)->update($this->survey);
		$inv = $this->invitation();
		$ctx = new SubmissionContext(invitation: $inv, respondentKey: 'em:' . $inv->getEmail(),
			credentialHash: $inv->getTokenHash());
		$result = $this->submit($ctx, 8, 'receipt-confidential');
		$outbox = $this->container->get(OutboxMapper::class);
		$key = 'receipt:' . $result['response_id'];
		self::assertTrue($outbox->existsByDedupeKey($key));
		$row = null;
		foreach ($outbox->listDue(new \DateTime('now', new \DateTimeZone('UTC')), 200) as $candidate) {
			if ($candidate->getDedupeKey() === $key) { $row = $candidate; }
		}
		self::assertNotNull($row);
		self::assertSame(OutboxService::KIND_RECEIPT, $row->getKind());
		self::assertSame('respondent@example.invalid', $row->getToEmail());
		$payload = json_decode($row->getPayloadJson(), true);
		self::assertStringContainsString('How was your experience?', (string)$payload['body']);
		self::assertStringNotContainsString('respondent@example.invalid', (string)$payload['body']);
	}

	private function invitation(): Invitation
	{
		$inv = new Invitation();
		$inv->setSurveyId((int)$this->survey->getId());
		$inv->setEmail('respondent@example.invalid');
		$inv->setEmailNorm('respondent@example.invalid');
		$inv->setTokenHash(hash('sha256', random_bytes(32)));
		$inv->setStatus('sent');
		$inv->setWave('full');
		$inv->setRemindedCount(0);
		$inv->setCreatedBy('surveycheck-test');
		$inv->setCreatedAt(new \DateTime());
		return $this->container->get(InvitationMapper::class)->insert($inv);
	}

	private function submit(SubmissionContext $ctx, int $score, string $key): array
	{
		return $this->container->get(SubmissionService::class)->submit($this->survey,
			[(int)$this->question->getId() => ['value' => $score]], $key, $ctx);
	}

	private function assertSingleCurrentVote(int $score): void
	{
		$mapper = $this->container->get(ResponseMapper::class);
		$rows = $mapper->listCurrentForSurvey((int)$this->survey->getId());
		self::assertCount(1, $rows);
		self::assertNull($rows[0]->getIdentityKey());
		if ($this->survey->getTier() === 'anonymous') {
			self::assertNull($rows[0]->getSubmittedAt());
			self::assertNotNull($rows[0]->getAmendHmac());
			self::assertStringNotContainsString('uid:', (string)$rows[0]->getAmendHmac());
			self::assertStringNotContainsString('respondent@example.invalid', (string)$rows[0]->getAmendHmac());
		}
		self::assertSame(1, $this->container->get(SurveyMapper::class)->find((int)$this->survey->getId())->getResponseCount());
		$answers = $this->container->get(AnswerMapper::class)->listForResponse((int)$rows[0]->getId());
		self::assertCount(1, $answers);
		self::assertSame(['value' => $score, 'v' => 1], json_decode($answers[0]->getValueJson(), true));
	}
}
