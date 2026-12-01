<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\Service;

use OCA\SurveyCheck\Db\Assignment;
use OCA\SurveyCheck\Db\AssignmentMapper;
use OCA\SurveyCheck\Db\Invitation;
use OCA\SurveyCheck\Db\InvitationMapper;
use OCA\SurveyCheck\Db\Participation;
use OCA\SurveyCheck\Db\ParticipationMapper;
use OCA\SurveyCheck\Db\ShareLink;
use OCA\SurveyCheck\Db\ShareLinkMapper;
use OCA\SurveyCheck\Db\Survey;
use OCA\SurveyCheck\Exception\DomainException;
use OCA\SurveyCheck\Exception\ValidationException;
use OCA\SurveyCheck\Support\UniqueConflict;
use OCP\IGroupManager;
use OCP\IUserManager;

/**
 * Participation spine (spec §10.5): assignments → participation rows
 * (dedupe across group overlap, edge 1), invitations → e-mail single-use
 * tokens, open links → `open` participation rows on first submit.
 *
 * respondent_key derivation is TIER-AWARE:
 *   identified   → 'uid:'+uid | 'em:'+email_norm
 *   confidential → 'h:'+hmac(uid|email, survey salt) — linkable to the
 *                  *delivery row*, not to a person without it
 *   anonymous    → 'a:'+random-per-ballot — one row per ballot, structurally
 *                  no join to identity (NN-01); matrix still tracks
 *                  answered-status per delivery row (BQ-8 resolution)
 */
class ParticipationService
{
	/** ref_type values actually written on participation rows (§10.5). */
	public const CHANNELS = ['assign', 'invite', 'open', 'code'];

	public function __construct(
		private readonly ParticipationMapper $participations,
		private readonly AssignmentMapper $assignments,
		private readonly InvitationMapper $invitations,
		private readonly ShareLinkMapper $shareLinks,
		private readonly IUserManager $userManager,
		private readonly IGroupManager $groupManager,
		private readonly TokenService $tokens,
		private readonly SanitizeService $sanitize,
		private readonly OptOutService $optOut,
		private readonly AuditService $audit,
		private readonly OutboxService $outbox,
		private readonly \OCP\IDBConnection $db,
		private readonly \OCP\IConfig $config,
		private readonly ?NotifyService $notify = null,
	) {
	}

