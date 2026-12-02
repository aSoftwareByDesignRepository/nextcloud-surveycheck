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

/** @template-extends QBMapper<SurveyAcl> */
class SurveyAclMapper extends QBMapper
{
	public function __construct(IDBConnection $db)
	{
		parent::__construct($db, 'svc_survey_acl', SurveyAcl::class);
	}

	public function find(int $id): ?SurveyAcl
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

	/** @return list<SurveyAcl> */
	public function listForSurvey(int $surveyId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('survey_id', $qb->createNamedParameter($surveyId, IQueryBuilder::PARAM_INT)))
			->orderBy('id', 'ASC');
		return $this->findEntities($qb);
	}

	public function findGrant(int $surveyId, string $type, string $granteeId): ?SurveyAcl
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('survey_id', $qb->createNamedParameter($surveyId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('grantee_type', $qb->createNamedParameter($type)))
			->andWhere($qb->expr()->eq('grantee_id', $qb->createNamedParameter($granteeId)));
		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	/** @return list<SurveyAcl> grants for a user (direct) — circles resolved live by caller. */
	public function listForUser(string $uid): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('grantee_type', $qb->createNamedParameter('user')))
			->andWhere($qb->expr()->eq('grantee_id', $qb->createNamedParameter($uid)));
		return $this->findEntities($qb);
	}

	/**
	 * @param list<string> $groupIds
	 * @return list<SurveyAcl>
	 */
	public function listForGroups(array $groupIds): array
	{
		if ($groupIds === []) {
			return [];
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('grantee_type', $qb->createNamedParameter('group')))
			->andWhere($qb->expr()->in('grantee_id', $qb->createNamedParameter($groupIds, IQueryBuilder::PARAM_STR_ARRAY)));
		return $this->findEntities($qb);
	}

	/**
	 * Grants of one grantee type across surveys. Circle rows are discovery
	 * candidates only; callers re-check live membership before use.
	 *
	 * @return list<SurveyAcl>
	 */
	public function listForType(string $granteeType): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('grantee_type', $qb->createNamedParameter($granteeType)));
		return $this->findEntities($qb);
	}

	/**
	 * Every manager-level grant across all surveys — instance-wide seat
	 * accounting (spec §13.2). Rare administrative/license paths only,
	 * never request hot paths.
	 *
	 * @return list<SurveyAcl>
	 */
	public function listManagerGrants(): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('level', $qb->createNamedParameter('manager')));
		return $this->findEntities($qb);
	}

	public function deleteById(int $id): void
	{
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}

	public function deleteForSurvey(int $surveyId): void
	{
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('survey_id', $qb->createNamedParameter($surveyId, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}

}
