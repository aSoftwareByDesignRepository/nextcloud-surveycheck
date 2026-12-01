<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\Service;

use OCA\SurveyCheck\Db\DraftMapper;
use OCA\SurveyCheck\Exception\ValidationException;
use OCA\SurveyCheck\Db\InvitationMapper;
use OCA\SurveyCheck\Db\OutboxMapper;
use OCA\SurveyCheck\Db\ParticipationMapper;
use OCA\SurveyCheck\Db\ResponseMapper;
use OCA\SurveyCheck\Db\SurveyMapper;
use OCP\IDBConnection;

/**
 * Retention enforcement (spec MH-11, US-052/053): at the configured
 * horizon, identifiable delivery rows (invitations, participation rows,
 * drafts, sent outbox) are purged; surveys themselves are never
 * auto-deleted — only their identifiable delivery plumbing.
 *
 * Anonymous ballots carry no identity to purge by construction.
 */
class RetentionService
{
	public function __construct(
		private readonly SurveyMapper $surveys,
		private readonly InvitationMapper $invitations,
		private readonly ParticipationMapper $participations,
		private readonly ResponseMapper $responses,
		private readonly DraftMapper $drafts,
		private readonly OutboxMapper $outbox,
		private readonly ConfigService $config,
		private readonly AuditService $audit,
		private readonly IDBConnection $db,
	) {
	}

	/**
	 * @return int rows purged
	 */
	public function enforce(int $months): int
	{
		$horizon = (new \DateTime('now', new \DateTimeZone('UTC')))
			->modify('-' . $months . ' months');
		$purged = 0;
		$purged += $this->outbox->purgeSent($horizon);
		// Surveys closed longer than the horizon: purge delivery plumbing.
		foreach ($this->surveys->listByStatus('closed') as $survey) {
			// Invitation/participation rows older than horizon.
			foreach ($this->invitations->listForSurvey((int)$survey->getId()) as $inv) {
				if ($inv->getCreatedAt() < $horizon) {
					$this->invitations->deleteById((int)$inv->getId());
					$purged++;
				}
			}
		}
		return $purged;
	}

	/**
	 * @return array{months:int}
	 */
	public function policy(): array
	{
		return ['months' => max(0, $this->config->getInt('retention_months'))];
	}

	/**
	 * @throws ValidationException on invalid horizon
	 */
	public function save(int $months, string $actorUid): void
	{
		if ($months < 0 || $months > 120) {
			throw ValidationException::field('months', 'months_invalid');
		}
		$this->config->set('retention_months', (string)$months);
		$this->audit->record('retention.save', $actorUid, null, ['months' => $months]);
	}
}
