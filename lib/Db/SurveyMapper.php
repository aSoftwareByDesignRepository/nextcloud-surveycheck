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

/** @template-extends QBMapper<Survey> */
class SurveyMapper extends QBMapper
{
	public function __construct(IDBConnection $db)
	{
		parent::__construct($db, 'svc_survey', Survey::class);
	}

	public function find(int $id): ?Survey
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
	 * Row-locking read — serializes publish/first-response/close transitions
	 * inside the caller's transaction (spec §11.6 CAS edges 15/42).
	 */
	public function findForUpdate(int $id): ?Survey
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->forUpdate();
		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	/** @return list<Survey> */
	public function listForOwner(string $uid, ?string $status = null): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('owner_uid', $qb->createNamedParameter($uid)))
			->orderBy('updated_at', 'DESC');
		if ($status !== null) {
			$qb->andWhere($qb->expr()->eq('status', $qb->createNamedParameter($status)));
		}
		return $this->findEntities($qb);
	}

	/**
	 * CAS status transition — fails (returns 0) unless the stored status is in
	 * $from. One ballot of races (publish/first-response, close/quorum) can
	 * ever win (spec §11.6).
	 *
	 * @param list<string> $from
	 */
	public function transitionStatus(int $id, array $from, string $to): int
	{
		$now = (new \DateTime('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s');
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('status', $qb->createNamedParameter($to))
			->set('updated_at', $qb->createNamedParameter($now))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->in('status', $qb->createNamedParameter($from, IQueryBuilder::PARAM_STR_ARRAY)));
		if ($to === 'closed') {
			$qb->set('closed_at', $qb->createNamedParameter($now));
		} elseif ($to === 'open') {
			// A reopened survey must not keep the prior close instant: retention
			// would otherwise start while replacement ballots are still accepted.
			$qb->set('closed_at', $qb->createNamedParameter(null));
		}
		return $qb->executeStatement();
	}

	/**
	 * Record the first response + bump the counted tally inside one statement.
	 * `first_response_at` marks immutability (NN-04) — set once, never reset.
	 */
	public function recordResponse(int $id): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('response_count', $qb->createFunction('response_count + 1'))
			->set('first_response_at', $qb->func()->coalesce(
				$qb->createFunction('first_response_at'),
				$qb->createNamedParameter((new \DateTime('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s'))
			))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		return $qb->executeStatement();
	}

	/** Decrement the live response tally (amend supersede never decrements). */
	public function recountResponses(int $id, int $count): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('response_count', $qb->createNamedParameter($count, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		return $qb->executeStatement();
	}

	/** @return list<Survey> prior/later runs of the same instrument (trend). */
	public function listRuns(int $parentId, int $selfId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->orX(
				$qb->expr()->eq('parent_survey_id', $qb->createNamedParameter($parentId, IQueryBuilder::PARAM_INT)),
				$qb->expr()->eq('id', $qb->createNamedParameter($parentId, IQueryBuilder::PARAM_INT))
			))
			->andWhere($qb->expr()->neq('id', $qb->createNamedParameter($selfId, IQueryBuilder::PARAM_INT)))
			->orderBy('created_at', 'ASC');
		return $this->findEntities($qb);
	}

	/**
	 * Complete survey enumeration for rare administrative sweeps (GDPR
	 * identity erasure). Never use this in request hot paths.
	 *
	 * @return list<Survey>
	 */
	public function listAll(): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName());
		return $this->findEntities($qb);
	}

	/**
	 * Surveys whose advertised deadline or recorded lifecycle close is older
	 * than the cutoff. Service code computes the exact effective close instant;
	 * this query is deliberately only the indexed candidate set.
	 *
	 * @return list<Survey>
	 */
	public function listRetentionCandidates(\DateTimeInterface $cutoff): array
	{
		$qb = $this->db->getQueryBuilder();
		$when = $qb->createNamedParameter($cutoff->format('Y-m-d H:i:s'));
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->in('status', $qb->createNamedParameter(['open', 'closed', 'archived'], IQueryBuilder::PARAM_STR_ARRAY)))
			->andWhere($qb->expr()->orX(
				$qb->expr()->andX(
					$qb->expr()->isNotNull('closed_at'),
					$qb->expr()->lte('closed_at', $when)
				),
				$qb->expr()->andX(
					$qb->expr()->isNotNull('closes_at'),
					$qb->expr()->lte('closes_at', $when)
				)
			));
		return $this->findEntities($qb);
	}

	/** @return list<Survey> open surveys whose close window has passed. */
	public function listExpiredOpen(\DateTimeInterface $now): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('status', $qb->createNamedParameter('open')))
			->andWhere($qb->expr()->isNotNull('closes_at'))
			->andWhere($qb->expr()->lte('closes_at', $qb->createNamedParameter($now->format('Y-m-d H:i:s'))));
		return $this->findEntities($qb);
	}


	/**
	 * Distinct owner uids across all surveys — seat accounting only
	 * (spec §13.2). Never use for authorization decisions.
	 *
	 * @return list<string>
	 */
	public function listOwnerUids(): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->selectDistinct('owner_uid')->from($this->getTableName());
		$result = $qb->executeQuery();
		$out = [];
		while ($row = $result->fetch()) {
			$uid = (string)($row['owner_uid'] ?? '');
			if ($uid !== '') {
				$out[] = $uid;
			}
		}
		$result->closeCursor();
		return $out;
	}

	/** @return list<Survey> */
	public function listByStatus(string $status): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('status', $qb->createNamedParameter($status)));
		return $this->findEntities($qb);
	}
}
