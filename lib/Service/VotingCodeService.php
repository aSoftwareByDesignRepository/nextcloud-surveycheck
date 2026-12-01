<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\Service;

use OCA\SurveyCheck\Db\VoteCode;
use OCA\SurveyCheck\Db\VoteCodeMapper;
use OCA\SurveyCheck\Exception\DomainException;

/**
 * Single-use voting codes (spec US-028–030, §5.4).
 *
 * NN-17: entry outcome is uniform — "invalid or already used" for every
 * failure class (wrong digits, used, revoked batch, wrong survey). No
 * oracle distinguishing existing-but-used codes.
 * Codes stored hashed; the raw typed code never persists (NN-16: the row
 * carries zero identity columns).
 */
class VotingCodeService
{
	public const UNIFORM_MSG = 'This code is invalid or has already been used.';

	public function __construct(
		private readonly VoteCodeMapper $mapper,
		private readonly TokenService $tokens,
		private readonly RateLimitService $rateLimit,
	) {
	}

	/**
	 * Mint `count` single-use codes for a survey. Returns raw codes for the
	 * one-time display/download — never stored raw.
	 *
	 * @return list<string> raw codes
	 */
	public function mintBatch(int $surveyId, int $count, ?string $batchId = null): array
	{
		$batchId = $batchId ?? bin2hex(random_bytes(13));
		$out = [];
		$seen = [];
		for ($i = 0; $i < $count; $i++) {
			do {
				$raw = $this->tokens->generateVotingCode();
				$h = $this->tokens->hashVotingCode($raw);
			} while (isset($seen[$h]) || $this->mapper->findByCodeHash($h) !== null);
			$seen[$h] = true;
			$row = new VoteCode();
			$row->setSurveyId($surveyId);
			$row->setCodeHash($h);
			$row->setBatchId($batchId);
			$row->setStatus('unused');
			$row->setCreatedAt(new \DateTime('now', new \DateTimeZone('UTC')));
			$this->mapper->insert($row);
			$out[] = $raw;
		}
		return $out;
	}

	/**
	 * Uniform-entry resolution (NN-17): rate-limited lookup returns the code
	 * row only when genuinely usable for THIS survey; every failure shape
	 * throws the same exception so callers render one message.
	 *
	 * @throws DomainException uniform
	 */
	public function resolveForEntry(int $surveyId, string $rawCode, string $clientIp, bool $allowChange = false): VoteCode
	{
		$this->rateLimit->check($clientIp, RateLimitService::KIND_CODE);
		$fail = static fn(): DomainException => new DomainException('code_invalid', self::UNIFORM_MSG, 400);
		$code = $this->mapper->findByCodeHash($this->tokens->hashVotingCode($rawCode));
		if ($code === null
			|| $code->getSurveyId() !== $surveyId
			|| !in_array($code->getStatus(), $allowChange ? ['unused', 'used'] : ['unused'], true)) {
			throw $fail();
		}
		return $code;
	}

	/**
	 * Atomic burn on submission inside the submit TX: exactly one concurrent
	 * submit wins; the loser re-enters the uniform path (NN-17 + NN-03).
	 */
	public function burn(int $codeId, ?\DateTimeInterface $usedAt = null): bool
	{
		return $this->mapper->claimUsed($codeId, $usedAt ?? new \DateTime('now', new \DateTimeZone('UTC'))) === 1;
	}

	/** allow_change re-entry: code is the amend handle (§5.4). */
	public function reopen(int $codeId): bool
	{
		return $this->mapper->reopenUsed($codeId) === 1;
	}

	public function revokeBatch(int $surveyId, string $batchId): int
	{
		return $this->mapper->revokeBatch($surveyId, $batchId);
	}
}
