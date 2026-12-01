<?php

declare(strict_types=1);

namespace OCA\SurveyCheck\Tests\Integration;

use OCA\SurveyCheck\AppInfo\Application;
use OCA\SurveyCheck\Db\Answer;
use OCA\SurveyCheck\Db\AnswerMapper;
use OCA\SurveyCheck\Db\Draft;
use OCA\SurveyCheck\Db\DraftMapper;
use OCA\SurveyCheck\Db\Invitation;
use OCA\SurveyCheck\Db\InvitationMapper;
use OCA\SurveyCheck\Db\Outbox;
use OCA\SurveyCheck\Db\OutboxMapper;
use OCA\SurveyCheck\Db\Participation;
use OCA\SurveyCheck\Db\ParticipationMapper;
use OCA\SurveyCheck\Db\Question;
use OCA\SurveyCheck\Db\QuestionMapper;
use OCA\SurveyCheck\Db\Response;
use OCA\SurveyCheck\Db\ResponseMapper;
use OCA\SurveyCheck\Db\Survey;
use OCA\SurveyCheck\Db\SurveyMapper;
use OCA\SurveyCheck\Service\ErasureService;
use OCA\SurveyCheck\Service\ParticipationService;
use OCP\IDBConnection;
use PHPUnit\Framework\TestCase;

/**
 * Real-schema proof of the GDPR cascade: svc_answer rows must die with the
 * survey, through the response join. The subquery delete is DB-specific
 * enough that unit mocks cannot prove it.
 */
final class ErasureCascadeTest extends TestCase
{
	private IDBConnection $db;
	private \Psr\Container\ContainerInterface $container;

	protected function setUp(): void
	{
		if (!class_exists(\OC::class) || \OC::$server === null) {
			self::markTestSkipped('Requires the Nextcloud database.');
		}
		$this->container = (new Application())->getContainer();
		$this->db = $this->container->get(IDBConnection::class);
		$this->db->beginTransaction();
	}

	protected function tearDown(): void
	{
		if (isset($this->db) && $this->db->inTransaction()) {
			$this->db->rollBack();
		}
	}

	public function testDeleteForSurveyRemovesAnswersThroughResponseJoin(): void
	{
		$now = new \DateTime('now', new \DateTimeZone('UTC'));
		$survey = new Survey();
		$survey->setOwnerUid('erasure-test');
		$survey->setTitle('Erasure cascade');
		$survey->setStatus('open');
		$survey->setTier('anonymous');
		$survey->setResultsVisibility('owner');
		$survey->setCreatedAt($now);
		$survey->setUpdatedAt($now);
		$survey = $this->container->get(SurveyMapper::class)->insert($survey);

		$question = new Question();
		$question->setSurveyId((int)$survey->getId());
		$question->setType('text');
		$question->setTitle('Q');
		$question->setOrd(0);
		$question->setSection(0);
		$question->setRequired(0);
		$question->setDemographic(0);
		$question->setPayloadJson('{}');
		$question = $this->container->get(QuestionMapper::class)->insert($question);

		$response = new Response();
		$response->setSurveyId((int)$survey->getId());
		$response->setIdentityKey('ah:test');
		$response->setSubmittedAt($now);
		$response->setSource('web');
		$response = $this->container->get(ResponseMapper::class)->insert($response);

		$answer = new Answer();
		$answer->setResponseId((int)$response->getId());
		$answer->setQuestionId((int)$question->getId());
		$answer->setValueJson('{"text":"secret content"}');
		$answers = $this->container->get(AnswerMapper::class);
		$answers->insert($answer);

		// precondition: the answer exists
		self::assertCount(1, $answers->listForResponse((int)$response->getId()));

		$answers->deleteForSurvey((int)$survey->getId());

		self::assertCount(0, $answers->listForResponse((int)$response->getId()),
			'answer content must not survive survey erasure');
	}

	public function testDeleteForSurveyLeavesOtherSurveysAnswersIntact(): void
	{
		$now = new \DateTime('now', new \DateTimeZone('UTC'));
		$ids = [];
		$responses = [];
		$answers = $this->container->get(AnswerMapper::class);
		foreach (['s1', 's2'] as $name) {
			$survey = new Survey();
			$survey->setOwnerUid('erasure-test');
			$survey->setTitle('Erasure ' . $name);
			$survey->setStatus('open');
			$survey->setTier('anonymous');
			$survey->setResultsVisibility('owner');
			$survey->setCreatedAt($now);
			$survey->setUpdatedAt($now);
			$survey = $this->container->get(SurveyMapper::class)->insert($survey);
			$ids[$name] = (int)$survey->getId();

			$question = new Question();
			$question->setSurveyId((int)$survey->getId());
			$question->setType('text');
			$question->setTitle('Q');
			$question->setOrd(0);
			$question->setSection(0);
			$question->setRequired(0);
			$question->setDemographic(0);
			$question->setPayloadJson('{}');
			$question = $this->container->get(QuestionMapper::class)->insert($question);

			$response = new Response();
			$response->setSurveyId((int)$survey->getId());
			$response->setSubmittedAt($now);
			$response->setSource('web');
			$response = $this->container->get(ResponseMapper::class)->insert($response);
			$responses[$name] = (int)$response->getId();

			$answer = new Answer();
			$answer->setResponseId((int)$response->getId());
			$answer->setQuestionId((int)$question->getId());
			$answer->setValueJson('{"text":"content of ' . $name . '"}');
			$answers->insert($answer);
		}

		$answers->deleteForSurvey($ids['s1']);

		self::assertCount(0, $answers->listForResponse($responses['s1']),
			'target survey answers erased');
		self::assertCount(1, $answers->listForResponse($responses['s2']),
			'other survey answers must survive — the cascade must not overreach');
	}

