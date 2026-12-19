<?php
declare(strict_types=1);

namespace OCA\SurveyCheck\Tests\Unit\Service;

use OCA\SurveyCheck\Db\Survey;
use OCA\SurveyCheck\Db\TrigEvent;
use OCA\SurveyCheck\Db\Trigger;
use OCA\SurveyCheck\Db\TriggerMapper;
use OCA\SurveyCheck\Db\TrigEventMapper;
use OCA\SurveyCheck\Exception\DomainException;
use OCA\SurveyCheck\Exception\ValidationException;
use OCA\SurveyCheck\Trigger\AudienceResolver;
use OCA\SurveyCheck\Trigger\AudienceResolverRegistry;
use OCA\SurveyCheck\Service\AuditService;
use OCA\SurveyCheck\Service\LicenseService;
use OCA\SurveyCheck\Service\ParticipationService;
use OCA\SurveyCheck\Service\TriggerService;
use PHPUnit\Framework\TestCase;

final class TriggerServiceTest extends TestCase
{
	private function service(
		?TriggerMapper $triggers = null,
		?TrigEventMapper $events = null,
		?AudienceResolverRegistry $resolvers = null,
		?ParticipationService $participation = null,
		?LicenseService $license = null,
	): TriggerService {
		return new TriggerService(
			$triggers ?? $this->createMock(TriggerMapper::class),
			$events ?? $this->createMock(TrigEventMapper::class),
			$resolvers ?? $this->createMock(AudienceResolverRegistry::class),
			$participation ?? $this->createMock(ParticipationService::class),
			$this->createMock(AuditService::class),
			$license ?? $this->license(true),
		);
	}

	private function license(bool $allows): LicenseService
	{
		$license = $this->createMock(LicenseService::class);
		$license->method('allows')->willReturn($allows);
		return $license;
	}

	private function survey(): Survey
	{
		$survey = new Survey();
		$survey->setId(7);
		$survey->setStatus('open');
		return $survey;
	}

	private function trigger(int $id = 3, string $config = '{}'): Trigger
	{
		$trigger = new Trigger();
		$trigger->setId($id);
		$trigger->setConfigJson($config);
		$trigger->setResolver('email_list');
		return $trigger;
	}

	// ---- create -----------------------------------------------------------

	public function testCreateRequiresLicense(): void
	{
		$this->expectException(DomainException::class);
		$this->service(null, null, null, null, $this->license(false))
			->create($this->survey(), 'app', 'event', 'resolver', [], 'admin');
	}

	public function testCreateRejectsUnknownResolver(): void
	{
		$resolvers = $this->createMock(AudienceResolverRegistry::class);
		$resolvers->method('get')->willReturn(null);
		try {
			$this->service(null, null, $resolvers)->create($this->survey(), 'app', 'event', 'nope', [], 'admin');
			self::fail('expected ValidationException');
		} catch (ValidationException $e) {
			self::assertArrayHasKey('resolver', $e->getFields());
		}
	}

	public function testCreateRejectsTicketCsatResolverBoundToWrongSourceEvent(): void
	{
		$resolvers = $this->createMock(AudienceResolverRegistry::class);
		$resolvers->method('get')->willReturn($this->createMock(AudienceResolver::class));
		try {
			$this->service(null, null, $resolvers)->create(
				$this->survey(), 'ticketcheck', 'ticket.resolved',
				'ticketcheck.ticket_resolved.csat', [], 'admin');
			self::fail('expected ValidationException');
		} catch (ValidationException $e) {
			self::assertSame('source_contract_mismatch', $e->getFields()['source_event'] ?? null);
		}
	}

	// ---- ingestEvent idempotency -------------------------------------------

	public function testIngestSkipsAlreadySeenEventIds(): void
	{
		// Re-delivery (the sibling app retries a webhook) must not queue a
		// second invitation wave.
		$trigger = $this->trigger();
		$triggers = $this->createMock(TriggerMapper::class);
		$triggers->method('listActiveForSource')->willReturn([$trigger]);
		$events = $this->createMock(TrigEventMapper::class);
		$events->method('findByEvent')->willReturn(new TrigEvent()); // already seen
		$events->expects(self::never())->method('insert');

		$created = $this->service($triggers, $events)
			->ingestEvent('app', 'event', 'evt-1', []);
		self::assertSame(0, $created);
	}

