<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\Service;

use OCA\SurveyCheck\Db\Outbox;
use OCA\SurveyCheck\Db\OutboxMapper;
use OCA\SurveyCheck\Support\UniqueConflict;

/**
 * Durable mail outbox (spec §11.5): every send lands as a row FIRST;
 * the job claims (status queued→sending CAS), sends, marks sent —
 * claim-after-delivery, never mark-then-send. `dedupe_key` makes a
 * re-enqueue of the same logical mail a no-op.
 */
class OutboxService
{
	public const KIND_INVITE = 'invite';
	public const KIND_REMINDER = 'reminder';
	public const KIND_NOTIFY = 'notify';
	public const KIND_OUTCOME = 'outcome';
	/** Copy of the respondent's own answers (US-009) — identified/confidential only. */
	public const KIND_RECEIPT = 'receipt';

	private const MAX_ATTEMPTS = 5;

	public function __construct(
		private readonly OutboxMapper $mapper,
		private readonly OptOutService $optOut,
	) {
	}

	/**
	 * Enqueue a mail. Idempotent by dedupe_key — a reminder re-enqueue or a
	 * double-call can't produce two mails.
	 *
	 * @param array<string,mixed> $payload template vars (subject, body, links)
	 */
	public function enqueue(
		string $kind,
		string $toEmail,
		array $payload,
		string $dedupeKey,
		?\DateTime $sendAfter = null,
	): ?int {
		$optSurvey = isset($payload['survey_id']) ? (int)$payload['survey_id'] : 0;
		if ($this->optOut->isSuppressed($toEmail, $optSurvey)) {
			return null; // suppression honored at enqueue (and again at send)
		}
		$row = new Outbox();
		$row->setKind($kind);
		$row->setSurveyId($optSurvey > 0 ? $optSurvey : null);
		$row->setParticipationId(isset($payload['participation_id']) ? (int)$payload['participation_id'] : null);
		$row->setInvitationId(isset($payload['invitation_id']) ? (int)$payload['invitation_id'] : null);
		$row->setToEmail($toEmail !== '' ? $toEmail : null);
		$row->setToUid(isset($payload['to_uid']) ? (string)$payload['to_uid'] : null);
		$row->setPayloadJson((string)json_encode($payload, JSON_THROW_ON_ERROR));
		$row->setDedupeKey($dedupeKey);
		$row->setStatus('pending');
		$row->setAttempts(0);
		$row->setSendAfter($sendAfter ?? new \DateTime('now', new \DateTimeZone('UTC')));
		$row->setCreatedAt(new \DateTime('now', new \DateTimeZone('UTC')));
		try {
			$row = $this->mapper->insert($row);
			return (int)$row->getId();
		} catch (\Throwable $e) {
			if (UniqueConflict::isUniqueConstraintViolation($e)) {
				return null; // already queued — idempotent by design
			}
			throw $e;
		}
	}

	/** Structural payload of the latest mail for an invitation, when present. */
	public function payloadForInvitation(int $invitationId): ?array
	{
		$row = $this->mapper->findLatestForInvitation($invitationId);
		if ($row === null) {
			return null;
		}
		$payload = json_decode((string)$row->getPayloadJson(), true);
		return is_array($payload) ? $payload : null;
	}

	/**
	 * Claim the next due batch for the worker. CAS per row — two cron
	 * processes can never both claim the same mail.
	 *
	 * @return list<Outbox>
	 */
	public function claimDue(int $limit = 50): array
	{
		$claimed = [];
		foreach ($this->mapper->listDue(new \DateTime('now', new \DateTimeZone('UTC')), $limit) as $row) {
			if ($this->mapper->claim((int)$row->getId()) === 1) {
				$row->setStatus('claimed');
				$claimed[] = $row;
			}
		}
		return $claimed;
	}

	public function markSent(int $id): void
	{
		$this->mapper->markSent($id, new \DateTime('now', new \DateTimeZone('UTC')));
	}

	/** Backoff retry; terminal failure at MAX_ATTEMPTS. */
	public function markFailed(int $id, string $error, int $attempts): void
	{
		if ($attempts >= self::MAX_ATTEMPTS) {
			$this->mapper->markFailed($id, $error, null);
			return;
		}
		$retry = new \DateTime('@' . (time() + min(3600, 60 * (2 ** $attempts))));
		$this->mapper->markFailed($id, $error, $retry->setTimezone(new \DateTimeZone('UTC')));
	}

	public function suppress(int $id): void
	{
		$this->mapper->markSuppressed($id);
	}
}
