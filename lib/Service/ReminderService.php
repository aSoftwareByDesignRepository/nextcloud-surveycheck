<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\Service;

use OCA\SurveyCheck\Db\AssignmentMapper;
use OCA\SurveyCheck\Db\Invitation;
use OCA\SurveyCheck\Db\InvitationMapper;
use OCA\SurveyCheck\Db\ParticipationMapper;
use OCA\SurveyCheck\Db\Survey;
use OCA\SurveyCheck\Db\SurveyMapper;

/**
 * Reminder ladder (spec §10.5, NN-05): configured T-x offsets before
 * due_at, max N reminders, NEVER after answered|declined. UTC-day math —
 * a reminder is due when today crosses a T-x boundary not yet sent
 * (claim-after-delivery: send→mark, never mark→send — edge 7).
 *
 * Channels covered: assignment participations (due_at on svc_assignment)
 * and e-mail invitations (send_after/answered on svc_invitation).
 *
 * Counter integrity: `reminded_count` advances ONLY when the outbox
 * insert actually created a row (enqueue returns non-null). A dedupe
 * hit or an opt-out suppression leaves the counter untouched — otherwise
 * the ladder would burn offsets without ever sending them.
 */
class ReminderService
{
	public function __construct(
		private readonly ConfigService $config,
		private readonly SurveyMapper $surveys,
		private readonly AssignmentMapper $assignments,
		private readonly ParticipationMapper $participations,
		private readonly InvitationMapper $invitations,
		private readonly OutboxService $outbox,
		private readonly AuditService $audit,
		private readonly ?NotifyService $notify = null,
	) {
	}

	private function maxReminders(): int
	{
		return $this->config->getInt('reminder_max') ?: 3;
	}

	/**
	 * Due T-x offset for a deadline, or null. UTC-day precision —
	 * reminder day = due_day - offset, compared by day, not instant.
	 * `remindedCount` already equals the number of offsets crossed is NOT
	 * assumed; we return the earliest due-but-permissible offset and let
	 * the caller mark it.
	 */
	public function dueOffset(\DateTimeInterface $now, \DateTimeInterface $dueAt, int $remindedCount): ?int
	{
		$max = $this->maxReminders();
		if ($remindedCount >= $max) {
			return null;
		}
		$offsets = $this->config->reminderOffsets(); // e.g. [3,7]
		sort($offsets);
		$crossed = 0;
		$due = null;
		$today = (int)(floor((int)$now->format('U') / 86400));
		$dueDay = (int)(floor((int)$dueAt->format('U') / 86400));
		foreach ($offsets as $offset) {
			$reminderDay = $dueDay - $offset;
			if ($today >= $reminderDay) {
				$crossed++;
				$due ??= $offset;
			}
		}
		// Due iff more offsets have crossed than reminders already sent,
		// and the deadline is still ahead (never nag past due).
		if ($crossed > $remindedCount && $due !== null && $dueDay > $today) {
			return $due;
		}
		return null;
	}

	/**
	 * Has a reminder already been marked today (UTC)? Drives the manual
	 * one-click anti-spam floor: one manual reminder per recipient per day.
	 */
	private function remindedToday(?\DateTime $lastRemindedAt, \DateTimeInterface $now): bool
	{
		if ($lastRemindedAt === null) {
			return false;
		}
		return $lastRemindedAt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d')
			=== (new \DateTime('@' . (int)$now->format('U')))->format('Y-m-d');
	}

