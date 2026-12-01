<?php

declare(strict_types=1);

namespace OCA\SurveyCheck\Tests\Integration;

use OCA\SurveyCheck\AppInfo\Application;
use OCA\SurveyCheck\Db\TrigEvent;
use OCA\SurveyCheck\Db\TrigEventMapper;
use OCA\SurveyCheck\Db\Trigger;
use OCA\SurveyCheck\Db\TriggerMapper;
use OCP\IDBConnection;
use PHPUnit\Framework\TestCase;

/**
 * Guards the trigger-schema alignment bug: TriggerService wrote entity
 * fields the schema never had, making the entire feature fatal at runtime.
 * These assertions exercise the real schema — a field drift here fails
 * immediately instead of in production.
 */
final class TriggerSchemaAlignmentTest extends TestCase
{
	private IDBConnection $db;
	private TrigEventMapper $events;
	private TriggerMapper $triggers;

	protected function setUp(): void
	{
		if (!class_exists(\OC::class) || \OC::$server === null) {
			self::markTestSkipped('Requires the Nextcloud database.');
		}
		$container = (new Application())->getContainer();
		$this->db = $container->get(IDBConnection::class);
		$this->events = $container->get(TrigEventMapper::class);
		$this->triggers = $container->get(TriggerMapper::class);
		$this->db->beginTransaction();
	}

	protected function tearDown(): void
	{
		if ($this->db->inTransaction()) {
			$this->db->rollBack();
		}
	}

	private function trigger(): Trigger
	{
		$t = new Trigger();
		$t->setSurveyId(0);
		$t->setSourceApp('ticketcheck');
		$t->setSourceEvent('ticket_resolved');
		$t->setResolver('ticketcheck.ticket_resolved.csat');
		$t->setConfigJson('{"delay_seconds": 0}');
		$t->setStatus('active');
		$t->setCreatedBy('surveycheck-test');
		$t->setCreatedAt(new \DateTime('now', new \DateTimeZone('UTC')));
		return $this->triggers->insert($t);
	}

	public function testPayloadJsonRoundTripsThroughRealSchema(): void
	{
		$trigger = $this->trigger();
		$event = new TrigEvent();
		$event->setTriggerId((int)$trigger->getId());
		$event->setEventId('evt-schema-1');
		$event->setPayloadJson('{"ticket": 42}');
		$event->setFireAfter(new \DateTime('now', new \DateTimeZone('UTC')));
		$inserted = $this->events->insert($event);

		$read = $this->events->findByEvent((int)$trigger->getId(), 'evt-schema-1');
		self::assertNotNull($read);
		self::assertSame('{"ticket": 42}', $read->getPayloadJson());
		self::assertNull($read->getFiredAt());
		self::assertSame((int)$inserted->getId(), (int)$read->getId());
	}

	public function testClaimIsExactlyOnce(): void
	{
		$trigger = $this->trigger();
		$event = new TrigEvent();
		$event->setTriggerId((int)$trigger->getId());
		$event->setEventId('evt-claim-1');
		$event->setPayloadJson('{}');
		$event->setFireAfter(new \DateTime('-1 minute', new \DateTimeZone('UTC')));
		$this->events->insert($event);
		$id = (int)$event->getId();
		$now = new \DateTime('now', new \DateTimeZone('UTC'));

		self::assertTrue($this->events->claim($id, $now, 5, 1), 'first claim must win');
		self::assertFalse($this->events->claim($id, $now, 5, 1), 'second claim must lose — no duplicate mail wave');

		$row = $this->events->find($id);
		self::assertNotNull($row->getFiredAt());
		self::assertSame(5, $row->getInvitees());
		self::assertSame(1, $row->getTruncated());
	}

	public function testListDueExcludesFutureAndFiredEvents(): void
	{
		$trigger = $this->trigger();
		$due = new TrigEvent();
		$due->setTriggerId((int)$trigger->getId());
		$due->setEventId('evt-due');
		$due->setPayloadJson('{}');
		$due->setFireAfter(new \DateTime('-1 minute', new \DateTimeZone('UTC')));
		$this->events->insert($due);

		$future = new TrigEvent();
		$future->setTriggerId((int)$trigger->getId());
		$future->setEventId('evt-future');
		$future->setPayloadJson('{}');
		$future->setFireAfter(new \DateTime('+1 hour', new \DateTimeZone('UTC')));
		$this->events->insert($future);

		$now = new \DateTime('now', new \DateTimeZone('UTC'));
		$ids = array_map(
			static fn (TrigEvent $e): string => $e->getEventId(),
			$this->events->listDue($now));
		self::assertContains('evt-due', $ids);
		self::assertNotContains('evt-future', $ids);

		$this->events->claim((int)$due->getId(), $now, 1, 0);
		$ids = array_map(
			static fn (TrigEvent $e): string => $e->getEventId(),
			$this->events->listDue($now));
		self::assertNotContains('evt-due', $ids, 'claimed events must not be due again');
	}
}
