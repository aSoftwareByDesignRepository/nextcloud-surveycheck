<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\Service;

/**
 * Hashed public tokens (tourcheck TokenService convention): the URL carries
 * the raw token; storage sees only the SHA-256 hash. 32 bytes entropy →
 * base64url 43 chars.
 */
class TokenService
{
	private const BYTES = 32;

	public function generate(): string
	{
		return rtrim(strtr(base64_encode(random_bytes(self::BYTES)), '+/', '-_'), '=');
	}

	public function hash(string $raw): string
	{
		return hash('sha256', 'svc-token-v1|' . $raw);
	}

	/**
	 * Short human-typable voting code: digits only (per spec, letter-free to
	 * dodge confusables), grouped for display by template.
	 */
	public function generateVotingCode(int $digits = 8): string
	{
		$out = '';
		while (strlen($out) < $digits) {
			$out .= str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
		}
		return substr($out, 0, $digits);
	}

	public function hashVotingCode(string $raw): string
	{
		return hash('sha256', 'svc-code-v1|' . trim($raw));
	}
}
