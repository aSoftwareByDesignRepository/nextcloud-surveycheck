<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/** @template-extends QBMapper<RateBucket> */
class RateBucketMapper extends QBMapper
{
	public function __construct(IDBConnection $db)
	{
		parent::__construct($db, 'svc_rate', RateBucket::class);
	}

	public function find(int $id): ?RateBucket
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	public function findByBucket(string $bucketHash, string $kind): ?RateBucket
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('bucket_hash', $qb->createNamedParameter($bucketHash)))
			->andWhere($qb->expr()->eq('kind', $qb->createNamedParameter($kind)));
		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	/**
	 * Read-modify-write increment under the caller's per-bucket lock —
	 * concurrent floods cannot overshoot the cap.
	 */
	public function hit(string $bucketHash, string $kind, \DateTimeInterface $expires): int
	{
		$row = $this->findByBucket($bucketHash, $kind);
		if ($row === null) {
			$row = new RateBucket();
			$row->setBucketHash($bucketHash);
			$row->setKind($kind);
			$row->setHits(1);
			$row->setExpiresAt($expires);
			try {
				$this->insert($row);
				return 1;
			} catch (\Throwable $e) {
				if (\OCA\SurveyCheck\Support\UniqueConflict::isUniqueConstraintViolation($e)) {
					$row = $this->findByBucket($bucketHash, $kind);
					if ($row === null) {
						throw $e;
					}
				} else {
					throw $e;
				}
			}
		}
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('hits', $qb->createFunction('hits + 1'))
			->set('expires_at', $qb->createNamedParameter($expires->format('Y-m-d H:i:s')))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($row->getId(), IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
		return (int)$row->getHits() + 1;
	}

	public function purgeExpired(\DateTimeInterface $now): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->lt('expires_at', $qb->createNamedParameter($now->format('Y-m-d H:i:s'))));
		return $qb->executeStatement();
	}

}