	public function testIngestQueuesNewEventsWithDelay(): void
	{
		$trigger = $this->trigger(3, '{"delay_seconds": 600}');
		$triggers = $this->createMock(TriggerMapper::class);
		$triggers->method('listActiveForSource')->willReturn([$trigger]);
		$events = $this->createMock(TrigEventMapper::class);
		$events->method('findByEvent')->willReturn(null);
		$events->expects(self::once())->method('insert')
			->with(self::callback(function (TrigEvent $row): bool {
				// 10 minute delay must be reflected in fire_at, not ignored.
				return $row->getFireAfter()->getTimestamp() >= time() + 590;
			}));

		$created = $this->service($triggers, $events)->ingestEvent('app', 'event', 'evt-2', ['k' => 'v']);
		self::assertSame(1, $created);
	}

	public function testIngestUniqueConstraintRaceIsIdempotentNotFailure(): void
	{
		$trigger = $this->trigger();
		$triggers = $this->createMock(TriggerMapper::class);
		$triggers->method('listActiveForSource')->willReturn([$trigger]);
		$conflict = $this->getMockBuilder(\OCP\DB\Exception::class)
			->disableOriginalConstructor()
			->onlyMethods(['getReason'])
			->getMock();
		$conflict->method('getReason')
			->willReturn(\OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION);
		$events = $this->createMock(TrigEventMapper::class);
		$events->method('findByEvent')->willReturn(null);
		$events->expects(self::once())->method('insert')->willThrowException($conflict);

		$created = $this->service($triggers, $events)->ingestEvent('app', 'event', 'evt-race', []);
		self::assertSame(0, $created, 'the unique event key, not a duplicate mail wave, wins the race');
	}

	// ---- fire cap enforcement ----------------------------------------------

	public function testFireTruncatesAudienceToConfiguredCap(): void
	{
		// A resolver bug returning 50k addresses must not mail 50k people.
		$trigger = $this->trigger(3, '{"cap": 2}');
		$event = new TrigEvent();
		$event->setId(9);
		$event->setEventId('evt-x');
		$event->setPayloadJson('{}');

		$resolvers = $this->createMock(AudienceResolverRegistry::class);
		$resolvers->method('resolve')->willReturn(['a@x.de', 'b@x.de', 'c@x.de', 'd@x.de']);

		$participation = $this->createMock(ParticipationService::class);
		$participation->expects(self::once())->method('createInvitations')
			->with(self::anything(), self::callback(function (array $recipients): bool {
				return count($recipients) === 2; // cap is 2, not 4
			}), null, 'full', 'trigger', 'https://base', true)
			->willReturn(['created' => 2]);

		$events = $this->createMock(TrigEventMapper::class);
		$events->method('claim')->willReturn(true);
		$result = $this->service(null, $events, $resolvers, $participation)
			->fire($event, $trigger, $this->survey(), 'https://base');

		self::assertTrue($result['truncated']);
		self::assertSame(4, $result['resolved']);
		self::assertSame(2, $result['fired']);
	}

	public function testOwnerCannotRaiseFanOutAboveTheHardCeiling(): void
	{
		// The cap is owner-configurable, the ceiling is not: 1500 resolved
		// addresses with cap=5000 still mail at most 1000.
		$trigger = $this->trigger(3, '{"cap": 5000}');
		$event = new TrigEvent();
		$event->setId(9);
		$event->setEventId('evt-ceiling');
		$event->setPayloadJson('{}');

		$audience = array_map(static fn(int $i): string => 'u' . $i . '@x.de', range(0, 1499));
		$resolvers = $this->createMock(AudienceResolverRegistry::class);
		$resolvers->method('resolve')->willReturn($audience);
		$participation = $this->createMock(ParticipationService::class);
		$participation->expects(self::once())->method('createInvitations')
			->with(self::anything(), self::callback(
				static fn(array $recipients): bool => count($recipients) === 1000),
				null, 'full', 'trigger', 'https://base', true)
			->willReturn(['created' => 1000]);
		$events = $this->createMock(TrigEventMapper::class);
		$events->method('claim')->willReturn(true);
		$this->service(null, $events, $resolvers, $participation)
			->fire($event, $trigger, $this->survey(), 'https://base');
	}

