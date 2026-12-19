<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\Service;

use OCA\SurveyCheck\Db\Survey;
use OCA\SurveyCheck\Db\Trigger;
use OCA\SurveyCheck\Db\TriggerMapper;
use OCA\SurveyCheck\Db\TrigEvent;
use OCA\SurveyCheck\Db\TrigEventMapper;
use OCA\SurveyCheck\Exception\DomainException;
use OCA\SurveyCheck\Exception\ValidationException;
use OCA\SurveyCheck\Integration\TicketCheck\TicketCheckContract;
use OCA\SurveyCheck\Support\UniqueConflict;
use OCA\SurveyCheck\Trigger\AudienceResolverRegistry;

/**
 * Trigger framework (spec §10.7, MH-13): event / event+delay / scheduled.
 *
 * Fan-out bound (unbounded-growth guard): resolver output capped per
 * firing (default 500); over-cap fires the first chunk + 'truncated'
 * audit + owner notice — never a silent 10k mail storm.
 * Idempotent by event id (svc_trigevent unique (trigger_id, event_id)).
 */
class TriggerService
{
	private const DEFAULT_CAP = 500;
	/** Hard ceiling: the owner may configure the fan-out cap, never above this. */
	private const MAX_CAP = 1000;

	public function __construct(
		private readonly TriggerMapper $triggers,
		private readonly TrigEventMapper $events,
		private readonly AudienceResolverRegistry $resolvers,
		private readonly ParticipationService $participation,
		private readonly AuditService $audit,
		private readonly LicenseService $license,
	) {
	}

	/**
	 * Register a trigger. License-gated (§12).
	 */
	public function create(
		Survey $survey,
		string $sourceApp,
		string $sourceEvent,
		string $resolverKey,
		array $config,
		string $actorUid,
	): Trigger {
		if (!$this->license->allows(LicenseService::CAP_TRIGGERS)) {
			throw new DomainException('license_required', 'Triggers require a SurveyCheck license.', 403);
		}
		if ($this->resolvers->get($resolverKey) === null) {
			throw ValidationException::field('resolver', 'resolver_unknown');
		}
		$sourceApp = trim($sourceApp);
		$sourceEvent = trim($sourceEvent);
		if ($sourceApp === '' || strlen($sourceApp) > 32) {
			throw ValidationException::field('source_app', 'source_app_invalid');
		}
		if ($sourceEvent === '' || strlen($sourceEvent) > 48) {
			throw ValidationException::field('source_event', 'source_event_invalid');
		}
		if ($resolverKey === TicketCheckContract::RESOLVER_CSAT
			&& ($sourceApp !== TicketCheckContract::APP_ID
				|| $sourceEvent !== TicketCheckContract::EVENT_TICKET_RESOLVED)) {
			// A namespaced resolver is bound to its producer contract. Letting a
			// typo'd source pair save would create a trigger that can never fire.
			throw ValidationException::field('source_event', 'source_contract_mismatch');
		}
		foreach (['delay_seconds', 'cap'] as $numericKey) {
			if (!array_key_exists($numericKey, $config)) {
				continue;
			}
			$value = $config[$numericKey];
			if ((!is_int($value) && !(is_string($value) && preg_match('/^-?\d+$/', $value) === 1))
				|| (int)$value < 0
				|| ($numericKey === 'cap' && (int)$value < 1)) {
				throw ValidationException::field($numericKey, 'invalid_int');
			}
		}
		$trigger = new Trigger();
		$trigger->setSurveyId((int)$survey->getId());
		$trigger->setSourceApp($sourceApp);
		$trigger->setSourceEvent($sourceEvent);
		$trigger->setResolver($resolverKey);
		$trigger->setConfigJson((string)json_encode($config, JSON_THROW_ON_ERROR));
		$trigger->setStatus('active');
		$trigger->setCreatedBy($actorUid);
		$trigger->setCreatedAt(new \DateTime('now', new \DateTimeZone('UTC')));
		$trigger = $this->triggers->insert($trigger);
		$this->audit->record('trigger.create', $actorUid, (int)$survey->getId(),
			['source' => $sourceApp . ':' . $sourceEvent]);
		return $trigger;
	}

	/**
	 * Ingest a sibling-app event. Idempotent by (trigger,event_id) —
	 * re-delivery is a no-op. Delay/schedule compute fire_at.
	 */
	public function ingestEvent(string $sourceApp, string $sourceEvent, string $eventId, array $eventPayload): int
	{
		$eventId = trim($eventId);
		if ($eventId === '') {
			throw ValidationException::field('event_id', 'required');
		}
		if (strlen($eventId) > 128) {
			$eventId = 'h:' . hash('sha256', $eventId);
		}
		$created = 0;
		foreach ($this->triggers->listActiveForSource($sourceApp, $sourceEvent) as $trigger) {
			if ($this->events->findByEvent((int)$trigger->getId(), $eventId) !== null) {
				continue; // idempotent by event id
			}
			$config = json_decode((string)$trigger->getConfigJson(), true) ?: [];
			$delay = max(0, (int)($config['delay_seconds'] ?? 0));
			$fireAt = new \DateTime('@' . (time() + $delay));
			$row = new TrigEvent();
			$row->setTriggerId((int)$trigger->getId());
			$row->setEventId($eventId);
			$row->setPayloadJson((string)json_encode($eventPayload, JSON_THROW_ON_ERROR));
			$row->setFireAfter($fireAt->setTimezone(new \DateTimeZone('UTC')));
			try {
				$this->events->insert($row);
			} catch (\Throwable $e) {
				// find-then-insert is not enough: two sibling-event retries or job
				// workers may race here. The unique (trigger_id,event_id) key is
				// the authority; losing that race is idempotency, not failure.
				if (UniqueConflict::isUniqueConstraintViolation($e)) {
					continue;
				}
				throw $e;
			}
			$created++;
			$this->audit->record('trigger.ingest', 'system', (int)$trigger->getSurveyId(), [
				'source' => $sourceApp . ':' . $sourceEvent,
				'event' => $eventId,
				'key' => 'trig:' . (int)$trigger->getId() . ':' . hash('sha256', $eventId),
			]);
		}
		return $created;
	}

