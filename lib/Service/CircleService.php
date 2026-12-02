<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\Service;

use OCP\App\IAppManager;
use OCP\IUserManager;
use OCP\Server;
use Psr\Log\LoggerInterface;

/**
 * Soft dependency adapter for Nextcloud Circles.
 *
 * Circle membership is resolved live at use time (spec §3.2d/§10.5). When
 * the Circles app is absent, disabled, or a circle cannot be resolved, circle
 * grants go inert and circle assignment expansion reports NULL instead of
 * pretending that "nobody" is the complete membership.
 */
class CircleService
{
	/** @var array<string,list<string>|null> */
	private array $memberCache = [];

	public function __construct(
		private readonly IAppManager $appManager,
		private readonly IUserManager $userManager,
		private readonly LoggerInterface $logger,
	) {
	}

	public function isAvailable(): bool
	{
		return $this->appManager->isEnabledForUser('circles')
			&& class_exists(\OCA\Circles\CirclesManager::class)
			&& class_exists(\OCA\Circles\Model\Member::class);
	}

	public function circleExists(string $circleId): bool
	{
		return $this->withSystemSession(static function ($manager) use ($circleId): bool {
			$manager->getCircle($circleId);
			return true;
		}, false);
	}

	/**
	 * Local Nextcloud user members of a circle, including inherited members.
	 * NULL means the membership cannot be resolved completely (missing app,
	 * dissolved circle, upstream failure) and must fail closed.
	 *
	 * @return list<string>|null
	 */
	public function localUserIdsInCircle(string $circleId): ?array
	{
		$circleId = trim($circleId);
		if ($circleId === '' || !$this->isAvailable()) {
			return null;
		}
		if (array_key_exists($circleId, $this->memberCache)) {
			return $this->memberCache[$circleId];
		}

		$members = $this->withSystemSession(function ($manager) use ($circleId): ?array {
			$circle = $manager->getCircle($circleId);
			$typeUser = \OCA\Circles\Model\Member::TYPE_USER;
			$levelMember = \OCA\Circles\Model\Member::LEVEL_MEMBER;
			$uids = [];
			foreach ($circle->getInheritedMembers(false, false) as $member) {
				if ((int)$member->getUserType() !== $typeUser
					|| !$member->isLocal()
					|| (int)$member->getLevel() < $levelMember) {
					continue;
				}
				$uid = trim((string)$member->getUserId());
				if ($uid !== '' && $this->userManager->userExists($uid)) {
					$uids[$uid] = true;
				}
			}
			$out = array_keys($uids);
			sort($out);
			return $out;
		}, null);

		$this->memberCache[$circleId] = $members;
		return $members;
	}

	public function isUserInCircle(string $uid, string $circleId): bool
	{
		$members = $this->localUserIdsInCircle($circleId);
		return $members !== null && in_array($uid, $members, true);
	}

	/**
	 * Spec §3.2e: authors may target only circles they belong to; manager+
	 * may target any existing circle.
	 */
	public function mayTargetCircle(string $circleId, string $actorUid, bool $actorIsManager): bool
	{
		if ($actorIsManager) {
			return $this->circleExists($circleId);
		}
		return $this->isUserInCircle($actorUid, $circleId);
	}

	/**
	 * @template T
	 * @param callable(\OCA\Circles\CirclesManager):T $callback
	 * @param T $failure
	 * @return T
	 */
	private function withSystemSession(callable $callback, mixed $failure): mixed
	{
		if (!$this->isAvailable()) {
			return $failure;
		}
		try {
			/** @var \OCA\Circles\CirclesManager $manager */
			$manager = Server::get(\OCA\Circles\CirclesManager::class);
			$manager->startSuperSession();
			try {
				return $callback($manager);
			} finally {
				$manager->stopSession();
			}
		} catch (\Throwable $e) {
			$this->logger->info('SurveyCheck Circles resolution failed: {message}', [
				'message' => $e->getMessage(),
				'exception' => $e,
			]);
			return $failure;
		}
	}
}