	/**
	 * Fan out assignments to users/groups → deduped participation rows.
	 * A user in two assigned groups gets ONE row (edge 1).
	 *
	 * @param list<array{type:string,id:string}> $targets type=user|group
	 * @return array{created:int,deduped:int,targets:int}
	 * @throws ValidationException
	 */
	public function createAssignments(
		Survey $survey,
		array $targets,
		?\DateTime $dueAt,
		string $wave,
		string $actorUid,
	): array {
		if (!in_array($wave, ['pilot', 'full'], true)) {
			throw ValidationException::field('wave', 'wave_invalid');
		}
		// One assignment row per real user/group target — the rows ARE the
		// target list MembershipReconcileJob reads (join/leave edges). Ids
		// are capped at the column width: an overlong id would truncate
		// silently (or error in strict mode) and fan out to a ghost.
		$distinct = [];
		$uids = [];
		foreach ($targets as $t) {
			$type = (string)(is_array($t) ? ($t['type'] ?? '') : '');
			$id = (string)(is_array($t) ? ($t['id'] ?? '') : '');
			if (!in_array($type, ['user', 'group'], true)
				|| $id === '' || strlen($id) > 64) {
				throw ValidationException::field('targets', 'target_invalid');
			}
			if ($type === 'user') {
				if (!$this->userManager->userExists($id)) {
					throw ValidationException::field('targets', 'user_unknown');
				}
				$uids[$id] = true;
			} else {
				if (!$this->groupManager->groupExists($id)) {
					throw ValidationException::field('targets', 'group_unknown');
				}
				foreach ($this->groupManager->displayNamesInGroup($id) as $uid => $_) {
					$uids[(string)$uid] = true;
				}
			}
			$distinct[$type . '|' . $id] = [$type, $id];
		}
		if ($distinct === []) {
			throw ValidationException::field('targets', 'targets_required');
		}

		$now = new \DateTime('now', new \DateTimeZone('UTC'));
		$this->db->beginTransaction();
		try {
			// Idempotent re-assign: the (survey,type,id) unique slot makes a
			// repeated target reuse its row instead of failing.
			foreach ($distinct as [$type, $id]) {
				if ($this->assignments->findTarget((int)$survey->getId(), $type, $id) !== null) {
					continue;
				}
				$assignment = new Assignment();
				$assignment->setSurveyId((int)$survey->getId());
				$assignment->setTargetType($type);
				$assignment->setTargetId($id);
				$assignment->setDueAt($dueAt);
				$assignment->setWave($wave);
				$assignment->setCreatedBy($actorUid);
				$assignment->setCreatedAt($now);
				try {
					$this->assignments->insert($assignment);
				} catch (\Throwable $e) {
					if (!UniqueConflict::isUniqueConstraintViolation($e)) {
						throw $e;
					}
				}
			}

			$created = 0;
			$deduped = 0;
			foreach (array_keys($uids) as $uid) {
				if ($this->insertAssignParticipation($survey, $uid, $wave, $now, true)) {
					$created++;
				} else {
					$deduped++;
				}
			}
			$this->audit->record('assign.fanout', $actorUid, (int)$survey->getId(),
				['count' => $created, 'wave' => $wave]);
			$this->db->commit();
			return ['created' => $created, 'deduped' => $deduped, 'targets' => count($uids)];
		} catch (\Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
	}

	/**
	 * Group-membership reconcile (spec §10.5, edge 2) for ONE survey:
	 *   join  → members of assigned groups who have no participation row
	 *           yet get a pending row (deduped by respondent_key)
	 *   leave → pending assign rows of users no longer covered by ANY
	 *           current user/group assignment are removed; answered and
	 *           declined rows survive (the matrix stays honest) and
	 *           non-assign rows (invite/open/code) are never touched.
	 *
	 * Fail-safe: an unrecognized legacy target row means coverage cannot be
	 * computed completely — the removal pass is skipped for that survey.
	 *
	 * @return array{added:int,removed:int}
	 */
	public function reconcileGroupMembership(Survey $survey): array
	{
		$assignments = $this->assignments->listForSurvey((int)$survey->getId());
		$hasGroup = false;
		$coverageUnknown = false;
		$covered = [];
		$waves = [];
		foreach ($assignments as $a) {
			$type = $a->getTargetType();
			if ($type === 'user') {
				$id = (string)$a->getTargetId();
				$covered[$id] = true;
				$waves[$id] = $waves[$id] ?? $a->getWave();
			} elseif ($type === 'group') {
				$hasGroup = true;
				$gid = (string)$a->getTargetId();
				if (!$this->groupManager->groupExists($gid)) {
					continue; // deleted group covers nobody
				}
				foreach ($this->groupManager->displayNamesInGroup($gid) as $uid => $_) {
					$uid = (string)$uid;
					$covered[$uid] = true;
					$waves[$uid] = $waves[$uid] ?? $a->getWave();
				}
			} else {
				// Legacy/foreign rows carry no readable target list — never
				// reconcile-remove against incomplete coverage.
				$coverageUnknown = true;
			}
		}
		if (!$hasGroup) {
			return ['added' => 0, 'removed' => 0];
		}

		$now = new \DateTime('now', new \DateTimeZone('UTC'));
		$added = 0;
		foreach (array_keys($covered) as $uid) {
			// Notify like a fan-out assignment: a joiner otherwise never
			// learns the ballot exists until the first reminder.
			if ($this->insertAssignParticipation($survey, $uid, $waves[$uid] ?? 'full', $now, true)) {
				$added++;
			}
		}

		$removed = 0;
		if (!$coverageUnknown) {
			foreach ($this->participations->listForSurvey((int)$survey->getId(), 'pending') as $p) {
				if ($p->getRefType() !== 'assign') {
					continue;
				}
				$uid = $p->getRespondentUid();
				if ($uid === null || $uid === '') {
					continue;
				}
				if (!isset($covered[$uid])) {
					$this->participations->deleteById((int)$p->getId());
					$removed++;
				}
			}
		}
		if ($added > 0 || $removed > 0) {
			$this->audit->record('assign.reconcile', 'system', (int)$survey->getId(),
				['added' => $added, 'removed' => $removed]);
		}
		return ['added' => $added, 'removed' => $removed];
	}

	/**
	 * Insert one deduped pending assign participation row. Returns false
	 * when the respondent already has a row (any status — an answered or
	 * declined ballot is never reset). Anonymous tier still stores uid on
	 * the participation row — matrix/reminders need it (BQ-8); the ballot
	 * never joins.
	 */
	private function insertAssignParticipation(Survey $survey, string $uid, string $wave, \DateTime $now, bool $withNotify): bool
	{
		$key = $this->respondentKey($survey, 'uid', $uid);
		if ($this->participations->findByKey((int)$survey->getId(), $key) !== null) {
			return false;
		}
		$p = new Participation();
		$p->setSurveyId((int)$survey->getId());
		$p->setRefType('assign');
		$p->setRefId(null);
		$p->setRespondentUid($uid);
		$p->setRespondentKey($key);
		$p->setStatus('pending');
		$p->setWave($wave);
		$p->setInvitedAt($now);
		$p->setRemindedCount(0);
		$p->setSource('web');
		$p->setCreatedAt($now);
		try {
			$this->participations->insert($p);
			if ($withNotify) {
				$this->notify?->push($uid, 'assigned', (int)$survey->getId(), (string)$survey->getTitle());
				$this->notify?->activity($uid, 'assigned', (int)$survey->getId(), (string)$survey->getTitle());
			}
			return true;
		} catch (\Throwable $e) {
			if (!UniqueConflict::isUniqueConstraintViolation($e)) {
				throw $e;
			}
			return false;
		}
	}

	/**
	 * Create e-mail invitations (dedupe per survey+email_norm; opt-out
	 * suppressed at import AND send time — MH-24).
	 *
	 * @param list<array{email:string,name?:string,org?:string}> $recipients
	 * @return array{created:int,deduped:int,suppressed:int,invalid:int,links:list<string>}
	 */
	public function createInvitations(
		Survey $survey,
		array $recipients,
		?\DateTime $sendAfter,
		string $wave,
		string $actorUid,
		string $baseUrl,
		bool $send = false,
	): array {
		$now = new \DateTime('now', new \DateTimeZone('UTC'));
		$created = 0;
		$deduped = 0;
		$suppressed = 0;
		$invalid = 0;
		$links = [];
		foreach ($recipients as $r) {
			// tolerate plain strings as well as {email:…} objects — web UI,
			// CSV import and companions all hit this contract.
			$email = trim((string)(is_array($r) ? ($r['email'] ?? '') : $r));
			$norm = $this->sanitize->emailNorm($email);
			if (!$this->sanitize->validEmail($email)) {
				$invalid++;
				continue;
			}
			if ($this->invitations->findByEmail((int)$survey->getId(), $norm) !== null) {
				$deduped++;
				continue;
			}
			if ($this->optOut->isSuppressed($email, (int)$survey->getId())) {
				$suppressed++;
				continue;
			}
			$rawToken = $this->tokens->generate();
			$inv = new Invitation();
			$inv->setSurveyId((int)$survey->getId());
			$inv->setEmail($email);
			$inv->setEmailNorm($norm);
			$inv->setDisplayName(isset($r['name']) ? $this->sanitize->title((string)$r['name'], 120) : null);
			$inv->setOrgUnit(isset($r['org']) ? $this->sanitize->title((string)$r['org'], 128) : null);
			$inv->setTokenHash($this->tokens->hash($rawToken));
			$inv->setStatus('pending');
			$inv->setWave($wave);
			$inv->setSendAfter($sendAfter ?? ($send ? $now : null));
			$inv->setRemindedCount(0);
			$inv->setCreatedBy($actorUid);
			$inv->setCreatedAt($now);
			try {
				$this->db->beginTransaction();
				$inv = $this->invitations->insert($inv);
				if ($send || $sendAfter !== null) {
					$this->outbox->enqueue(
						OutboxService::KIND_INVITE, $email,
						[
							'survey_id' => (int)$survey->getId(),
							'invitation_id' => (int)$inv->getId(),
							'subject' => 'Invitation: ' . (string)$survey->getTitle(),
							// raw token — the ONLY place the link still exists;
							// the row stores only token_hash.
							'link' => $baseUrl . '/i/' . $rawToken,
						],
						'invite:' . $inv->getId(), $sendAfter);
				}
				$this->db->commit();
				$created++;
				$links[] = $baseUrl . '/i/' . $rawToken;
			} catch (\Throwable $e) {
				$this->db->rollBack();
				if (!UniqueConflict::isUniqueConstraintViolation($e)) {
					throw $e;
				}
				$deduped++;
			}
		}
		$this->audit->record('invite.create', $actorUid, (int)$survey->getId(),
			['count' => $created, 'wave' => $wave]);
		return [
			'created' => $created, 'deduped' => $deduped,
			'suppressed' => $suppressed, 'invalid' => $invalid, 'links' => $links,
		];
	}

	/**
	 * Open share link (hashed token). Free tier: 1 concurrent (§12.4e).
	 */
	public function createShareLink(
		Survey $survey,
		?string $label,
		?\DateTime $expiresAt,
		array $allowedDomains,
		bool $kiosk,
		string $actorUid,
	): array {
		$raw = $this->tokens->generate();
		$link = new ShareLink();
		$link->setSurveyId((int)$survey->getId());
		$link->setTokenHash($this->tokens->hash($raw));
		$link->setPurpose('submit');
		$link->setAllowedDomains($allowedDomains !== []
			? (string)json_encode(array_values(array_unique($allowedDomains)), JSON_THROW_ON_ERROR)
			: null);
		$link->setKiosk($kiosk ? 1 : 0);
		$link->setLabel($label !== null ? $this->sanitize->title($label, 128) : null);
		$link->setExpiresAt($expiresAt);
		$link->setCreatedBy($actorUid);
		$link->setCreatedAt(new \DateTime('now', new \DateTimeZone('UTC')));
		$link = $this->shareLinks->insert($link);
		$this->audit->record('link.create', $actorUid, (int)$survey->getId(),
			['kind' => $kiosk ? 'kiosk' : 'link']);
		return ['id' => (int)$link->getId(), 'token' => $raw];
	}

	/**
	 * respondent_key per tier (§10.3): the single point of identity-shape
	 * truth — submission + draft + amend all derive through here.
	 */
	public function respondentKey(Survey $survey, string $identityType, string $identity): string
	{
		return match ($survey->getTier()) {
			'identified' => $identityType . ':' . $identity,
			'confidential' => 'h:' . hash_hmac(
				'sha256',
				'svc-part-v1|' . $survey->getId() . '|' . $identityType . '|' . $identity,
				$this->surveySalt($survey)),
			// Anonymous: assigned/invited rows still need a stable dedupe
			// key (edge 1 — a user in two groups gets ONE row). The key is
			// an HMAC, never the uid — and it only lives on the
			// *participation* row (BQ-8: matrix needs it; the ballot joins
			// nothing). Open-link/code ballots use a random key per ballot.
			default => 'ah:' . hash_hmac(
				'sha256',
				'svc-part-v1|' . $survey->getId() . '|' . $identityType . '|' . $identity,
				$this->surveySalt($survey)),
		};
	}

	/**
	 * Per-survey HMAC key derived from the instance secret — stable, so the
	 * same (survey,identity) maps to the same key (dedupe), but unlinkable
	 * across surveys and irreversible to the raw uid/email (§10.3).
	 */
	private function surveySalt(Survey $survey): string
	{
		$secret = $this->config->getSystemValueString('secret', '');
		if ($secret === '') {
			throw new \RuntimeException('Nextcloud instance secret is not configured');
		}
		return hash_hmac(
			'sha256',
			'svc-salt-v1|' . $survey->getId(),
			$secret);
	}
}