	public function testFireDoesNotTruncateUnderCap(): void
	{
		$trigger = $this->trigger(3, '{"cap": 100}');
		$event = new TrigEvent();
		$event->setId(9);
		$event->setEventId('evt-y');
		$event->setPayloadJson('{}');

		$resolvers = $this->createMock(AudienceResolverRegistry::class);
		$resolvers->method('resolve')->willReturn(['a@x.de', 'b@x.de']);
		$participation = $this->createMock(ParticipationService::class);
		$participation->method('createInvitations')->willReturn(['created' => 2]);
		$events = $this->createMock(TrigEventMapper::class);
		$events->method('claim')->willReturn(true);

		$result = $this->service(null, $events, $resolvers, $participation)
			->fire($event, $trigger, $this->survey(), 'https://base');
		self::assertFalse($result['truncated']);
		self::assertSame(2, $result['resolved']);
	}

	public function testFireWithoutClaimSendsNoInvitations(): void
	{
		// The losing worker of two overlapping job runs must not mail anyone.
		$trigger = $this->trigger(3, '{}');
		$event = new TrigEvent();
		$event->setId(9);
		$event->setEventId('evt-z');
		$event->setPayloadJson('{}');

		$resolvers = $this->createMock(AudienceResolverRegistry::class);
		$resolvers->method('resolve')->willReturn(['a@x.de']);
		$participation = $this->createMock(ParticipationService::class);
		$participation->expects(self::never())->method('createInvitations');
		$events = $this->createMock(TrigEventMapper::class);
		$events->method('claim')->willReturn(false); // another worker won

		$result = $this->service(null, $events, $resolvers, $participation)
			->fire($event, $trigger, $this->survey(), 'https://base');
		self::assertSame(0, $result['fired']);
	}

	public function testFireFailureAfterClaimIsAuditedNotRetried(): void
	{
		// A mid-fire crash must not rethrow: reprocessing would re-mail the
		// audience on every job run. The event stays claimed, loss is audited.
		$trigger = $this->trigger(3, '{}');
		$event = new TrigEvent();
		$event->setId(9);
		$event->setEventId('evt-f');
		$event->setPayloadJson('{}');

		$resolvers = $this->createMock(AudienceResolverRegistry::class);
		$resolvers->method('resolve')->willReturn(['a@x.de']);
		$participation = $this->createMock(ParticipationService::class);
		$participation->method('createInvitations')
			->willThrowException(new \RuntimeException('smtp down'));
		$events = $this->createMock(TrigEventMapper::class);
		$events->method('claim')->willReturn(true);

		$result = $this->service(null, $events, $resolvers, $participation)
			->fire($event, $trigger, $this->survey(), 'https://base');
		self::assertSame(0, $result['fired']);
	}

	public function testFireDoesNotMailWhenSurveyIsNotOpen(): void
	{
		$trigger = $this->trigger(3, '{}');
		$event = new TrigEvent();
		$event->setId(9);
		$event->setEventId('evt-draft');
		$event->setPayloadJson('{}');
		$survey = $this->survey();
		$survey->setStatus('draft');

		$resolvers = $this->createMock(AudienceResolverRegistry::class);
		$resolvers->expects(self::never())->method('resolve');
		$participation = $this->createMock(ParticipationService::class);
		$participation->expects(self::never())->method('createInvitations');
		$events = $this->createMock(TrigEventMapper::class);
		$events->expects(self::once())->method('claim')->willReturn(true);

		$result = $this->service(null, $events, $resolvers, $participation)
			->fire($event, $trigger, $survey, 'https://base');
		self::assertSame(0, $result['fired']);
		self::assertSame(0, $result['resolved']);
	}

	// ---- dryRun -------------------------------------------------------------

	public function testDryRunReportsCountAndTruncatesSampleToFive(): void
	{
		$resolvers = $this->createMock(AudienceResolverRegistry::class);
		$resolvers->method('resolve')->willReturn(
			['1@x.de', '2@x.de', '3@x.de', '4@x.de', '5@x.de', '6@x.de', '7@x.de']);
		$out = $this->service(null, null, $resolvers)->dryRun('email_list', [], []);
		self::assertSame(7, $out['count']);
		self::assertCount(5, $out['sample']);
	}
}
