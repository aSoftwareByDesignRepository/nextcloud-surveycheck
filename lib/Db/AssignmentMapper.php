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

/** @template-extends QBMapper<Assignment> */
class AssignmentMapper extends QBMapper
{
	public function __construct(IDBConnection $db)
	{
		parent::__construct($db, 'svc_assignment', Assignment::class);
	}

	public function find(int $id): ?Assignment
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

	/**
	 * Per-target dedupe lookup — matches the svc_assign_tgt_uq slot
	 * (survey_id, target_type, target_id). One row per real user/group
	 * target, so re-assigning the same target reuses the row.
	 */
	public function findTarget(int $surveyId, string $targetType, string $targetId): ?Assignment
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('survey_id', $qb->createNamedParameter($surveyId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('target_type', $qb->createNamedParameter($targetType)))
			->andWhere($qb->expr()->eq('target_id', $qb->createNamedParameter($targetId)));
		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	/** @return list<Assignment> */
	public function listForSurvey(int $surveyId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('survey_id', $qb->createNamedParameter($surveyId, IQueryBuilder::PARAM_INT)))
			->orderBy('id', 'ASC');
		return $this->findEntities($qb);
	}

	/** @return list<Assignment> every assignment whose target covers a scope id. */
	public function listForTarget(string $type, string $targetId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('target_type', $qb->createNamedParameter($type)))
			->andWhere($qb->expr()->eq('target_id', $qb->createNamedParameter($targetId)));
		return $this->findEntities($qb);
	}

	public function deleteForSurvey(int $surveyId): void
	{
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('survey_id', $qb->createNamedParameter($surveyId, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}

}