	public function testEraseIdentityScrubConfidentialEmailFootprintAcrossTables(): void
	{
		$now = new \DateTime('now', new \DateTimeZone('UTC'));
		$survey = new Survey();
		$survey->setOwnerUid('erasure-test');
		$survey->setTitle('Confidential erasure');
		$survey->setStatus('closed');
		$survey->setTier('confidential');
		$survey->setResultsVisibility('owner');
		$survey->setCreatedAt($now);
		$survey->setUpdatedAt($now);
		$survey = $this->container->get(SurveyMapper::class)->insert($survey);
		$sid = (int)$survey->getId();

		$invitations = $this->container->get(InvitationMapper::class);
		$invitation = new Invitation();
		$invitation->setSurveyId($sid);
		$invitation->setEmail('Alice@Example.org');
		$invitation->setEmailNorm('alice@example.org');
		$invitation->setTokenHash(hash('sha256', 'erasure-test-token'));
		$invitation->setStatus('answered');
		$invitation->setWave('full');
		$invitation->setRemindedCount(0);
		$invitation->setCreatedBy('erasure-test');
		$invitation->setCreatedAt($now);
		$invitation = $invitations->insert($invitation);

		$key = $this->container->get(ParticipationService::class)
			->respondentKey($survey, 'em', 'Alice@Example.org');

		$participations = $this->container->get(ParticipationMapper::class);
		$participation = new Participation();
		$participation->setSurveyId($sid);
		$participation->setRefType('invite');
		$participation->setRefId((int)$invitation->getId());
		$participation->setRespondentUid(null);
		$participation->setRespondentKey($key);
		$participation->setStatus('answered');
		$participation->setWave('full');
		$participation->setAnsweredAt($now);
		$participation->setRemindedCount(0);
		$participation->setSource('web');
		$participation->setCreatedAt($now);
		$participation = $participations->insert($participation);

		$responses = $this->container->get(ResponseMapper::class);
		$response = new Response();
		$response->setSurveyId($sid);
		$response->setIdentityKey($key);
		$response->setSource('web');
		$response = $responses->insert($response);

		$drafts = $this->container->get(DraftMapper::class);
		$draft = new Draft();
		$draft->setSurveyId($sid);
		$draft->setRespondentKey($key);
		$draft->setAnswersJson('{"1":{"text":"draft secret"}}');
		$draft->setUpdatedAt($now);
		$drafts->insert($draft);

		$outboxRows = $this->container->get(OutboxMapper::class);
		$outboxRow = new Outbox();
		$outboxRow->setKind('invite');
		$outboxRow->setSurveyId($sid);
		$outboxRow->setInvitationId((int)$invitation->getId());
		$outboxRow->setParticipationId((int)$participation->getId());
		$outboxRow->setToEmail('Alice@Example.org');
		$outboxRow->setPayloadJson('{"link":"secret"}');
		$outboxRow->setStatus('pending');
		$outboxRow->setAttempts(0);
		$outboxRow->setCreatedAt($now);
		$outboxRow = $outboxRows->insert($outboxRow);

		$report = $this->container->get(ErasureService::class)
			->eraseIdentity('Alice@Example.org', 'email');

		self::assertSame(1, $report['invitations']);
		self::assertSame(1, $report['participations']);
		self::assertSame(1, $report['response_keys']);
		self::assertSame(1, $report['drafts']);
		self::assertGreaterThanOrEqual(1, $report['outbox']);
		self::assertNull($invitations->find((int)$invitation->getId()));
		self::assertNull($drafts->findByKey($sid, $key));
		self::assertNull($outboxRows->find((int)$outboxRow->getId()));

		$scrubbed = $participations->find((int)$participation->getId());
		self::assertNotNull($scrubbed, 'answered participation survives for turnout math');
		self::assertNull($scrubbed->getRespondentUid());
		self::assertStringStartsWith('e:', (string)$scrubbed->getRespondentKey());
		self::assertNotSame($key, $scrubbed->getRespondentKey());

		$erasedResponse = $responses->find((int)$response->getId());
		self::assertNotNull($erasedResponse);
		self::assertNull($erasedResponse->getIdentityKey());
	}
}
