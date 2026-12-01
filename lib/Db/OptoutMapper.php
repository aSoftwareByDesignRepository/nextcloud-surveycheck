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

/** @template-extends QBMapper<Optout> */
class OptoutMapper extends QBMapper
{
	public function __construct(IDBConnection $db)
	{
		parent::__construct($db, 'svc_optout', Optout::class);
	}

	public function find(int $id): ?Optout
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

	public function findByHash(string $emailHash, string $scope, ?int $surveyId): ?Optout
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('email_hash', $qb->createNamedParameter($emailHash)))
			->andWhere($qb->expr()->eq('scope', $qb->createNamedParameter($scope)));
		if ($surveyId === null) {
			$qb->andWhere($qb->expr()->isNull('survey_id'));
		} else {
			$qb->andWhere($qb->expr()->eq('survey_id', $qb->createNamedParameter($surveyId, IQueryBuilder::PARAM_INT)));
		}
		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	/**
	 * Send-time suppression check (NN-19): instance-wide opt-out OR a
	 * survey-scoped one for this survey suppresses the send.
	 */
	public function isSuppressed(string $emailHash, int $surveyId): bool
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('*'))->from($this->getTableName())
			->where($qb->expr()->eq('email_hash', $qb->createNamedParameter($emailHash)))
			->andWhere($qb->expr()->orX(
				$qb->expr()->eq('scope', $qb->createNamedParameter('instance')),
				$qb->expr()->andX(
					$qb->expr()->eq('scope', $qb->createNamedParameter('survey')),
					$qb->expr()->eq('survey_id', $qb->createNamedParameter($surveyId, IQueryBuilder::PARAM_INT))
				)
			));
		return (int)$qb->executeQuery()->fetchOne() > 0;
	}

	/** @return list<string> email hashes on the instance-wide list (import flags). */
	public function listInstanceHashes(): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('email_hash')->from($this->getTableName())
			->where($qb->expr()->eq('scope', $qb->createNamedParameter('instance')));
		$out = [];
		foreach ($qb->executeQuery()->fetchAll() as $row) {
			$out[] = (string)$row['email_hash'];
		}
		return $out;
	}

	/**
	 * Admin listing — hashes only, ordered newest first.
	 *
	 * @return list<array{id:int,scope:string,survey_id:?int,created_at:string}>
	 */
	public function listAllRows(): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('id', 'scope', 'survey_id', 'created_at')
			->from($this->getTableName())
			->orderBy('id', 'DESC');
		$out = [];
		foreach ($qb->executeQuery()->fetchAll() as $row) {
			$out[] = [
				'id' => (int)$row['id'],
				'scope' => (string)$row['scope'],
				'survey_id' => $row['survey_id'] !== null ? (int)$row['survey_id'] : null,
				'created_at' => (string)$row['created_at'],
			];
		}
		return $out;
	}

	/**
	 * Release an opt-out row by id (admin action — the only path that can
	 * un-suppress; user self-service can only ADD suppression).
	 */
	public function deleteById(int $id): void
	{
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id)));
		$qb->executeStatement();
	}
}
