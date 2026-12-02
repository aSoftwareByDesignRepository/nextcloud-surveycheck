<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\Service;

use OCA\SurveyCheck\Db\InvitationMapper;
use OCA\SurveyCheck\Db\Outcome;
use OCA\SurveyCheck\Db\OutcomeMapper;
use OCA\SurveyCheck\Db\ParticipationMapper;
use OCA\SurveyCheck\Db\Survey;

/**
 * Close-the-loop outcomes (MH-25, US-070): the owner publishes an outcome
 * note; participants get it via the tier-bound channel — identified/
 * confidential via mail (outbox), anonymous via the revisit page
 * (they have no reachable address by design).
 * Outcomes are append-only (a timeline, never edited away).
 */
class OutcomeService
{
	public function __construct(
		private readonly OutcomeMapper $outcomes,
		private readonly ParticipationMapper $participations,
		private readonly InvitationMapper $invitations,
		private readonly OutboxService $outbox,
		private readonly SanitizeService $sanitize,
		private readonly AuditService $audit,
	) {
	}

	/**
	 * Publish an outcome — append-only, audit-logged, mailed to reachable
	 * participants (assigned uids resolve via IUserManager mail lookup;
	 * invitation-bound via their stored e-mail).
	 */
	public function publish(Survey $survey, string $body, string $actorUid): Outcome
	{
		$body = $this->sanitize->plainText($body, 10_000);
		if ($body === '') {
			throw new \InvalidArgumentException('empty outcome');
		}
		$row = new Outcome();
		$row->setSurveyId((int)$survey->getId());
		$row->setBody($body);
		$row->setPublishedBy($actorUid);
		$row->setPublishedAt(new \DateTime('now', new \DateTimeZone('UTC')));
		$row = $this->outcomes->insert($row);

		// Tier-bound delivery: reachable participants get the note mailed.
		// Identified/confidential invitation respondents are reachable through
		// the invitation transport row even though the spine deliberately keeps
		// respondent_uid null. Anonymous remains unreachable by construction.
		if ($survey->getTier() !== 'anonymous') {
			$answered = $this->participations->listForSurvey((int)$survey->getId(), 'answered');
			$invitationIds = [];
			foreach ($answered as $p) {
				if ($p->getRefType() === 'invite' && $p->getRefId() !== null) {
					$invitationIds[] = (int)$p->getRefId();
				}
			}
			$invitationById = [];
			foreach ($this->invitations->listForIds($invitationIds) as $inv) {
				$invitationById[(int)$inv->getId()] = $inv;
			}

			// Recipient-level dedupe: two assignment rows for one uid, or a
			// duplicated pre-spine invitation participation, produce one mail.
			$recipients = [];
			foreach ($answered as $p) {
				if ($p->getRespondentUid() !== null) {
					$key = 'u:' . $p->getRespondentUid();
					$recipients[$key] ??= [
						'to' => '',
						'payload' => [
							'survey_id' => (int)$survey->getId(),
							'to_uid' => $p->getRespondentUid(),
							'participation_id' => (int)$p->getId(),
							'subject' => 'Outcome published: ' . $survey->getTitle(),
							'body' => $body,
						],
						'dedupe' => 'outcome:' . $row->getId() . ':' . $key,
					];
					continue;
				}
				if ($p->getRefType() !== 'invite' || $p->getRefId() === null) {
					continue;
				}
				$inv = $invitationById[(int)$p->getRefId()] ?? null;
				if ($inv === null || $inv->getEmail() === '') {
					continue; // retention-erased or malformed transport row
				}
				$key = 'i:' . (int)$inv->getId();
				$recipients[$key] ??= [
					'to' => $inv->getEmail(),
					'payload' => [
						'survey_id' => (int)$survey->getId(),
						'invitation_id' => (int)$inv->getId(),
						'participation_id' => (int)$p->getId(),
						'subject' => 'Outcome published: ' . $survey->getTitle(),
						'body' => $body,
					],
					'dedupe' => 'outcome:' . $row->getId() . ':' . $key,
				];
			}
			foreach ($recipients as $recipient) {
				$this->outbox->enqueue(
					OutboxService::KIND_OUTCOME,
					$recipient['to'],
					$recipient['payload'],
					$recipient['dedupe']);
			}
		}
		$this->audit->record('outcome.publish', $actorUid, (int)$survey->getId(), []);
		return $row;
	}

	/** @return list<Outcome> append-only timeline */
	public function timeline(Survey $survey): array
	{
		return $this->outcomes->listForSurvey((int)$survey->getId());
	}
}