	/**
	 * Fire a due event: resolve audience → cap → fan out invitations.
	 *
	 * @return array{fired:int,truncated:bool,resolved:int}
	 */
	public function fire(TrigEvent $event, Trigger $trigger, Survey $survey, string $baseUrl): array
	{
		$config = json_decode((string)$trigger->getConfigJson(), true) ?: [];
		$payload = json_decode((string)$event->getPayloadJson(), true) ?: [];
		$cap = min(self::MAX_CAP, max(1, (int)($config['cap'] ?? self::DEFAULT_CAP)));

		// Trigger fan-out is an action boundary, not a UI hint: a dropped
		// license or a non-open survey must never mail external respondents.
		// The event is still claimed so the job does not retry noise forever;
		// the loss is explicit in the audit chain.
		$precheckFailure = null;
		if (!$this->license->allows(LicenseService::CAP_TRIGGERS)
			|| !$this->license->allows(LicenseService::CAP_EXTERNAL_INVITES)) {
			$precheckFailure = 'license_required';
		} elseif ($survey->getStatus() !== 'open') {
			$precheckFailure = 'survey_not_open';
		}
		if ($precheckFailure !== null) {
			if ($this->events->claim((int)$event->getId(), new \DateTime('now', new \DateTimeZone('UTC')), 0, 0)) {
				$this->audit->record('trigger.fire_failed', 'system', (int)$survey->getId(), [
					'event' => (string)$event->getEventId(),
					'reason_class' => $precheckFailure,
				]);
			}
			return ['fired' => 0, 'truncated' => false, 'resolved' => 0];
		}

		$emails = $this->resolvers->resolve(
			$trigger->getResolver(), $config, $payload) ?? [];
		$resolved = count($emails);
		$truncated = $resolved > $cap;
		if ($truncated) {
			$emails = array_slice($emails, 0, $cap);
			$this->audit->record('trigger.truncated', 'system', (int)$survey->getId(),
				['count' => $resolved, 'limit' => $cap]);
		}

		// Claim BEFORE sending: two overlapping job runs must never both
		// mail the audience. Resolution happens first (side-effect free),
		// then the atomic fired_at CAS decides the single sender.
		$claimed = $this->events->claim(
			(int)$event->getId(), new \DateTime('now', new \DateTimeZone('UTC')),
			min($resolved, $cap), $truncated ? 1 : 0);
		if (!$claimed) {
			return ['fired' => 0, 'truncated' => $truncated, 'resolved' => $resolved];
		}

		$recipients = array_map(static fn(string $e): array => ['email' => $e], $emails);
		try {
			$result = $this->participation->createInvitations(
				$survey, $recipients, null, 'full', 'trigger', $baseUrl, true);
		} catch (\Throwable $e) {
			// The event stays claimed: rethrowing would reprocess and risk
			// duplicate mail on every job run. Audit the loss instead —
			// a missed trigger is recoverable, duplicate mail is not.
			$this->audit->record('trigger.fire_failed', 'system', (int)$survey->getId(),
				['event' => (string)$event->getEventId(), 'error' => $e->getMessage()]);
			return ['fired' => 0, 'truncated' => $truncated, 'resolved' => $resolved];
		}
		$this->triggers->markFired((int)$trigger->getId(), new \DateTime('now', new \DateTimeZone('UTC')));
		$this->audit->record('trigger.fire', 'system', (int)$survey->getId(), [
			'count' => $result['created'],
			'event' => (string)$event->getEventId(),
			'key' => 'trig:' . (int)$trigger->getId() . ':' . hash('sha256', (string)$event->getEventId()),
		]);
		return ['fired' => $result['created'], 'truncated' => $truncated, 'resolved' => $resolved];
	}

	/** Disable a trigger through the manager API while keeping its event ledger. */
	public function disable(Trigger $trigger, string $actorUid): void
	{
		if ($trigger->getStatus() === 'disabled') {
			return;
		}
		$trigger->setStatus('disabled');
		$this->triggers->update($trigger);
		$this->audit->record('trigger.disable', $actorUid, (int)$trigger->getSurveyId(), [
			'source' => $trigger->getSourceApp() . ':' . $trigger->getSourceEvent(),
		]);
	}

	/**
	 * Dry-run preview (§10.7): "would invite N people now" — the audience
	 * resolver bug must be visible BEFORE it mails anyone.
	 *
	 * @return array{count:int,sample:list<string>}
	 */
	public function dryRun(string $resolverKey, array $config, array $samplePayload): array
	{
		$emails = $this->resolvers->resolve($resolverKey, $config, $samplePayload) ?? [];
		return ['count' => count($emails), 'sample' => array_slice($emails, 0, 5)];
	}
}