	/**
	 * Scan a survey's pending participations+invitations for due reminders.
	 * Claim-after-delivery: rows are marked reminded ONLY after enqueue —
	 * a crash mid-run re-enqueues, never silently skips a reminder.
	 *
	 * @return int enqueued reminder count
	 */
	public function runForSurvey(Survey $survey, \DateTimeInterface $now, string $baseUrl): int
	{
		$sent = 0;
		$dueAt = null;
		foreach ($this->assignments->listForSurvey((int)$survey->getId()) as $a) {
			if ($a->getDueAt() !== null && ($dueAt === null || $a->getDueAt() < $dueAt)) {
				$dueAt = $a->getDueAt();
			}
		}

		// svc_participation is the one canonical reminder loop. Invitations are
		// transport/address rows consulted through ref_type/ref_id; scanning both
		// tables as independent recipient lists would double-nag every invitee.
		$invitationById = [];
		foreach ($this->invitations->listForSurvey((int)$survey->getId()) as $inv) {
			$invitationById[(int)$inv->getId()] = $inv;
		}

		if ($dueAt !== null) {
			foreach ($this->participations->listForSurvey((int)$survey->getId(), 'pending') as $p) {
				// NN-05: pending rows only — answered/declined never nagged.
				$offset = $this->dueOffset($now, $dueAt, $p->getRemindedCount());
				if ($offset === null) {
					continue;
				}
				if ($p->getRespondentUid() !== null) {
					$outboxId = $this->outbox->enqueue(
						OutboxService::KIND_REMINDER, '',
						[
							'survey_id' => (int)$survey->getId(),
							'to_uid' => $p->getRespondentUid(),
							'participation_id' => (int)$p->getId(),
							'subject' => 'Reminder: ' . $survey->getTitle(),
							'offset_days' => $offset,
						],
						'reminder:p:' . $p->getId() . ':' . $p->getRemindedCount());
					if ($outboxId === null) {
						continue; // dedupe hit or opt-out — counter must not advance
					}
					$this->participations->recordReminder((int)$p->getId(), $now);
					$this->notify?->push($p->getRespondentUid(), 'reminder', (int)$survey->getId(), (string)$survey->getTitle());
					$this->notify?->activity($p->getRespondentUid(), 'reminder', (int)$survey->getId(), (string)$survey->getTitle());
					$sent++;
					continue;
				}
				if ($p->getRefType() === 'invite' && $p->getRefId() !== null) {
					$inv = $invitationById[(int)$p->getRefId()] ?? null;
					if ($inv === null || $inv->getStatus() !== 'sent') {
						continue;
					}
					if ($this->enqueueInvitationReminder($survey, $inv, $now, $offset, $p) !== null) {
						$sent++;
					}
				}
			}
		}
		if ($sent > 0) {
			$this->audit->record('reminder.run', 'system', (int)$survey->getId(), ['count' => $sent]);
		}
		return $sent;
	}

	/**
	 * Invitation reminder row. Shared by the ladder scan and the manual
	 * one-click run: the original invitation link is recovered from the
	 * outbox payload of the original invite so the nudge is actionable.
	 *
	 * @return int|null outbox row id when a NEW row was created
	 */
	private function enqueueInvitationReminder(
		Survey $survey,
		Invitation $inv,
		\DateTimeInterface $now,
		?int $offset,
		?\OCA\SurveyCheck\Db\Participation $participation = null,
	): ?int {
		$original = $this->outbox->payloadForInvitation((int)$inv->getId()) ?? [];
		$count = $participation?->getRemindedCount() ?? $inv->getRemindedCount();
		$payload = [
			'survey_id' => (int)$survey->getId(),
			'invitation_id' => (int)$inv->getId(),
			'subject' => 'Reminder: ' . $survey->getTitle(),
			'link' => (string)($original['link'] ?? ''),
		];
		if ($participation !== null) {
			$payload['participation_id'] = (int)$participation->getId();
		}
		if ($offset !== null) {
			$payload['offset_days'] = $offset;
		} elseif (isset($original['offset_days'])) {
			// Manual resend keeps the original template variables complete.
			$payload['offset_days'] = (int)$original['offset_days'];
		}
		$outboxId = $this->outbox->enqueue(
			OutboxService::KIND_REMINDER, $inv->getEmail(),
			$payload,
			'reminder:i:' . $inv->getId() . ':' . $count);
		if ($outboxId === null) {
			return null; // dedupe hit or opt-out — counter must not advance
		}
		if ($participation !== null) {
			$this->participations->recordReminder((int)$participation->getId(), $now);
		}
		$this->invitations->recordReminder((int)$inv->getId(), $now);
		return $outboxId;
	}

