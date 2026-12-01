<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\Service;

use OCA\SurveyCheck\Db\AuditEvent;
use OCA\SurveyCheck\Db\AuditEventMapper;
use OCA\SurveyCheck\Exception\DomainException;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;

/**
 * Hash-chained, append-only audit trail (spec §10.1, §11.9).
 *
 * hash = sha256(prev_hash || seq || event || actor || survey_id || payload || created_at)
 *
 * PAYLOAD CONTRACT: whitelisted scalar keys only — a caller passing anything
 * else gets it dropped, never stored. The audit can structurally not carry
 * answer content or respondent PII (NN-class).
 */
class AuditService
{
	private const GENESIS = 'svc-genesis';

	private const ALLOWED_PAYLOAD = [
		'status', 'from', 'to', 'uid', 'target_uid', 'target_type', 'granted_by',
		'count', 'limit', 'kind', 'days', 'months', 'flag', 'reason_class',
		'key', 'version', 'direction', 'option_id', 'question_id',
		'attempts', 'outcome', 'mode', 'tier', 'visibility', 'wave', 'batch',
		'rule', 'scope', 'source', 'event', 'threshold', 'merged_into',
	];

	public function __construct(
		private readonly AuditEventMapper $mapper,
		private readonly ILockingProvider $lockProvider,
	) {
	}

	/**
	 * Append an event. Content-free by construction.
	 *
	 * @param array<string,string|int|bool|null> $payload whitelisted scalars
	 */
	public function record(
		string $eventType,
		?string $actorUid,
		?int $surveyId,
		array $payload = [],
	): AuditEvent {
		$clean = [];
		foreach ($payload as $k => $v) {
			if (!in_array($k, self::ALLOWED_PAYLOAD, true) || (!is_scalar($v) && $v !== null)) {
				continue; // structurally content-free — drop, never store
			}
			$clean[$k] = $v;
		}

		try {
			$this->lockProvider->acquireLock('svc.audit.chain', ILockingProvider::LOCK_EXCLUSIVE, 'audit chain append');
		} catch (LockedException) {
			throw new DomainException('busy', 'Busy — retry', 503);
		}
		try {
			$prev = $this->mapper->findLastForUpdate();
			$seq = $prev === null ? 1 : $prev->getSeq() + 1;
			$prevHash = $prev === null ? self::GENESIS : $prev->getHash();

			$created = new \DateTime('now', new \DateTimeZone('UTC'));
			$createdStr = $created->format('Y-m-d H:i:s');
			$payloadJson = $clean === [] ? null : (string)json_encode($clean, JSON_THROW_ON_ERROR);

			$hash = $this->chainHash($prevHash, $seq, $eventType, $actorUid, $surveyId, $payloadJson, $createdStr);

			$event = new AuditEvent();
			$event->setSeq($seq);
			$event->setPrevHash($prevHash);
			$event->setHash($hash);
			$event->setEventType($eventType);
			$event->setActorUid($actorUid);
			$event->setSurveyId($surveyId);
			$event->setPayloadJson($payloadJson);
			$event->setCreatedAt($created);
			return $this->mapper->insert($event);
		} finally {
			$this->lockProvider->releaseLock('svc.audit.chain', ILockingProvider::LOCK_EXCLUSIVE);
		}
	}

	/**
	 * Re-walk the whole chain. Returns the first broken seq or -1 when intact.
	 */
	public function verifyChain(): int
	{
		$prevHash = self::GENESIS;
		$expectedSeq = 1;
		foreach ($this->mapper->findAllOrdered() as $row) {
			if ($row->getSeq() !== $expectedSeq || $row->getPrevHash() !== $prevHash) {
				return $row->getSeq();
			}
			$recomputed = $this->chainHash(
				$row->getPrevHash(), $row->getSeq(), $row->getEventType(),
				$row->getActorUid(), $row->getSurveyId(), $row->getPayloadJson(),
				$row->getCreatedAt()->format('Y-m-d H:i:s')
			);
			if ($recomputed !== $row->getHash()) {
				return $row->getSeq();
			}
			$prevHash = $row->getHash();
			$expectedSeq++;
		}
		return -1;
	}

	public function chainHash(
		string $prevHash,
		int $seq,
		string $eventType,
		?string $actorUid,
		?int $surveyId,
		?string $payloadJson,
		string $createdStr
	): string {
		return hash('sha256', implode('|', [
			$prevHash,
			(string)$seq,
			$eventType,
			$actorUid ?? '',
			$surveyId === null ? '' : (string)$surveyId,
			$payloadJson ?? '',
			$createdStr,
		]));
	}

	/**
	 * Admin audit tail — newest events first.
	 *
	 * @return list<array<string,mixed>>
	 */
	public function tail(int $limit = 100): array
	{
		$limit = max(1, min($limit, 500));
		$out = [];
		foreach (array_reverse($this->mapper->findAllOrdered($limit)) as $e) {
			$out[] = [
				'seq' => $e->getSeq(), 'event' => $e->getEventType(),
				'actor' => $e->getActorUid(), 'survey_id' => $e->getSurveyId(),
				'at' => $e->getCreatedAt()->format('c'),
			];
		}
		return $out;
	}
}
