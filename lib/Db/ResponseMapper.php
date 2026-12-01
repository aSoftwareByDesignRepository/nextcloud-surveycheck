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

/** @template-extends QBMapper<Response> */
class ResponseMapper extends QBMapper
{
	public function __construct(IDBConnection $db)
	{
		parent::__construct($db, 'svc_response', Response::class);
	}

	public function find(int $id): ?Response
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
	 * Current (non-superseded) responses — the only rows tallies may read.
	 *
	 * @return list<Response>
	 */
	public function listCurrentForSurvey(int $surveyId, int $limit = 0, int $offset = 0): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('survey_id', $qb->createNamedParameter($surveyId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->isNull('superseded_at'))
			->orderBy('id', 'ASC');
		if ($limit > 0) {
			$qb->setMaxResults($limit)->setFirstResult($offset);
		}
		return $this->findEntities($qb);
	}

	public function countCurrentForSurvey(int $surveyId): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('*'))->from($this->getTableName())
			->where($qb->expr()->eq('survey_id', $qb->createNamedParameter($surveyId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->isNull('superseded_at'));
		return (int)$qb->executeQuery()->fetchOne();
	}

	/**
	 * The respondent's own live ballot — found via the pseudonymous amend
	 * handle (anonymous) or identity_key (identified/confidential), never a
	 * uid. Used by allow_change amend to supersede (NN-18).
	 */
	public function findLiveByHandle(int $surveyId, string $amendHmac): ?Response
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('survey_id', $qb->createNamedParameter($surveyId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('amend_hmac', $qb->createNamedParameter($amendHmac)))
			->andWhere($qb->expr()->isNull('superseded_at'))
			->orderBy('id', 'DESC')
			->setMaxResults(1);
		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	public function findLiveByIdentity(int $surveyId, string $identityKey): ?Response
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('survey_id', $qb->createNamedParameter($surveyId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('identity_key', $qb->createNamedParameter($identityKey)))
			->andWhere($qb->expr()->isNull('superseded_at'))
			->orderBy('id', 'DESC')
			->setMaxResults(1);
		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	/** CAS supersede — only the first concurrent amend wins (edge 61). */
	public function markSuperseded(int $id, int $newId, \DateTimeInterface $now): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('superseded_by', $qb->createNamedParameter($newId, IQueryBuilder::PARAM_INT))
			->set('superseded_at', $qb->createNamedParameter($now->format('Y-m-d H:i:s')))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->isNull('superseded_at'));
		return $qb->executeStatement();
	}

	public function deleteForSurvey(int $surveyId): void
	{
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('survey_id', $qb->createNamedParameter($surveyId, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}


	/**
	 * Retention scrub: response rows and answers are the aggregate record and
	 * must survive; the join/pseudonym handles must not. This is idempotent
	 * and applies to every tier (anonymous rows are normally already NULL).
	 */
	public function scrubIdentityForSurvey(int $surveyId): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('identity_key', $qb->createNamedParameter(null))
			->set('amend_hmac', $qb->createNamedParameter(null))
			->set('submitted_at', $qb->createNamedParameter(null))
			->where($qb->expr()->eq('survey_id', $qb->createNamedParameter($surveyId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->orX(
				$qb->expr()->isNotNull('identity_key'),
				$qb->expr()->isNotNull('amend_hmac'),
				$qb->expr()->isNotNull('submitted_at')
			));
		return $qb->executeStatement();
	}

	/** @return list<Response> responses still carrying a given identity key. */
	public function listForIdentityKey(string $identityKey): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('identity_key', $qb->createNamedParameter($identityKey)));
		return $this->findEntities($qb);
	}
}
