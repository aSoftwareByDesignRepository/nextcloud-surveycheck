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

/** @template-extends QBMapper<TrigEvent> */
class TrigEventMapper extends QBMapper
{
	public function __construct(IDBConnection $db)
	{
		parent::__construct($db, 'svc_trigevent', TrigEvent::class);
	}

	public function find(int $id): ?TrigEvent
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

	public function findByEvent(int $triggerId, string $eventId): ?TrigEvent
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('trigger_id', $qb->createNamedParameter($triggerId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('event_id', $qb->createNamedParameter($eventId)));
		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	/** @return list<TrigEvent> delayed firings whose time has come. */
	public function listDue(\DateTimeInterface $now, int $limit = 100): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->isNull('fired_at'))
			->andWhere($qb->expr()->lte('fire_after', $qb->createNamedParameter($now->format('Y-m-d H:i:s'))))
			->setMaxResults($limit);
		return $this->findEntities($qb);
	}

	public function markFired(int $id, \DateTimeInterface $now): void
	{
		$this->claim($id, $now, 0, 0);
	}

	/**
	 * Atomically claim a queued event exactly once. The fired_at-IS-NULL
	 * guard makes the first concurrent worker the single winner — without
	 * this, two overlapping TriggerJob runs both fan out invitation mail
	 * for the same event. Returns true only for the claiming worker.
	 */
	public function claim(int $id, \DateTimeInterface $now, int $invitees, int $truncated): bool
	{
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('fired_at', $qb->createNamedParameter($now->format('Y-m-d H:i:s')))
			->set('invitees', $qb->createNamedParameter($invitees, IQueryBuilder::PARAM_INT))
			->set('truncated', $qb->createNamedParameter($truncated, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->isNull('fired_at'));
		return $qb->executeStatement() === 1;
	}

	/**
	 * Cascade via trigger ids (events join surveys through triggers).
	 *
	 * @param list<int> $triggerIds
	 */
	public function deleteForTriggers(array $triggerIds): void
	{
		if ($triggerIds === []) {
			return;
		}
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->in('trigger_id',
				$qb->createNamedParameter($triggerIds, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT_ARRAY)));
		$qb->executeStatement();
	}
}