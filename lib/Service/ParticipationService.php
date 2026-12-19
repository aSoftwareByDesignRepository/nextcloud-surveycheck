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
 *   identified   → 'uid:'+uid for internal users; invitation e-mail keys are
 *                  always opaque ('emh:'+hmac) — never plaintext mailboxes
 *   confidential → 'h:'+hmac(uid|email, survey salt) — linkable to the
 *                  *delivery row*, not to a person without it
 *   anonymous    → 'ah:'+hmac for assigned/invited delivery rows; open/code
 *                  ballots use a random-per-ballot key and never join to
 *                  identity (NN-01, BQ-8 resolution)
 */
class ParticipationService
{
	public const MAX_INVITATIONS_PER_CALL = 500;

	/** ref_type values actually written on participation rows (§10.5). */
	public const CHANNELS = ['assign', 'invite', 'open', 'code'];

	public function __construct(
		private readonly ParticipationMapper $participations,
		private readonly AssignmentMapper $assignments,
		private readonly InvitationMapper $invitations,
		private readonly ShareLinkMapper $shareLinks,
		private readonly IUserManager $userManager,
		private readonly IGroupManager $groupManager,
		private readonly CircleService $circles,
		private readonly RoleService $roles,
		private readonly TokenService $tokens,
		private readonly SanitizeService $sanitize,
		private readonly OptOutService $optOut,
		private readonly AuditService $audit,
		private readonly OutboxService $outbox,
		private readonly \OCP\IDBConnection $db,
		private readonly \OCP\IConfig $config,
		private readonly ConfigService $appConfig,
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
			if (!in_array($type, ['user', 'group', 'circle'], true)
				|| $id === '' || strlen($id) > 64) {
				throw ValidationException::field('targets', 'target_invalid');
			}
			if ($type === 'user') {
				if (!$this->userManager->userExists($id)) {
					throw ValidationException::field('targets', 'user_unknown');
				}
				$uids[$id] = true;
			} elseif ($type === 'group') {
				if (!$this->groupManager->groupExists($id)) {
					throw ValidationException::field('targets', 'group_unknown');
				}
				// §3.2e: authors may target only scopes they belong to. App
				// admins are the instance manager tier in v1.
				if (!$this->roles->isAppAdmin($actorUid)
					&& !$this->groupManager->isInGroup($actorUid, $id)) {
					throw ValidationException::field('targets', 'target_forbidden');
				}
				foreach ($this->groupManager->displayNamesInGroup($id) as $uid => $_) {
					$uids[(string)$uid] = true;
				}
			} else {
				if (!$this->circles->mayTargetCircle($id, $actorUid, $this->roles->isAppAdmin($actorUid))) {
					throw ValidationException::field('targets', 'circle_unknown_or_forbidden');
				}
				$members = $this->circles->localUserIdsInCircle($id);
				if ($members === null) {
					throw ValidationException::field('targets', 'circle_unavailable');
				}
				foreach ($members as $uid) {
					$uids[$uid] = true;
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
			} elseif ($type === 'circle') {
				$hasGroup = true;
				$members = $this->circles->localUserIdsInCircle((string)$a->getTargetId());
				if ($members === null) {
					// A dissolved circle or disabled Circles app makes coverage
					// unknowable. Never use that as permission to delete pending
					// ballots; circle grants/assignments go inert instead.
					$coverageUnknown = true;
					continue;
				}
				foreach ($members as $uid) {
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
		if (!$this->appConfig->getBool('external_invites')) {
			throw new DomainException('feature_disabled', 'External invitations are disabled on this instance.', 403);
		}
		// §11.5: sends are bounded per survey. One call is one author action;
		// a bigger audience is sent in deliberate batches, so a compromised
		// author account cannot queue an unbounded mail backlog in one shot.
		if (count($recipients) > self::MAX_INVITATIONS_PER_CALL) {
			throw ValidationException::field('recipients', 'too_many');
		}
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
			// The spine is also the cross-wave dedupe oracle (edge 48): a
			// legacy/orphan participation row for the same normalized mailbox
			// means this respondent was already delivered once. Do not create a
			// second invitation just because the old svc_invitation row is gone.
			$respondentKey = $this->respondentKey($survey, 'em', $norm);
			if ($this->findInvitationParticipation((int)$survey->getId(), null, $respondentKey, $norm) !== null) {
				$deduped++;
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
				// §10.1/§10.5 spine invariant: the invitation transport row and
				// its participation delivery row commit atomically. The key is
				// the tier-aware opaque mailbox key; the invitation itself is
				// linked only through ref_type/ref_id.
				$p = new Participation();
				$p->setSurveyId((int)$survey->getId());
				$p->setRefType('invite');
				$p->setRefId((int)$inv->getId());
				$p->setRespondentUid(null);
				$p->setRespondentKey($respondentKey);
				$p->setStatus('pending');
				$p->setWave($wave);
				$p->setInvitedAt($now);
				$p->setRemindedCount(0);
				$p->setSource('web');
				$p->setCreatedAt($now);
				$this->participations->insert($p);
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
		if (!$this->appConfig->getBool('public_links')) {
			throw new DomainException('feature_disabled', 'Public links are disabled on this instance.', 403);
		}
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
		// `email` is the long-form alias used by erasure/tests; `em` is the
		// wire identity. Canonicalize both before hashing so casing or alias
		// drift cannot split one respondent into two keys. Internal uids stay
		// byte-exact — Nextcloud account ids are case-sensitive identifiers.
		if (in_array($identityType, ['em', 'email'], true)) {
			$identityType = 'em';
			$identity = $this->sanitize->emailNorm($identity);
		}
		$hashInput = 'svc-part-v1|' . $survey->getId() . '|' . $identityType . '|' . $identity;
		return match ($survey->getTier()) {
			'identified' => $identityType === 'em'
				// Even on the identified tier an e-mail address is never a key.
				// The mailbox remains available on svc_invitation for authorized
				// delivery/manager views; this key only dedupes the delivery row.
				? 'emh:' . hash_hmac('sha256', $hashInput, $this->surveySalt($survey))
				: $identityType . ':' . $identity,
			'confidential' => 'h:' . hash_hmac(
				'sha256', $hashInput, $this->surveySalt($survey)),
			// Anonymous: assigned/invited rows still need a stable dedupe
			// key (edge 1 — a user in two groups gets ONE row). The key is
			// an HMAC, never the uid — and it only lives on the
			// *participation* row (BQ-8: matrix needs it; the ballot joins
			// nothing). Open-link/code ballots use a random key per ballot.
			default => 'ah:' . hash_hmac(
				'sha256', $hashInput, $this->surveySalt($survey)),
		};
	}

	/**
	 * Locate the one invitation participation row by the canonical ref first,
	 * then by canonical and legacy keys. Legacy plaintext/`i:` shapes are
	 * probes only; new writes always use respondentKey().
	 */
	public function findInvitationParticipation(int $surveyId, ?int $invitationId, string $canonicalKey, string $emailNorm): ?Participation
	{
		if ($invitationId !== null) {
			$byRef = $this->participations->findByRef($surveyId, 'invite', $invitationId);
			if ($byRef !== null) {
				return $byRef;
			}
		}
		$byKey = $this->participations->findByKey($surveyId, $canonicalKey);
		if ($byKey !== null) {
			return $byKey;
		}
		$legacy = ['em:' . $emailNorm, 'email:' . $emailNorm];
		if ($invitationId !== null) {
			$legacy[] = 'i:' . $invitationId;
		}
		foreach (array_unique($legacy) as $key) {
			$row = $this->participations->findByKey($surveyId, $key);
			if ($row !== null) {
				return $row;
			}
		}
		return null;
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
