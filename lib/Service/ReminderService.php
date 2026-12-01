<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\Service;

use OCA\SurveyCheck\Db\AssignmentMapper;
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

	/**
	 * Due T-x offset for a deadline, or null. UTC-day precision —
	 * reminder day = due_day - offset, compared by day, not instant.
	 * `remindedCount` already equals the number of offsets crossed is NOT
	 * assumed; we return the earliest due-but-permissible offset and let
	 * the caller mark it.
	 */
	public function dueOffset(\DateTimeInterface $now, \DateTimeInterface $dueAt, int $remindedCount): ?int
	{
		$max = $this->config->getInt('reminder_max') ?: 3;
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

		if ($dueAt !== null) {
			foreach ($this->participations->listForSurvey((int)$survey->getId(), 'pending') as $p) {
				// NN-05: pending rows only — answered/declined never nagged.
				$offset = $this->dueOffset($now, $dueAt, $p->getRemindedCount());
				if ($offset === null || $p->getRespondentUid() === null) {
					continue;
				}
				$this->outbox->enqueue(
					OutboxService::KIND_REMINDER, '',
					[
						'survey_id' => (int)$survey->getId(),
						'to_uid' => $p->getRespondentUid(),
						'participation_id' => (int)$p->getId(),
						'subject' => 'Reminder: ' . $survey->getTitle(),
						'offset_days' => $offset,
					],
					'reminder:p:' . $p->getId() . ':' . $p->getRemindedCount());
				$this->participations->recordReminder((int)$p->getId(), $now);
				$this->notify?->push($p->getRespondentUid(), 'reminder', (int)$survey->getId(), (string)$survey->getTitle());
				$this->notify?->activity($p->getRespondentUid(), 'reminder', (int)$survey->getId(), (string)$survey->getTitle());
				$sent++;
			}
		}

		// Invitations: reminder applies to sent-but-unanswered rows.
		if ($dueAt !== null) {
			foreach ($this->invitations->listForSurvey((int)$survey->getId()) as $inv) {
				if (!in_array($inv->getStatus(), ['sent'], true)) {
					continue;
				}
				$offset = $this->dueOffset($now, $dueAt, $inv->getRemindedCount());
				if ($offset === null) {
					continue;
				}
				$original = $this->outbox->payloadForInvitation((int)$inv->getId()) ?? [];
				$this->outbox->enqueue(
					OutboxService::KIND_REMINDER, $inv->getEmail(),
					[
						'survey_id' => (int)$survey->getId(),
						'invitation_id' => (int)$inv->getId(),
						'subject' => 'Reminder: ' . $survey->getTitle(),
						'offset_days' => $offset,
						'link' => (string)($original['link'] ?? ''),
					],
					'reminder:i:' . $inv->getId() . ':' . $inv->getRemindedCount());
				$this->invitations->recordReminder((int)$inv->getId(), $now);
				$sent++;
			}
		}
		if ($sent > 0) {
			$this->audit->record('reminder.run', 'system', (int)$survey->getId(), ['count' => $sent]);
		}
		return $sent;
	}
}
