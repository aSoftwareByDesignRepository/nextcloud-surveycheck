<?php

declare(strict_types=1);

namespace OCA\SurveyCheck\Tests\Integration;

use OCA\SurveyCheck\AppInfo\Application;
use OCA\SurveyCheck\Db\AnswerMapper;
use OCA\SurveyCheck\Db\Participation;
use OCA\SurveyCheck\Db\ParticipationMapper;
use OCA\SurveyCheck\Db\Question;
use OCA\SurveyCheck\Db\QuestionMapper;
use OCA\SurveyCheck\Db\ResponseMapper;
use OCA\SurveyCheck\Db\Survey;
use OCA\SurveyCheck\Db\SurveyMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use PHPUnit\Framework\TestCase;

final class ConcurrentSubmissionTest extends TestCase
{
	private \Psr\Container\ContainerInterface $container;
	private ?Survey $survey = null;
	private array $workers = [];
	private bool $fixtureCommitted = false;

	protected function setUp(): void
	{
		if (!class_exists(\OC::class) || \OC::$server === null || !function_exists('proc_open')) {
			self::markTestSkipped('Requires Nextcloud and independent PHP workers.');
		}
		$this->container = (new Application())->getContainer();
		$db = $this->container->get(IDBConnection::class);
		if (in_array($db->getDatabaseProvider(), [IDBConnection::PLATFORM_MYSQL, IDBConnection::PLATFORM_MARIADB], true)) {
			$db->executeStatement('SET SESSION lock_wait_timeout = 5');
			$db->executeStatement('SET SESSION innodb_lock_wait_timeout = 5');
		} elseif ($db->getDatabaseProvider() === IDBConnection::PLATFORM_POSTGRES) {
			$db->executeStatement("SET lock_timeout = '5s'");
			$db->executeStatement("SET statement_timeout = '15s'");
		}
	}

	protected function tearDown(): void
	{
		foreach ($this->workers as [$process, $pipes]) {
			foreach ($pipes as $pipe) {
				if (is_resource($pipe)) {
					fclose($pipe);
				}
			}
			if (is_resource($process)) {
				if (proc_get_status($process)['running']) {
					proc_terminate($process);
				}
				proc_close($process);
			}
		}
		if (isset($this->container) && $this->container->get(IDBConnection::class)->inTransaction()) {
			$this->container->get(IDBConnection::class)->rollBack();
		}
		if ($this->survey === null || !$this->fixtureCommitted) {
			return;
		}
		$id = (int)$this->survey->getId();
		$responses = $this->container->get(ResponseMapper::class);
		foreach ($responses->listCurrentForSurvey($id) as $r) {
			$this->container->get(AnswerMapper::class)->deleteForResponse((int)$r->getId());
			$qb = $this->container->get(IDBConnection::class)->getQueryBuilder();
			$qb->delete('svc_idem')->where($qb->expr()->eq('ref_id', $qb->createNamedParameter((int)$r->getId(), IQueryBuilder::PARAM_INT)))
				->andWhere($qb->expr()->eq('scope', $qb->createNamedParameter('submit')))->executeStatement();
		}
		$responses->deleteForSurvey($id);
		$this->container->get(ParticipationMapper::class)->deleteForSurvey($id);
		$this->container->get(QuestionMapper::class)->deleteForSurvey($id);
		$this->container->get(SurveyMapper::class)->delete($this->survey);
	}

	public function testUS034ConcurrentSameKeyReturnsOneReceiptToBothRequests(): void
	{
		$results = $this->race(['same-retry-key', 'same-retry-key']);
		self::assertSame(['accepted', 'accepted'], array_column($results, 'status'));
		self::assertSame($results[0]['response_id'], $results[1]['response_id']);
		self::assertSame(1, count(array_filter($results, static fn(array $r): bool => $r['replayed'])));
		$this->assertOneBallot();
	}

	public function testUS021ConcurrentDifferentKeysCannotCastTwoBallots(): void
	{
		$results = $this->race(['first-key', 'second-key']);
		$statuses = array_column($results, 'status');
		sort($statuses);
		self::assertSame(['accepted', 'rejected'], $statuses);
		$rejected = array_values(array_filter($results, static fn(array $r): bool => $r['status'] === 'rejected'));
		self::assertSame('already_answered', $rejected[0]['error']);
		$this->assertOneBallot();
	}

	private function race(array $keys): array
	{
		$this->container->get(IDBConnection::class)->beginTransaction();
		$now = new \DateTime('now', new \DateTimeZone('UTC'));
		$s = new Survey();
		$s->setOwnerUid('surveycheck-concurrency-test');
		$s->setTitle('Isolated concurrency regression');
		$s->setStatus('open');
		$s->setTier('anonymous');
		$s->setResultsVisibility('owner');
		$s->setAllowChange(0);
		$s->setOneResponse(1);
		$s->setResponseCount(0);
		$s->setCreatedAt($now);
		$s->setUpdatedAt($now);
		$this->survey = $this->container->get(SurveyMapper::class)->insert($s);
		$p = new Participation();
		$p->setSurveyId((int)$s->getId());
		$p->setRefType('assign');
		$p->setRespondentKey('ah:' . bin2hex(random_bytes(16)));
		$p->setStatus('pending');
		$p->setWave('full');
		$p->setRemindedCount(0);
		$p->setSource('web');
		$p->setCreatedAt($now);
		$p = $this->container->get(ParticipationMapper::class)->insert($p);
		$q = new Question();
		$q->setSurveyId((int)$s->getId());
		$q->setType('nps');
		$q->setTitle('Experience');
		$q->setOrd(0);
		$q->setSection(0);
		$q->setRequired(1);
		$q->setDemographic(0);
		$q->setPayloadJson('{}');
		$q = $this->container->get(QuestionMapper::class)->insert($q);
		$this->container->get(IDBConnection::class)->commit();
		$this->fixtureCommitted = true;
		foreach ($keys as $key) {
			$process = proc_open([PHP_BINARY, __DIR__ . '/submit-worker.php'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
			self::assertIsResource($process);
			$this->workers[] = [$process, $pipes];
			stream_set_timeout($pipes[1], 15);
			fwrite($pipes[0], json_encode(['survey_id' => (int)$s->getId(), 'participation_id' => (int)$p->getId(),
				'question_id' => (int)$q->getId(), 'idem_key' => $key], JSON_THROW_ON_ERROR) . "\n");
			self::assertSame("READY\n", fgets($pipes[1]), 'Worker failed to reach the submission barrier.');
		}
		foreach ($this->workers as [, $pipes]) {
			fwrite($pipes[0], "SUBMIT\n");
		}
		$results = [];
		foreach ($this->workers as [$process, $pipes]) {
			$line = fgets($pipes[1]);
			self::assertIsString($line, 'Submission timed out; possible lock leak or deadlock.');
			$results[] = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
			fclose($pipes[0]);
			self::assertSame('', stream_get_contents($pipes[2]));
			fclose($pipes[1]);
			fclose($pipes[2]);
			self::assertSame(0, proc_close($process));
		}
		$this->workers = [];
		return $results;
	}

	private function assertOneBallot(): void
	{
		$id = (int)$this->survey->getId();
		self::assertSame(1, $this->container->get(ResponseMapper::class)->countCurrentForSurvey($id));
		self::assertSame(1, $this->container->get(SurveyMapper::class)->find($id)->getResponseCount());
		self::assertSame(['answered' => 1], $this->container->get(ParticipationMapper::class)->statusCounts($id));
	}
}
