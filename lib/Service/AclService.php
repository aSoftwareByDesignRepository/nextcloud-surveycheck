<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\Service;

use OCA\SurveyCheck\Db\Survey;
use OCA\SurveyCheck\Db\SurveyAcl;
use OCA\SurveyCheck\Db\SurveyAclMapper;
use OCA\SurveyCheck\Exception\ValidationException;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IUserManager;

/**
 * Per-survey ACL (spec §3): level ladder
 * owner > manager > creator? no — owner|manager|moderator|analyst|viewer.
 *
 *   viewer    → read results
 *   analyst   → viewer + exports
 *   moderator → analyst + suggestion moderation
 *   manager   → moderator + survey edit/lifecycle/delivery
 *   owner     → everything incl. delete + ACL writes (survey.owner_uid)
 *
 * App admins act as owner on every survey (break-glass, audit-logged).
 */
class AclService
{
	public const LEVELS = ['viewer', 'analyst', 'moderator', 'manager'];
	public const RANK = [
		'viewer' => 1, 'analyst' => 2, 'moderator' => 3, 'manager' => 4, 'owner' => 5,
	];

	public function __construct(
		private readonly SurveyAclMapper $mapper,
		private readonly RoleService $roles,
		private readonly IUserManager $userManager,
		private readonly IGroupManager $groupManager,
		private readonly CircleService $circles,
		private readonly AuditService $audit,
		private readonly LicenseService $license,
		private readonly IDBConnection $db,
	) {
	}

	/**
	 * Effective level for a user on a survey ('none' when no access).
	 */
	public function levelFor(Survey $survey, string $uid): string
	{
		if ($uid === $survey->getOwnerUid() || $this->roles->isAppAdmin($uid)) {
			return 'owner';
		}
		$best = 'none';
		foreach ($this->mapper->listForSurvey((int)$survey->getId()) as $grant) {
			$match = match ($grant->getGranteeType()) {
				'user' => $grant->getGranteeId() === $uid,
				'group' => $this->groupManager->isInGroup($uid, $grant->getGranteeId()),
				// Circle membership is deliberately resolved live (§3.2d):
				// leaving the circle removes access on the very next read.
				'circle' => $this->circles->isUserInCircle($uid, $grant->getGranteeId()),
				default => false,
			};
			if ($match && (self::RANK[$grant->getLevel()] ?? 0) > (self::RANK[$best] ?? 0)) {
				$best = $grant->getLevel();
			}
		}
		return $best;
	}

	public function atLeast(Survey $survey, string $uid, string $level): bool
	{
		return (self::RANK[$this->levelFor($survey, $uid)] ?? 0) >= self::RANK[$level];
	}

	/**
	 * Replace the whole ACL for a survey (owner-level call).
	 *
	 * @param list<array{type:string,id:string,level:string}> $grants
	 * @throws ValidationException uid/gid existence — api-security §2
	 */
	public function replaceAcl(int $surveyId, array $grants, string $actorUid): void
	{
		foreach ($grants as $g) {
			$type = (string)($g['type'] ?? '');
			$gid = (string)($g['id'] ?? '');
			$level = (string)($g['level'] ?? '');
			if (!in_array($type, ['user', 'group', 'circle'], true)
				|| !in_array($level, self::LEVELS, true)) {
				throw ValidationException::field('acl', 'acl_invalid');
			}
			// Existence leg: deleted users/groups leave stale member rows —
			// a membership-only check accepts ghosts (api-security §2).
			if ($type === 'user' && !$this->userManager->userExists($gid)) {
				throw ValidationException::field('acl', 'user_unknown');
			}
			if ($type === 'group' && !$this->groupManager->groupExists($gid)) {
				throw ValidationException::field('acl', 'group_unknown');
			}
			if ($type === 'circle' && !$this->circles->circleExists($gid)) {
				throw ValidationException::field('acl', 'circle_unknown');
			}
		}
		$this->enforceSeatCap($surveyId, $grants);
		// Delete+rewrite inside one transaction: a mid-write failure must
		// never leave a partial ACL (an absent manager grant is a lockout,
		// a half-written one is a silent permission drift).
		$this->db->beginTransaction();
		try {
			$this->mapper->deleteForSurvey($surveyId);
			foreach ($grants as $g) {
				$row = new SurveyAcl();
				$row->setSurveyId($surveyId);
				$row->setGranteeType((string)$g['type']);
				$row->setGranteeId((string)$g['id']);
				$row->setLevel((string)$g['level']);
				$row->setGrantedBy($actorUid);
				$row->setGrantedAt(new \DateTime('now', new \DateTimeZone('UTC')));
				$this->mapper->insert($row);
			}
			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
		$this->audit->record('acl.replace', $actorUid, $surveyId, ['count' => count($grants)]);
	}

	/**
	 * Hard seat enforcement (spec §13.2): granting a NEW author/manager
	 * seat beyond the licensed seat limit is refused with an honest
	 * `seats_exhausted` field error. Existing seats stay valid even when
	 * the instance is already over cap (license downgrade, membership
	 * churn) — only net-new seat holders are blocked.
	 *
	 * The check evaluates the PROSPECTIVE post-write seat set (stored
	 * rows of this survey replaced by the proposed grants) so a group
	 * expansion that would push the instance over cap is caught before
	 * anything is written.
	 *
	 * @param list<array{type:string,id:string,level:string}> $grants
	 */
	private function enforceSeatCap(int $surveyId, array $grants): void
	{
		$hasManagerGrant = false;
		foreach ($grants as $g) {
			if ((string)($g['level'] ?? '') === 'manager') {
				$hasManagerGrant = true;
				break;
			}
		}
		if (!$hasManagerGrant) {
			return;
		}
		$current = $this->license->seatHolders();
		$prospective = $this->license->seatHolders($surveyId, $grants);
		$newHolders = array_diff($prospective, $current);
		if ($newHolders === [] || count($prospective) <= $this->license->seatLimit()) {
			return;
		}
		throw ValidationException::field('acl', 'seats_exhausted');
	}
}
