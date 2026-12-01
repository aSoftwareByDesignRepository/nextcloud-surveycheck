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

/** @template-extends QBMapper<ShareLink> */
class ShareLinkMapper extends QBMapper
{
	public function __construct(IDBConnection $db)
	{
		parent::__construct($db, 'svc_sharelink', ShareLink::class);
	}

	public function find(int $id): ?ShareLink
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

	public function findByTokenHash(string $hash): ?ShareLink
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('token_hash', $qb->createNamedParameter($hash)));
		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	/** @return list<ShareLink> */
	public function listForSurvey(int $surveyId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('survey_id', $qb->createNamedParameter($surveyId, IQueryBuilder::PARAM_INT)))
			->orderBy('id', 'DESC');
		return $this->findEntities($qb);
	}

	/** @return list<ShareLink> every live link (public-surface dashboard). */
	public function listActive(): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->isNull('revoked_at'))
			->orderBy('id', 'DESC')
			->setMaxResults(500);
		return $this->findEntities($qb);
	}

	public function revoke(int $id, \DateTimeInterface $now): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('revoked_at', $qb->createNamedParameter($now->format('Y-m-d H:i:s')))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->isNull('revoked_at'));
		return $qb->executeStatement();
	}

	/** Mass kill-switch — every live link on a survey dead in one statement. */
	public function revokeForSurvey(int $surveyId, \DateTimeInterface $now): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('revoked_at', $qb->createNamedParameter($now->format('Y-m-d H:i:s')))
			->where($qb->expr()->eq('survey_id', $qb->createNamedParameter($surveyId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->isNull('revoked_at'));
		return $qb->executeStatement();
	}


	/**
	 * Count of live (non-revoked, non-expired) share links — free-tier cap check.
	 */
	public function countLive(): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('id'))
			->from('svc_sharelink')
			->where($qb->expr()->isNull('revoked_at'))
			->andWhere($qb->expr()->orX(
				$qb->expr()->isNull('expires_at'),
				$qb->expr()->gt('expires_at', $qb->createFunction('CURRENT_TIMESTAMP')),
			));
		return (int)$qb->executeQuery()->fetchOne();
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