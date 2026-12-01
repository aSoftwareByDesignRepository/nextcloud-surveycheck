<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\Service;

use OCA\SurveyCheck\Db\InvitationMapper;
use OCA\SurveyCheck\Db\OutboxMapper;
use OCA\SurveyCheck\Db\ParticipationMapper;
use OCA\SurveyCheck\Db\ShareLinkMapper;
use OCA\SurveyCheck\Db\VoteCodeMapper;

/**
 * Admin surface (spec §3.3 + US-0xx admin): public-surface dashboard
 * (every live link/invite/code across the instance), mass-revoke kill
 * switch, retention horizon enforcement.
 */
class AdminService
{
	public function __construct(
		private readonly ShareLinkMapper $links,
		private readonly InvitationMapper $invitations,
		private readonly VoteCodeMapper $codes,
		private readonly ParticipationMapper $participations,
		private readonly OutboxMapper $outbox,
		private readonly AuditService $audit,
	) {
	}

	/**
	 * Public-surface dashboard: every live link with its survey + counts —
	 * the "what is exposed to the internet right now" view.
	 *
	 * @return list<array<string,mixed>>
	 */
	public function surfaces(): array
	{
		$out = [];
		foreach ($this->links->listActive() as $link) {
			$out[] = [
				'id' => (int)$link->getId(),
				'survey_id' => $link->getSurveyId(),
				'label' => $link->getLabel(),
				'kiosk' => $link->getKiosk() === 1,
				'embeddable' => $link->getAllowedDomains() !== null,
				'expires_at' => $link->getExpiresAt()?->format('c'),
				'created_at' => $link->getCreatedAt()->format('c'),
			];
		}
		return $out;
	}

	/**
	 * Mass kill-switch: revoke all live links (+ optionally all unused
	 * codes) for a survey or instance-wide when surveyId = null.
	 */
	public function massRevoke(?int $surveyId, string $actorUid): int
	{
		$now = new \DateTime('now', new \DateTimeZone('UTC'));
		$n = 0;
		if ($surveyId !== null) {
			$n += $this->links->revokeForSurvey($surveyId, $now);
			$n += $this->codes->revokeUnused($surveyId, $now);
		} else {
			foreach ($this->links->listActive() as $link) {
				$n += $this->links->revoke((int)$link->getId(), $now);
			}
		}
		$this->audit->record('admin.mass_revoke', $actorUid, $surveyId, ['count' => $n]);
		return $n;
	}

	/**
	 * Dashboard counters — open surveys, live surfaces, queued mail,
	 * pending moderation. One row per surface family.
	 *
	 * @return array<string,int>
	 */
	public function stats(): array
	{
		return [
			'live_links' => $this->links->countLive(),
			'queued_mail' => $this->outbox->countQueued(),
			'external_this_month' => $this->participations->countExternalThisMonth(),
		];
	}

	/**
	 * Per-owner activity roll-up for the admin owner inbox: who owns
	 * live surfaces right now.
	 *
	 * @return list<array{uid:string,live_links:int}>
	 */
	public function ownerInbox(): array
	{
		$byOwner = [];
		foreach ($this->links->listActive() as $link) {
			$owner = $link->getCreatedBy();
			$byOwner[$owner] = ($byOwner[$owner] ?? 0) + 1;
		}
		$out = [];
		foreach ($byOwner as $uid => $n) {
			$out[] = ['uid' => $uid, 'live_links' => $n];
		}
		usort($out, static fn($a, $b): int => $b['live_links'] <=> $a['live_links']);
		return $out;
	}
}
