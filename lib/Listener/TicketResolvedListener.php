<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\Listener;

use OCA\SurveyCheck\Integration\TicketCheck\TicketCheckContract;
use OCA\SurveyCheck\Integration\TicketCheck\TicketResolvedEventNormalizer;
use OCA\SurveyCheck\Service\TriggerService;
use OCP\App\IAppManager;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use Psr\Log\LoggerInterface;

/**
 * Optional sibling-event ingress for MH-13.
 *
 * The listener is registered for TicketCheck's typed event *name* only. No
 * TicketCheck class is autoloaded or type-hinted, and both registration-time
 * and runtime behavior degrade to a no-op when the sibling app is absent.
 * Most importantly, failures are logged and never rethrown: survey fan-out
 * must not roll back or block the ticket resolution that emitted the event.
 *
 * @implements IEventListener<Event>
 */
class TicketResolvedListener implements IEventListener
{
	public function __construct(
		private readonly TriggerService $triggers,
		private readonly IAppManager $appManager,
		private readonly LoggerInterface $logger,
	) {
	}

	public function handle(Event $event): void
	{
		if (!$this->ticketCheckEnabled()) {
			return;
		}

		$normalized = TicketResolvedEventNormalizer::normalize($event);
		if ($normalized === null) {
			$this->logger->warning('SurveyCheck ignored a malformed TicketCheck ticket-resolved event');
			return;
		}

		try {
			$this->triggers->ingestEvent(
				TicketCheckContract::APP_ID,
				TicketCheckContract::EVENT_TICKET_RESOLVED,
				$normalized['event_id'],
				$normalized['payload'],
			);
		} catch (\Throwable $e) {
			$this->logger->error('SurveyCheck could not ingest a TicketCheck ticket-resolved event', [
				'exception' => $e,
			]);
		}
	}

	private function ticketCheckEnabled(): bool
	{
		try {
			return $this->appManager->isEnabledForAnyone(TicketCheckContract::APP_ID);
		} catch (\Throwable) {
			return false; // fail closed: no enabled sibling, no trigger fan-out
		}
	}
}