	/**
	 * US-042 one-click manual reminder run for managers.
	 *
	 * Recipients: pending assignment participations with a resolvable uid
	 * and sent-but-unanswered invitations — answered/declined are never
	 * nagged (NN-05) because only `pending`/`sent` rows are even read.
	 *
	 * Idempotent + race-safe:
	 *  - dedupe keys reuse the count-based ladder scheme
	 *    (`reminder:p|i:<id>:<count>`), so a manual click never duplicates
	 *    a queued ladder reminder for the same count, and two concurrent
	 *    clicks collide on the unique dedupe key — exactly one insert wins;
	 *  - the loser sees enqueue=null and does NOT advance the counter;
	 *  - a same-UTC-day guard (`last_reminded_at` today) stops a second
	 *    manual nudge after the first one committed, so rapid double
	 *    clicks that observe the incremented counter still send nothing.
	 *
	 * The shared `reminder_max` cap is honored — manual nudges count
	 * against the same budget as ladder reminders.
	 *
	 * ponytail: a ladder reminder and a manual click landing in the same
	 * second can both insert when they observe different counts; the
	 * same-day guard closes the window on the next click. Ceiling is one
	 * extra mail per recipient per day — upgrade path: CAS on
	 * reminded_count in the mappers.
	 *
	 * @return array{enqueued:int,skipped:int,recipients:int}
	 */
	public function runManualForSurvey(Survey $survey, string $actorUid, \DateTimeInterface $now): array
	{
		$max = $this->maxReminders();
		$enqueued = 0;
		$skipped = 0;
		$recipients = 0;

		foreach ($this->participations->listForSurvey((int)$survey->getId(), 'pending') as $p) {
			if ($p->getRespondentUid() === null) {
				continue; // no deliverable identity — nothing to nudge
			}
			$recipients++;
			if ($p->getRemindedCount() >= $max
				|| $this->remindedToday($p->getLastRemindedAt(), $now)) {
				$skipped++;
				continue;
			}
			$outboxId = $this->outbox->enqueue(
				OutboxService::KIND_REMINDER, '',
				[
					'survey_id' => (int)$survey->getId(),
					'to_uid' => $p->getRespondentUid(),
					'participation_id' => (int)$p->getId(),
					'subject' => 'Reminder: ' . $survey->getTitle(),
					'manual' => true,
				],
				'reminder:p:' . $p->getId() . ':' . $p->getRemindedCount());
			if ($outboxId === null) {
				$skipped++;
				continue;
			}
			$this->participations->recordReminder((int)$p->getId(), $now);
			$this->notify?->push($p->getRespondentUid(), 'reminder', (int)$survey->getId(), (string)$survey->getTitle());
			$this->notify?->activity($p->getRespondentUid(), 'reminder', (int)$survey->getId(), (string)$survey->getTitle());
			$enqueued++;
		}

		foreach ($this->invitations->listForSurvey((int)$survey->getId()) as $inv) {
			if (!in_array($inv->getStatus(), ['sent'], true)) {
				continue; // answered/declined/revoked never nagged (NN-05)
			}
			// The participation spine is the recipient state machine when it
			// exists; svc_invitation is only the transport row. Legacy rows without
			// a spine still use the invitation counters directly.
			$spine = $this->participations->findByRef((int)$survey->getId(), 'invite', (int)$inv->getId());
			if ($spine !== null && $spine->getStatus() !== 'pending') {
				continue;
			}
			$recipients++;
			$count = $spine?->getRemindedCount() ?? $inv->getRemindedCount();
			$last = $spine?->getLastRemindedAt() ?? $inv->getLastRemindedAt();
			if ($count >= $max || $this->remindedToday($last, $now)) {
				$skipped++;
				continue;
			}
			if ($this->enqueueInvitationReminder($survey, $inv, $now, null, $spine) !== null) {
				$enqueued++;
			} else {
				$skipped++;
			}
		}

		$this->audit->record('reminder.manual', $actorUid, (int)$survey->getId(),
			['enqueued' => $enqueued, 'skipped' => $skipped]);
		return ['enqueued' => $enqueued, 'skipped' => $skipped, 'recipients' => $recipients];
	}
}
