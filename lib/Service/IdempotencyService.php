<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\Service;

use OCA\SurveyCheck\Db\IdemKey;
use OCA\SurveyCheck\Db\IdemKeyMapper;
use OCA\SurveyCheck\Support\UniqueConflict;

/**
 * Submit/mail idempotency (§11.6): a client-generated `idem_key` dedupes
 * double-tap/retry — a retried POST returns the original receipt, not a
 * duplicate response (US-034, edge 67).
 */
class IdempotencyService
{
	public function __construct(
		private readonly IdemKeyMapper $mapper,
	) {
	}

	/**
	 * Find the stored result ref for a key, or null on first sight.
	 */
	public function lookup(string $key): ?int
	{
		$row = $this->mapper->findByKey($key);
		return $row?->getRefId() === null ? null : (int)$row->getRefId();
	}

	/**
	 * Claim a key → ref. Returns the stored ref when the key was already
	 * claimed (the original submission wins the race).
	 */
	public function claim(string $key, string $scope, ?int $refId): ?int
	{
		try {
			$this->store($key, $scope, $refId);
			return null;
		} catch (\Throwable $e) {
			if (UniqueConflict::isUniqueConstraintViolation($e)) {
				$existing = $this->mapper->findByKey($key);
				return $existing?->getRefId() === null ? -1 : (int)$existing->getRefId();
			}
			throw $e;
		}
	}

	public function store(string $key, string $scope, ?int $refId): void
	{
		$row = new IdemKey();
		$row->setIkey($key);
		$row->setScope($scope);
		$row->setRefId($refId);
		$row->setCreatedAt(new \DateTime('today', new \DateTimeZone('UTC')));
		$this->mapper->insert($row);
	}
}
