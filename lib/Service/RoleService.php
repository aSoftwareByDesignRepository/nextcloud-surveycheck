<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\Service;

use OCA\SurveyCheck\Exception\ValidationException;
use OCP\IGroupManager;
use OCP\IUserManager;

/**
 * Access door + capability matrix (spec §3.2/§3.3).
 *
 * access_mode = open      → every NC user may author/answer
 * access_mode = restricted→ only access_groups ∪ access_users ∪ admins
 * App Admin group always passes regardless of mode.
 *
 * Central reader: the door must be evaluated in exactly one place (family
 * lesson — fanned-out precedence logic is how door bugs hide).
 */
class RoleService
{
	public const ADMIN_GROUP = 'surveycheck_appadmin';

	public const MODE_OPEN = 'open';
	public const MODE_RESTRICTED = 'restricted';

	// Role bits — capability matrix checks against these.
	public const ROLE_APP_ADMIN = 'app_admin';
	public const ROLE_MANAGER = 'manager';
	public const ROLE_CREATOR = 'creator';
	public const ROLE_MODERATOR = 'moderator';
	public const ROLE_ANALYST = 'analyst';
	public const ROLE_RESPONDENT = 'respondent';
	public const ROLE_APP_USER = 'app_user';

	public function __construct(
		private readonly ConfigService $config,
		private readonly IUserManager $userManager,
		private readonly IGroupManager $groupManager,
	) {
	}

	/**
	 * Access door: may this user enter the app at all?
	 */
	public function mayEnter(string $uid): bool
	{
		$user = $this->userManager->get($uid);
		if ($user === null) {
			return false;
		}
		if ($this->groupManager->isInGroup($uid, self::ADMIN_GROUP)) {
			return true;
		}
		if ($this->config->get('access_mode') !== self::MODE_RESTRICTED) {
			return true;
		}
		$users = array_filter(array_map('trim', explode(',', $this->config->get('access_users'))));
		if (in_array($uid, $users, true)) {
			return true;
		}
		foreach (array_filter(array_map('trim', explode(',', $this->config->get('access_groups')))) as $gid) {
			if ($this->groupManager->isInGroup($uid, $gid)) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @return list<string> the role bits the user carries
	 */
	public function rolesFor(string $uid): array
	{
		if (!$this->mayEnter($uid)) {
			return [];
		}
		if ($this->groupManager->isInGroup($uid, self::ADMIN_GROUP)) {
			return [self::ROLE_APP_ADMIN, self::ROLE_MANAGER, self::ROLE_CREATOR,
				self::ROLE_MODERATOR, self::ROLE_ANALYST, self::ROLE_RESPONDENT,
				self::ROLE_APP_USER];
		}
		return [self::ROLE_APP_USER];
	}

	public function isAppAdmin(string $uid): bool
	{
		return $this->groupManager->isInGroup($uid, self::ADMIN_GROUP);
	}

	/**
	 * Capability: can this user author surveys at all (any role that can
	 * create), independent of per-survey ACL.
	 */
	public function canAuthor(string $uid): bool
	{
		return $this->mayEnter($uid);
	}

	// ── access-door settings (admin API) ────────────────────────────

	/**
	 * @return array{mode:string,groups:list<string>,users:list<string>}
	 */
	public function accessSettings(): array
	{
		return [
			'mode' => $this->config->get('access_mode') === self::MODE_RESTRICTED
				? self::MODE_RESTRICTED : self::MODE_OPEN,
			'groups' => $this->csvList($this->config->get('access_groups')),
			'users' => $this->csvList($this->config->get('access_users')),
		];
	}

	/**
	 * @param array{mode:string,groups:mixed,users:mixed} $settings
	 * @throws ValidationException unknown uid/gid (api-security §2)
	 */
	public function saveAccess(array $settings, string $actorUid): void
	{
		$mode = (string)($settings['mode'] ?? '');
		if (!in_array($mode, [self::MODE_OPEN, self::MODE_RESTRICTED], true)) {
			throw ValidationException::field('mode', 'mode_invalid');
		}
		$groups = [];
		foreach ((array)($settings['groups'] ?? []) as $gid) {
			$gid = trim((string)$gid);
			if ($gid === '') {
				continue;
			}
			if (!$this->groupManager->groupExists($gid)) {
				throw ValidationException::field('groups', 'group_unknown');
			}
			$groups[$gid] = true;
		}
		$users = [];
		foreach ((array)($settings['users'] ?? []) as $uid) {
			$uid = trim((string)$uid);
			if ($uid === '') {
				continue;
			}
			if ($this->userManager->get($uid) === null) {
				throw ValidationException::field('users', 'user_unknown');
			}
			$users[$uid] = true;
		}
		$this->config->set('access_mode', $mode);
		$this->config->set('access_groups', implode(',', array_keys($groups)));
		$this->config->set('access_users', implode(',', array_keys($users)));
	}

	/**
	 * App-admin roster = members of the dedicated group.
	 *
	 * @return list<string>
	 */
	public function adminList(): array
	{
		$group = $this->groupManager->get(self::ADMIN_GROUP);
		if ($group === null) {
			return [];
		}
		$out = [];
		foreach ($group->getUsers() as $user) {
			$out[] = $user->getUID();
		}
		sort($out);
		return $out;
	}

	/**
	 * Replace the app-admin roster (dedicated group membership sync).
	 *
	 * @param list<string> $uids
	 * @throws ValidationException unknown uid; refuses to remove the
	 *         last admin (dead-man switch — an app without an admin is
	 *         a locked door, not a feature).
	 */
	public function saveAdmins(array $uids, string $actorUid): void
	{
		$target = [];
		foreach ($uids as $uid) {
			$uid = trim((string)$uid);
			if ($uid === '') {
				continue;
			}
			if ($this->userManager->get($uid) === null) {
				throw ValidationException::field('uids', 'user_unknown');
			}
			$target[$uid] = true;
		}
		if ($target === []) {
			throw ValidationException::field('uids', 'last_admin');
		}
		$group = $this->groupManager->get(self::ADMIN_GROUP);
		if ($group === null) {
			$group = $this->groupManager->createGroup(self::ADMIN_GROUP);
			if ($group === null) {
				throw new \RuntimeException('Cannot create admin group');
			}
		}
		foreach ($group->getUsers() as $user) {
			if (!isset($target[$user->getUID()])) {
				$group->removeUser($user);
			}
		}
		foreach (array_keys($target) as $uid) {
			$user = $this->userManager->get($uid);
			if ($user !== null) {
				$group->addUser($user);
			}
		}
	}

	/** @return list<string> */
	private function csvList(string $csv): array
	{
		return array_values(array_filter(array_map('trim', explode(',', $csv))));
	}
}
