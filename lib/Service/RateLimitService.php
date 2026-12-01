<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\Service;

use OCA\SurveyCheck\Db\RateBucketMapper;
use OCA\SurveyCheck\Exception\DomainException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IConfig;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;

/**
 * Privacy-preserving rate control (spec §11.2/§11.5): bucket = HMAC
 * (ip‖kind‖window, daily rotating salt). No stored row identifies an
 * address; buckets unlink across days (NN-06 — counters unlinked, no IP).
 */
class RateLimitService
{
	public const KIND_SUBMIT = 'submit';
	public const KIND_PROBE = 'probe';
	public const KIND_CODE = 'code';
	public const KIND_SUGGEST = 'suggest';
	public const KIND_TOKEN = 'formtoken';
	public const KIND_RESULTS = 'results';

	private const LIMITS = [
		self::KIND_SUBMIT => ['limit' => 30, 'window' => 3600],
		self::KIND_PROBE => ['limit' => 60, 'window' => 600],
		self::KIND_CODE => ['limit' => 10, 'window' => 600],
		self::KIND_SUGGEST => ['limit' => 30, 'window' => 3600],
		self::KIND_TOKEN => ['limit' => 30, 'window' => 600],
		self::KIND_RESULTS => ['limit' => 60, 'window' => 600],
	];

	public function __construct(
		private readonly RateBucketMapper $mapper,
		private readonly ILockingProvider $lockProvider,
		private readonly IConfig $config,
		private readonly ITimeFactory $timeFactory,
	) {
	}

	/**
	 * The current bucket identity for a client — raw IP never leaves this call.
	 */
	public function bucketFor(string $ip, string $kind): string
	{
		$spec = self::LIMITS[$kind] ?? ['limit' => 60, 'window' => 60];
		$slot = intdiv($this->timeFactory->getTime(), (int)$spec['window']);
		return hash_hmac(
			'sha256',
			'svc-rate-v1|' . $kind . '|' . $slot,
			$this->dailySalt() . '|' . $ip
		);
	}

	/**
	 * Register a hit; throw 429 + Retry-After past the cap.
	 *
	 * @throws DomainException
	 */
	public function check(string $ip, string $kind): void
	{
		$spec = self::LIMITS[$kind] ?? null;
		if ($spec === null) {
			return;
		}
		$bucket = $this->bucketFor($ip, $kind);
		$lock = 'svc.rate.' . substr($bucket, 0, 16);
		try {
			$this->lockProvider->acquireLock($lock, ILockingProvider::LOCK_EXCLUSIVE, 'rate bucket');
		} catch (LockedException) {
			// Fail open on lock contention — a wedged bucket must not block a
			// ballot; the next request self-heals (family lesson: never a
			// dead guest page from infra noise).
			return;
		}
		try {
			$expires = (new \DateTime('@' . ($this->timeFactory->getTime() + (int)$spec['window'])))
				->setTimezone(new \DateTimeZone('UTC'));
			$hits = $this->mapper->hit($bucket, $kind, $expires);
			if ($hits > (int)$spec['limit']) {
				$retry = (int)$spec['window'] - ($this->timeFactory->getTime() % (int)$spec['window']);
				throw new DomainException('rate_limited', 'Too many requests — please try again later.', 429, $retry);
			}
		} finally {
			$this->lockProvider->releaseLock($lock, ILockingProvider::LOCK_EXCLUSIVE);
		}
	}

	private function dailySalt(): string
	{
		$day = (new \DateTime('now', new \DateTimeZone('UTC')))->format('Y-m-d');
		$secret = $this->config->getSystemValueString('secret', '');
		if ($secret === '') {
			throw new \RuntimeException('Nextcloud instance secret is not configured');
		}
		return hash_hmac('sha256', 'svc-rate-salt|' . $day, $secret);
	}
}
