<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\Service;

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
		if ($survey->getTier() !== 'anonymous') {
			foreach ($this->participations->listForSurvey((int)$survey->getId(), 'answered') as $p) {
				if ($p->getRespondentUid() === null) {
					continue;
				}
				$this->outbox->enqueue(
					OutboxService::KIND_OUTCOME,
					'', // resolved from to_uid at send
					[
						'survey_id' => (int)$survey->getId(),
						'to_uid' => $p->getRespondentUid(),
						'subject' => 'Outcome published: ' . $survey->getTitle(),
						'body' => $body,
					],
					'outcome:' . $row->getId() . ':' . $p->getId());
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
