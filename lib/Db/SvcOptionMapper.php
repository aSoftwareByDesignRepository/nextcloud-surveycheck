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

/** @template-extends QBMapper<SvcOption> */
class SvcOptionMapper extends QBMapper
{
	public function __construct(IDBConnection $db)
	{
		parent::__construct($db, 'svc_option', SvcOption::class);
	}

	public function find(int $id): ?SvcOption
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

	/** @return list<SvcOption> every state (audit-visible incl. removed/merged). */
	public function listForQuestion(int $questionId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('question_id', $qb->createNamedParameter($questionId, IQueryBuilder::PARAM_INT)))
			->orderBy('ord', 'ASC')
			->addOrderBy('id', 'ASC');
		return $this->findEntities($qb);
	}

	/**
	 * All approved options across a survey's questions — moderation
	 * merge-target picker + ballot rendering for suggest types.
	 *
	 * @return list<SvcOption>
	 */
	public function listApprovedForSurvey(int $surveyId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('o.*')->from($this->getTableName(), 'o')
			->innerJoin('o', 'svc_question', 'q',
				$qb->expr()->eq('o.question_id', 'q.id'))
			->where($qb->expr()->eq('q.survey_id', $qb->createNamedParameter($surveyId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('o.status', $qb->createNamedParameter('approved')));
		return $this->findEntities($qb);
	}

	/** @return list<SvcOption> votable pool. */
	public function listApproved(int $questionId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('question_id', $qb->createNamedParameter($questionId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('status', $qb->createNamedParameter('approved')))
			->orderBy('ord', 'ASC')
			->addOrderBy('id', 'ASC');
		return $this->findEntities($qb);
	}

	/** @return list<SvcOption> moderation queue for a survey (via questions). */
	public function listPendingForSurvey(int $surveyId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('o.*')
			->from('svc_option', 'o')
			->innerJoin('o', 'svc_question', 'q', $qb->expr()->eq('o.question_id', 'q.id'))
			->where($qb->expr()->eq('q.survey_id', $qb->createNamedParameter($surveyId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('o.status', $qb->createNamedParameter('pending')))
			->orderBy('o.created_at', 'ASC');
		return $this->findEntities($qb);
	}

	public function countByProposer(int $questionId, int $participationId): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('*'))->from($this->getTableName())
			->where($qb->expr()->eq('question_id', $qb->createNamedParameter($questionId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('proposed_by_part', $qb->createNamedParameter($participationId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->in('status', $qb->createNamedParameter(['pending', 'approved'], IQueryBuilder::PARAM_STR_ARRAY)));
		return (int)$qb->executeQuery()->fetchOne();
	}

	/**
	 * CAS-guarded text update for owner edits (US-027): the text changes
	 * only while the row is still in the expected state, so a racing
	 * moderation act or withdraw cannot be silently overwritten.
	 */
	public function updateTextCas(int $id, string $fromStatus, string $text, ?\DateTime $dateValue = null): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('text', $qb->createNamedParameter($text))
			->set('date_value', $qb->createNamedParameter($dateValue?->format('Y-m-d H:i:s')))
			->set('updated_at', $qb->createNamedParameter((new \DateTime('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s')))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('status', $qb->createNamedParameter($fromStatus)));
		return $qb->executeStatement();
	}

	/** CAS transition to merged, persisting the surviving canonical target. */
	public function transitionMerged(int $id, string $from, int $targetId): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('status', $qb->createNamedParameter('merged'))
			->set('merged_into_option_id', $qb->createNamedParameter($targetId, IQueryBuilder::PARAM_INT))
			->set('updated_at', $qb->createNamedParameter((new \DateTime('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s')))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('status', $qb->createNamedParameter($from)));
		return $qb->executeStatement();
	}

	/** CAS state transition — a racing moderator sees the outcome honestly. */
	public function transitionStatus(int $id, string $from, string $to): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('status', $qb->createNamedParameter($to))
			->set('updated_at', $qb->createNamedParameter((new \DateTime('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s')))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('status', $qb->createNamedParameter($from)));
		return $qb->executeStatement();
	}

	/** Cascade for question deletion. */
	public function deleteForQuestion(int $questionId): void
	{
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('question_id', $qb->createNamedParameter($questionId)));
		$qb->executeStatement();
	}
}