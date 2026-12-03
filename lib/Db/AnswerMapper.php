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

/** @template-extends QBMapper<Answer> */
class AnswerMapper extends QBMapper
{
	public function __construct(IDBConnection $db)
	{
		parent::__construct($db, 'svc_answer', Answer::class);
	}

	public function find(int $id): ?Answer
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

	/** @return list<Answer> */
	public function listForResponse(int $responseId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('response_id', $qb->createNamedParameter($responseId, IQueryBuilder::PARAM_INT)));
		return $this->findEntities($qb);
	}

	/**
	 * @param list<int> $responseIds
	 * @return list<Answer>
	 */
	public function listForResponses(array $responseIds): array
	{
		if ($responseIds === []) {
			return [];
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->in('response_id', $qb->createNamedParameter($responseIds, IQueryBuilder::PARAM_INT_ARRAY)));
		return $this->findEntities($qb);
	}

	/**
	 * Verbatim answers to one question (paginated — never a 10k-row render).
	 *
	 * @param list<int> $responseIds current (non-superseded) response ids
	 * @return list<Answer>
	 */
	public function listForQuestion(int $questionId, array $responseIds, int $limit = 200, int $offset = 0): array
	{
		if ($responseIds === []) {
			return [];
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('question_id', $qb->createNamedParameter($questionId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->in('response_id', $qb->createNamedParameter($responseIds, IQueryBuilder::PARAM_INT_ARRAY)))
			->orderBy('id', 'ASC')
			->setMaxResults($limit)
			->setFirstResult($offset);
		return $this->findEntities($qb);
	}

	public function updateValue(int $id, string $valueJson): void
	{
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('value_json', $qb->createNamedParameter($valueJson))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}

	/**
	 * Answer entities for one question across ALL responses, including
	 * superseded history. Suggestion merges intentionally re-key historical
	 * ballots inside the survey write lock so aggregation and audit views never
	 * strand votes on a merged duplicate.
	 *
	 * @return list<Answer>
	 */
	public function listAllForQuestion(int $questionId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('question_id', $qb->createNamedParameter($questionId, IQueryBuilder::PARAM_INT)))
			->orderBy('id', 'ASC');
		return $this->findEntities($qb);
	}

	/**
	 * Raw stored answer values for one question across ALL responses
	 * (including superseded ones). Used by the suggestion edit/withdraw
	 * gate: a vote cast even once — even on a since-amended response —
	 * locks the option text, so the count must be conservative.
	 * Values are decoded by the caller; no SQL-side JSON guessing.
	 *
	 * @return list<string> value_json rows
	 */
	public function listValuesForQuestion(int $questionId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('value_json')->from($this->getTableName())
			->where($qb->expr()->eq('question_id', $qb->createNamedParameter($questionId, IQueryBuilder::PARAM_INT)));
		$out = [];
		foreach ($qb->executeQuery()->fetchAll() as $row) {
			$out[] = (string)$row['value_json'];
		}
		return $out;
	}

	public function deleteForResponse(int $responseId): void
	{
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('response_id', $qb->createNamedParameter($responseId, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}

	/**
	 * Bulk erasure for survey deletion. Answers carry the actual response
	 * content — deleting only svc_response rows would orphan free-text
	 * answers forever (GDPR erasure hole). Must run BEFORE the response
	 * rows are removed.
	 */
	public function deleteForSurvey(int $surveyId): void
	{
		// NOTE: QB named parameters do not carry across a getSQL() subquery
		// boundary — the value is int-cast and inlined instead (type-safe).
		$sub = $this->db->getQueryBuilder();
		$sub->select('id')->from('svc_response')
			->where('survey_id = ' . (int)$surveyId);
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->in('response_id', $qb->createFunction($sub->getSQL())));
		$qb->executeStatement();
	}

}
