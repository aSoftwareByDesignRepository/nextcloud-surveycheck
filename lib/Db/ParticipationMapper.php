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

/** @template-extends QBMapper<Participation> */
class ParticipationMapper extends QBMapper
{
	public function __construct(IDBConnection $db)
	{
		parent::__construct($db, 'svc_participation', Participation::class);
	}

	public function find(int $id): ?Participation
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

	/** Row-locking read — serializes draft saves against submit/decline. */
	public function findForUpdate(int $id): ?Participation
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

	public function findByKey(int $surveyId, string $respondentKey): ?Participation
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('survey_id', $qb->createNamedParameter($surveyId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('respondent_key', $qb->createNamedParameter($respondentKey)));
		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	/**
	 * Canonical delivery-row lookup. `ORDER BY id` + one row makes the read
	 * deterministic even when a pre-spine legacy database already carries a
	 * duplicate; callers must reuse that row instead of inserting another.
	 */
	public function findByRef(int $surveyId, string $refType, int $refId): ?Participation
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('survey_id', $qb->createNamedParameter($surveyId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('ref_type', $qb->createNamedParameter($refType)))
			->andWhere($qb->expr()->eq('ref_id', $qb->createNamedParameter($refId, IQueryBuilder::PARAM_INT)))
			->orderBy('id', 'ASC')
			->setMaxResults(1);
		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	/**
	 * Has this user an answered participation on the survey? Drives the
	 * 'participants' results-visibility leg (spec §10.4). Indexed single-row
	 * probe (svc_part_uid_idx) — never a full scan.
	 */
	public function hasAnsweredForUser(int $surveyId, string $uid): bool
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')->from($this->getTableName())
			->where($qb->expr()->eq('survey_id', $qb->createNamedParameter($surveyId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('respondent_uid', $qb->createNamedParameter($uid)))
			->andWhere($qb->expr()->eq('status', $qb->createNamedParameter('answered')))
			->setMaxResults(1);
		return $qb->executeQuery()->fetchOne() !== false;
	}

	/** @return list<Participation> */
	public function listForSurvey(int $surveyId, ?string $status = null): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('survey_id', $qb->createNamedParameter($surveyId, IQueryBuilder::PARAM_INT)))
			->orderBy('id', 'ASC');
		if ($status !== null) {
			$qb->andWhere($qb->expr()->eq('status', $qb->createNamedParameter($status)));
		}
		return $this->findEntities($qb);
	}

	/**
	 * @return list<Participation> a user's open assignments — the "my
	 * assignments" spine query (indexed svc_part_my_idx).
	 */
	public function listForRespondent(string $uid, ?string $status = 'pending'): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('respondent_uid', $qb->createNamedParameter($uid)))
			->andWhere($qb->expr()->eq('ref_type', $qb->createNamedParameter('assign')));
		if ($status !== null) {
			$qb->andWhere($qb->expr()->eq('status', $qb->createNamedParameter($status)));
		}
		$qb->orderBy('id', 'DESC');
		return $this->findEntities($qb);
	}

	/**
	 * Pending assignment participation rows of a user inside a group target —
	 * reconcile removes these when the member leaves (edge 2), answered rows
	 * survive (matrix stays honest).
	 *
	 * @param list<int> $surveyIds
	 * @return list<Participation>
	 */
	public function listPendingForUserInSurveys(string $uid, array $surveyIds): array
	{
		if ($surveyIds === []) {
			return [];
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('respondent_uid', $qb->createNamedParameter($uid)))
			->andWhere($qb->expr()->eq('status', $qb->createNamedParameter('pending')))
			->andWhere($qb->expr()->in('survey_id', $qb->createNamedParameter($surveyIds, IQueryBuilder::PARAM_INT_ARRAY)));
		return $this->findEntities($qb);
	}

	/**
	 * Atomic status transition pending|declined → answered. The WHERE-clause
	 * compare is the single-ballot guarantee: a second concurrent submit
	 * loses the CAS and sees "already answered" (§11.6, NN-03).
	 */
	public function claimAnswered(int $id, \DateTimeInterface $now): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('status', $qb->createNamedParameter('answered'))
			->set('answered_at', $qb->createNamedParameter($now->format('Y-m-d H:i:s')))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->in('status', $qb->createNamedParameter(['pending', 'declined'], IQueryBuilder::PARAM_STR_ARRAY)));
		return $qb->executeStatement();
	}

	public function markDeclined(int $id, \DateTimeInterface $now): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('status', $qb->createNamedParameter('declined'))
			->set('declined_at', $qb->createNamedParameter($now->format('Y-m-d H:i:s')))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('status', $qb->createNamedParameter('pending')));
		return $qb->executeStatement();
	}

	/**
	 * Re-open an answered participation for an amend (allow_change). CAS on
	 * 'answered' so a racing submit cannot double-open.
	 */
	public function reopenForAmend(int $id): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('status', $qb->createNamedParameter('pending'))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('status', $qb->createNamedParameter('answered')));
		return $qb->executeStatement();
	}

	public function recordReminder(int $id, \DateTimeInterface $now): void
	{
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('reminded_count', $qb->createFunction('reminded_count + 1'))
			->set('last_reminded_at', $qb->createNamedParameter($now->format('Y-m-d H:i:s')))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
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

	/**
	 * Retention scrub for an answered/declined row: keep the row and its
	 * status/timestamps for turnout math, remove every route back to a user,
	 * invitation, share link, or voting-code credential. The replacement key
	 * is unique through the row id and carries no identity.
	 */
	public function scrubIdentity(int $id): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('respondent_uid', $qb->createNamedParameter(null))
			->set('ref_id', $qb->createNamedParameter(null))
			->set('respondent_key', $qb->createNamedParameter('r:' . $id))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->in('status', $qb->createNamedParameter(['answered', 'declined'], IQueryBuilder::PARAM_STR_ARRAY)));
		return $qb->executeStatement();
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


	/**
	 * External responses (open-link + voting-code channels) submitted this UTC
	 * month — free-tier monthly cap (spec §12.4f).
	 */
	public function countExternalThisMonth(): int
	{
		$qb = $this->db->getQueryBuilder();
		$monthStart = (new \DateTime('first day of this month 00:00:00', new \DateTimeZone('UTC')));
		$qb->select($qb->func()->count('p.id'))
			->from('svc_participation', 'p')
			->innerJoin('p', 'svc_survey', 's', 's.id = p.survey_id')
			->where($qb->expr()->in('p.ref_type', $qb->createNamedParameter(['open', 'code'], \Doctrine\DBAL\Connection::PARAM_STR_ARRAY)))
			->andWhere($qb->expr()->eq('p.status', $qb->createNamedParameter('answered')))
			->andWhere($qb->expr()->gte('p.answered_at', $qb->createNamedParameter($monthStart->format('Y-m-d H:i:s'))));
		return (int)$qb->executeQuery()->fetchOne();
	}
}
