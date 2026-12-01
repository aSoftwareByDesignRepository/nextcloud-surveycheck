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

/** @template-extends QBMapper<Outbox> */
class OutboxMapper extends QBMapper
{
	public function __construct(IDBConnection $db)
	{
		parent::__construct($db, 'svc_outbox', Outbox::class);
	}

	public function find(int $id): ?Outbox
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

	/** @return list<Outbox> due rows for the send worker. */
	public function listDue(\DateTimeInterface $now, int $limit = 50): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('status', $qb->createNamedParameter('pending')))
			->andWhere($qb->expr()->orX(
				$qb->expr()->isNull('send_after'),
				$qb->expr()->lte('send_after', $qb->createNamedParameter($now->format('Y-m-d H:i:s')))
			))
			->orderBy('id', 'ASC')
			->setMaxResults($limit);
		return $this->findEntities($qb);
	}

	/** Latest mail row for an invitation — reminder rendering reuses the\n	 * already-delivered personal link instead of storing a second credential. */
	public function findLatestForInvitation(int $invitationId): ?Outbox
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('invitation_id', $qb->createNamedParameter($invitationId, IQueryBuilder::PARAM_INT)))
			->orderBy('id', 'DESC')
			->setMaxResults(1);
		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	/** CAS pending → claimed. Only one worker sends a row (claim-after-delivery). */
	public function claim(int $id): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('status', $qb->createNamedParameter('claimed'))
			->set('attempts', $qb->createFunction('attempts + 1'))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->in('status', $qb->createNamedParameter(['pending', 'claimed'], IQueryBuilder::PARAM_STR_ARRAY)));
		return $qb->executeStatement();
	}

	/** Mark sent only after the mailer accepted it — never mark→send. */
	public function markSent(int $id, \DateTimeInterface $now): void
	{
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('status', $qb->createNamedParameter('sent'))
			->set('last_error', $qb->createNamedParameter(null))
			->set('sent_at', $qb->createNamedParameter($now->format('Y-m-d H:i:s')))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}

	public function markFailed(int $id, string $error, ?\DateTimeInterface $retryAfter): void
	{
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('status', $qb->createNamedParameter($retryAfter === null ? 'failed' : 'pending'))
			->set('last_error', $qb->createNamedParameter(mb_substr($error, 0, 250)))
			->set('send_after', $qb->createNamedParameter($retryAfter?->format('Y-m-d H:i:s')))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}

	public function markSuppressed(int $id): void
	{
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('status', $qb->createNamedParameter('suppressed'))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}

	/**
	 * Delete terminal delivery artifacts for one closed survey. Pending rows
	 * are deliberately untouched here: they are delivery state, not history,
	 * and their own sender/expiry path owns them.
	 */
	public function purgeTerminalForSurvey(int $surveyId): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('survey_id', $qb->createNamedParameter($surveyId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->in('status', $qb->createNamedParameter(['sent', 'failed', 'suppressed'], IQueryBuilder::PARAM_STR_ARRAY)));
		return $qb->executeStatement();
	}

	public function purgeSent(\DateTimeInterface $before): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->in('status', $qb->createNamedParameter(['sent', 'failed', 'suppressed'], IQueryBuilder::PARAM_STR_ARRAY)))
			->andWhere($qb->expr()->lt('created_at', $qb->createNamedParameter($before->format('Y-m-d H:i:s'))));
		return $qb->executeStatement();
	}

	public function countQueued(): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('id'))
			->from($this->getTableName())
			->where($qb->expr()->eq('status', $qb->createNamedParameter('pending')));
		return (int)$qb->executeQuery()->fetchOne();
	}

	public function deleteByDedupeKey(string $dedupeKey): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('dedupe_key', $qb->createNamedParameter($dedupeKey)))
			->andWhere($qb->expr()->eq('status', $qb->createNamedParameter('pending')));
		return $qb->executeStatement();
	}

	public function existsByDedupeKey(string $dedupeKey): bool
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('id'))
			->from($this->getTableName())
			->where($qb->expr()->eq('dedupe_key', $qb->createNamedParameter($dedupeKey)));
		return (int)$qb->executeQuery()->fetchOne() > 0;
	}

	/**
	 * Delete queued/sent mail rows carrying an identity. Reference ids cover
	 * invitation mail even when legacy rows stored mixed-case addresses.
	 *
	 * @param list<int> $participationIds
	 * @param list<int> $invitationIds
	 */
	public function deleteForErasure(
		?string $emailNorm,
		?string $uid,
		array $participationIds,
		array $invitationIds,
	): int {
		$qb = $this->db->getQueryBuilder();
		$expr = $qb->expr();
		$or = $expr->orX();
		if ($emailNorm !== null && $emailNorm !== '') {
			$or->add($expr->eq(
				$qb->func()->lower('to_email'),
				$qb->createNamedParameter($emailNorm)
			));
		}
		if ($uid !== null && $uid !== '') {
			$or->add($expr->eq('to_uid', $qb->createNamedParameter($uid)));
		}
		if ($participationIds !== []) {
			$or->add($expr->in('participation_id', $qb->createNamedParameter($participationIds, IQueryBuilder::PARAM_INT_ARRAY)));
		}
		if ($invitationIds !== []) {
			$or->add($expr->in('invitation_id', $qb->createNamedParameter($invitationIds, IQueryBuilder::PARAM_INT_ARRAY)));
		}
		if ($or->count() === 0) {
			return 0;
		}
		$qb->delete($this->getTableName())->where($or);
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