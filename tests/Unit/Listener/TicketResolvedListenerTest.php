<?php

declare(strict_types=1);

namespace OCA\SurveyCheck\Tests\Unit\Listener;

use OCA\SurveyCheck\Integration\TicketCheck\TicketResolvedEventNormalizer;
use OCA\SurveyCheck\Listener\TicketResolvedListener;
use OCA\SurveyCheck\Service\TriggerService;
use OCP\App\IAppManager;
use OCP\EventDispatcher\Event;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class FakeTicketResolvedEvent extends Event
{
	/** @param array<string,mixed> $payload */
	public function __construct(private readonly array $payload)
	{
		parent::__construct();
	}

	/** @return array<string,mixed> */
	public function getWebhookSerializable(): array
	{
		return $this->payload;
	}
}

final class TicketResolvedListenerTest extends TestCase
{
	/** @param array<string,mixed> $payload */
	private function event(array $payload): FakeTicketResolvedEvent
	{
		return new FakeTicketResolvedEvent($payload + [
			'event_id' => 'evt-ticket-42',
			'ticket_id' => 42,
			'ticket_number' => 'T-42',
			'customer_id' => 9,
			'customer_email' => 'Customer@Example.test',
			'customer_name' => 'Customer Example',
			'closed_at' => '2026-01-02T03:04:05+00:00',
			'status' => 'done',
			'internal_note' => 'must not enter the trigger payload',
		]);
	}

	private function listener(bool $enabled, ?TriggerService $triggers = null): TicketResolvedListener
	{
		$apps = $this->createMock(IAppManager::class);
		$apps->method('isEnabledForAnyone')->with('ticketcheck')->willReturn($enabled);
		return new TicketResolvedListener(
			$triggers ?? $this->createMock(TriggerService::class),
			$apps,
			$this->createMock(LoggerInterface::class),
		);
	}

	public function testAbsentTicketCheckNeverIngests(): void
	{
		$triggers = $this->createMock(TriggerService::class);
		$triggers->expects(self::never())->method('ingestEvent');
		$this->listener(false, $triggers)->handle($this->event([]));
	}

	public function testEnabledTicketCheckEventIsProjectedAndIngested(): void
	{
		$triggers = $this->createMock(TriggerService::class);
		$triggers->expects(self::once())->method('ingestEvent')
			->with(
				'ticketcheck',
				'ticket_resolved',
				'evt-ticket-42',
				[
					'ticket_id' => 42,
					'ticket_number' => 'T-42',
					'customer_id' => 9,
					'customer_email' => 'Customer@Example.test',
					'customer_name' => 'Customer Example',
					'resolved_at' => '2026-01-02T03:04:05+00:00',
					'status' => 'done',
				],
			);
		$this->listener(true, $triggers)->handle($this->event([]));
	}

	public function testFallbackEventIdIsStableForRedelivery(): void
	{
		$payload = [
			'ticket_id' => 42,
			'customer_email' => 'customer@example.test',
			'closed_at' => '2026-01-02T03:04:05+00:00',
			'status' => 'done',
		];
		$first = TicketResolvedEventNormalizer::normalize(new FakeTicketResolvedEvent($payload));
		$second = TicketResolvedEventNormalizer::normalize(new FakeTicketResolvedEvent($payload));
		self::assertNotNull($first);
		self::assertNotNull($second);
		self::assertSame($first['event_id'], $second['event_id']);
		self::assertStringStartsWith('ticket-resolved:42:', $first['event_id']);
	}

	public function testMalformedEventNeverEscapesIntoIngestion(): void
	{
		$triggers = $this->createMock(TriggerService::class);
		$triggers->expects(self::never())->method('ingestEvent');
		$this->listener(true, $triggers)->handle(new FakeTicketResolvedEvent([
			'status' => 'in_progress',
		]));
	}
}
