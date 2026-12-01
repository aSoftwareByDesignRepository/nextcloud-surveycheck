<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\Listener;

use OCA\SurveyCheck\Service\ConfigService;
use OCA\SurveyCheck\Service\ErasureService;
use OCA\SurveyCheck\Service\RoleService;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\User\Events\UserDeletedEvent;
use Psr\Log\LoggerInterface;

/**
 * GDPR / user-delete (spec MH-11, US-052/053): scrub the deleted user's
 * respondent identity, live authorization, and operational provenance;
 * transfer ownerless surveys/panels to the admin pool.
 *
 * This listener fires on EVERY user deletion system-wide. Two hard rules
 * (family pattern — inventorycheck/customercheck):
 *   1. NEVER block or fail the user deletion — every step is isolated and
 *      exceptions are logged, never rethrown. A missing table (disabled app,
 *      mid-upgrade, partial uninstall) must not 500 an unrelated deletion.
 *   2. Steps are idempotent so a failed scrub can be re-driven through the
 *      admin erasure API and converges.
 *
 * svc_audit rows are deliberately retained: the hash-chained append-only
 * trail is the compliance record of the erasure itself and rewriting
 * actor_uid would corrupt chain verification (see ErasureService).
 *
 * @template-implements IEventListener<UserDeletedEvent>
 */
class UserDeletedListener implements IEventListener
{
	public function __construct(
		private readonly ErasureService $erasure,
		private readonly RoleService $roles,
		private readonly ConfigService $config,
		private readonly LoggerInterface $logger,
	) {
	}

	public function handle(Event $event): void
	{
		if (!$event instanceof UserDeletedEvent) {
			return;
		}
		$user = $event->getUser();
		$uid = $user->getUID();
		$email = $user->getEMailAddress();

		try {
			$report = $this->erasure->eraseUser(
				$uid,
				$this->roles->adminList(),
				'system',
				(is_string($email) && trim($email) !== '') ? $email : null,
			);
			foreach ((array)($report['errors'] ?? []) as $error) {
				$this->logger->warning('surveycheck user erasure step failed', [
					'app' => 'surveycheck',
					'error' => $error,
				]);
			}
		} catch (\Throwable $e) {
			// eraseUser isolates its own steps; this catch is the last line of
			// defense — user deletion must never be blocked by surveycheck.
			$this->logger->warning('surveycheck user erasure failed', [
				'app' => 'surveycheck',
				'exception' => $e,
			]);
		}

		try {
			$this->scrubAccessUserList($uid);
		} catch (\Throwable $e) {
			$this->logger->warning('surveycheck access-list scrub failed', [
				'app' => 'surveycheck',
				'exception' => $e,
			]);
		}
	}

	/**
	 * Live authorization hygiene: a stale uid in access_users would satisfy
	 * door checks for a ghost identity and orphan the allow list.
	 */
	private function scrubAccessUserList(string $uid): void
	{
		$users = array_values(array_filter(array_map(
			static fn (string $v): string => trim($v),
			explode(',', $this->config->get('access_users'))
		), static fn (string $v): bool => $v !== ''));
		if (!in_array($uid, $users, true)) {
			return;
		}
		$this->config->set('access_users', implode(',', array_values(
			array_filter($users, static fn (string $v): bool => $v !== $uid)
		)));
	}
}
