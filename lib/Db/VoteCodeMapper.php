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

/** @template-extends QBMapper<VoteCode> */
class VoteCodeMapper extends QBMapper
{
	public function __construct(IDBConnection $db)
	{
		parent::__construct($db, 'svc_votecode', VoteCode::class);
	}

	public function find(int $id): ?VoteCode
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

	public function findByCodeHash(string $hash): ?VoteCode
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('code_hash', $qb->createNamedParameter($hash)));
		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	/**
	 * Atomic redemption (§11.6 edge 60): unused→used in one conditional
	 * UPDATE inside the submit TX — two simultaneous redemptions can never
	 * both succeed. Returns 0 when the code was not claimable.
	 */
	public function claimUsed(int $id, \DateTimeInterface $now): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('status', $qb->createNamedParameter('used'))
			->set('used_at', $qb->createNamedParameter($now->format('Y-m-d H:i:s')))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('status', $qb->createNamedParameter('unused')));
		return $qb->executeStatement();
	}

	/**
	 * Re-open a used code for amend (allow_change + code IS the handle).
	 * CAS on 'used' — concurrent re-entries cannot both succeed.
	 */
	public function reopenUsed(int $id): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('status', $qb->createNamedParameter('unused'))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('status', $qb->createNamedParameter('used')));
		return $qb->executeStatement();
	}

	/** @return array<string,int> status → count */
	public function statusCounts(int $surveyId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('status')
			->selectAlias($qb->func()->count('*'), 'cnt')
			->from($this->getTableName())
			->where($qb->expr()->eq('survey_id', $qb->createNamedParameter($surveyId, IQueryBuilder::PARAM_INT)))
			->groupBy('status');
		$out = [];
		foreach ($qb->executeQuery()->fetchAll() as $row) {
			$out[(string)$row['status']] = (int)$row['cnt'];
		}
		return $out;
	}

	/** @return list<array{batch:string,total:int,used:int}> batch inventory. */
	public function listBatches(int $surveyId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('batch_id')
			->selectAlias($qb->func()->count('*'), 'total')
			->selectAlias($qb->func()->count('used_at'), 'used')
			->from($this->getTableName())
			->where($qb->expr()->eq('survey_id', $qb->createNamedParameter($surveyId, IQueryBuilder::PARAM_INT)))
			->groupBy('batch_id')
			->orderBy('batch_id', 'DESC');
		$out = [];
		foreach ($qb->executeQuery()->fetchAll() as $row) {
			$out[] = ['batch' => (string)$row['batch_id'], 'total' => (int)$row['total'], 'used' => (int)$row['used']];
		}
		return $out;
	}

	/** Admin sees counts only — codes are hash-stored, unrecoverable (NN-16). */
	public function revokeBatch(int $surveyId, string $batchId): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('status', $qb->createNamedParameter('revoked'))
			->where($qb->expr()->eq('survey_id', $qb->createNamedParameter($surveyId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('batch_id', $qb->createNamedParameter($batchId)))
			->andWhere($qb->expr()->in('status', $qb->createNamedParameter(['unused', 'used'], IQueryBuilder::PARAM_STR_ARRAY)));
		return $qb->executeStatement();
	}


	/** Revoke every unused code for a survey (mass kill-switch). */
	public function revokeUnused(int $surveyId, \DateTimeInterface $now): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('status', $qb->createNamedParameter('revoked'))
			->where($qb->expr()->eq('survey_id', $qb->createNamedParameter($surveyId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('status', $qb->createNamedParameter('unused')));
		return $qb->executeStatement();
	}

	/** Cascade for survey deletion. */
	public function deleteForSurvey(int $surveyId): void
	{
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('survey_id', $qb->createNamedParameter($surveyId)));
		$qb->executeStatement();
	}
}