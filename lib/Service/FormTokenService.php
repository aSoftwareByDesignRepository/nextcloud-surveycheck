<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\Service;

use OCA\SurveyCheck\Db\FormToken;
use OCA\SurveyCheck\Db\FormTokenMapper;
use OCA\SurveyCheck\Exception\DomainException;
use OCA\SurveyCheck\Support\UniqueConflict;

/**
 * Single-use guest form token (spec §11.2/§11.5, whistlecheck convention):
 * every public form renders an embedded token consumed atomically on POST —
 * replay or double-submit sees the uniform rejection, never a second write.
 *
 * Also enforces a minimum submit delay (bot floor) and binds the token to
 * the credential hash (link/invitation/code) it was minted for — a token
 * from one ballot never validates a POST on another.
 */
class FormTokenService
{
	public const KIND_SUBMIT = 'submit';
	public const KIND_CODE_ENTRY = 'code';
	public const KIND_SUGGEST = 'suggest';
	public const KIND_OPTOUT = 'optout';

	private const TTL_SECONDS = 7200;
	private const MIN_SUBMIT_DELAY = 2;

	public function __construct(
		private readonly FormTokenMapper $mapper,
		private readonly RateLimitService $rateLimit,
	) {
	}

	/**
	 * Mint a token for a rendered form.
	 *
	 * @param string $clientIp raw client IP — hashed into the rate bucket,
	 *                         never stored
	 * @param string|null $refHash credential hash the token is bound to
	 */
	public function mint(string $kind, string $clientIp, ?string $refHash = null): string
	{
		for ($attempt = 0; $attempt < 3; $attempt++) {
			$now = new \DateTime('now', new \DateTimeZone('UTC'));
			$tok = new FormToken();
			$tok->setToken(bin2hex(random_bytes(32)));
			$tok->setBucketHash($this->rateLimit->bucketFor($clientIp, RateLimitService::KIND_TOKEN));
			$tok->setKind($kind);
			$tok->setRefHash($this->bindHash($refHash));
			$tok->setIssuedAt($now);
			$tok->setMinSubmitAt((new \DateTime('@' . ($now->getTimestamp() + self::MIN_SUBMIT_DELAY))));
			$tok->setUsed(0);
			try {
				$this->mapper->insert($tok);
				return $tok->getToken();
			} catch (\Throwable $e) {
				if ($attempt === 2 || !UniqueConflict::isUniqueConstraintViolation($e)) {
					throw $e;
				}
			}
		}
		throw new \LogicException('unreachable');
	}

	/**
	 * Consume a submitted token atomically. Uniform failure for unknown /
	 * used / too-early / expired / wrong-kind / wrong-ref — one error class,
	 * no oracle.
	 *
	 * @throws DomainException invalid_or_expired
	 */
	public function consume(string $raw, string $kind, ?string $refHash = null): void
	{
		$fail = static fn(): DomainException => new DomainException(
			'invalid_or_expired', 'The form has expired or was already submitted — please reload the page.', 401);
		if ($raw === '') {
			throw $fail();
		}
		$row = $this->mapper->findByToken($raw);
		$now = new \DateTime('now', new \DateTimeZone('UTC'));
		if ($row === null
			|| $row->getKind() !== $kind
			|| $now < $row->getMinSubmitAt()
			|| ($now->getTimestamp() - $row->getIssuedAt()->getTimestamp()) > self::TTL_SECONDS
			|| ($row->getRefHash() !== null && $row->getRefHash() !== $this->bindHash($refHash))) {
			throw $fail();
		}
		if (!$this->mapper->claim($raw)) {
			throw $fail();
		}
		// A consumed token has no further security value. Deleting it removes a
		// long-lived timing/credential artifact while replay still fails uniformly.
		$this->mapper->deleteByToken($raw);
	}

	/**
	 * The persisted binding is a one-way derivation of the delivery credential,
	 * never the invitation/share token hash itself. This avoids a direct DB join
	 * from form-token telemetry back to an invitation e-mail row.
	 */
	private function bindHash(?string $refHash): ?string
	{
		return $refHash === null ? null : hash('sha256', 'svc-formref-v1|' . $refHash);
	}

	public function purgeOlderThan(int $seconds = 86400): int
	{
		$cutoff = new \DateTime('@' . (time() - $seconds));
		return $this->mapper->purgeOlderThan($cutoff->setTimezone(new \DateTimeZone('UTC')));
	}
}
