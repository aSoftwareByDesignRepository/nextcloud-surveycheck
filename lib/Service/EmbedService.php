<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\Service;

use OCA\SurveyCheck\Db\ShareLink;

/**
 * Website-embed contract (spec §10.10, normative).
 *
 * NN-22: `frame-ancestors` is NEVER `*` — always `'self'` plus the
 * declared `allowed_domains` on the share link. A link with no declared
 * domains answers `?embed=1` with the uniform 404 (existence is itself
 * gated information).
 *
 * Domain matching is dot-boundary exact: 'example.com' matches
 * 'example.com' and 'sub.example.com', never 'notexample.com' or
 * 'example.com.evil.io'.
 */
class EmbedService
{
	/**
	 * The frame-ancestors value for a link's declared domains.
	 * Returns null when the link may not be embedded at all.
	 */
	public function frameAncestors(ShareLink $link): ?string
	{
		$domains = $this->allowedDomains($link);
		if ($domains === []) {
			return null;
		}
		$ancestors = ["'self'"];
		foreach ($domains as $d) {
			$ancestors[] = 'https://' . $d;
			$ancestors[] = 'https://*.' . $d;
		}
		return implode(' ', $ancestors);
	}

	/**
	 * May this link render in embed mode at all? (no declared domains → no)
	 */
	public function isEmbeddable(ShareLink $link): bool
	{
		return $this->allowedDomains($link) !== [];
	}

	/**
	 * Declared domains for the link, normalized (lowercase, dot-boundary
	 * validated, no scheme/path/port).
	 *
	 * @return list<string>
	 */
	public function allowedDomains(ShareLink $link): array
	{
		$raw = $link->getAllowedDomains();
		if ($raw === null || $raw === '') {
			return [];
		}
		$list = json_decode($raw, true);
		if (!is_array($list)) {
			return [];
		}
		$out = [];
		foreach ($list as $d) {
			$d = strtolower(trim((string)$d));
			if ($this->validDomain($d)) {
				$out[] = $d;
			}
		}
		return $out;
	}

	/**
	 * Validate a declared domain: plain hostname, dot-boundary safe.
	 */
	public function validDomain(string $d): bool
	{
		if ($d === '' || strlen($d) > 253 || str_contains($d, '*')) {
			return false;
		}
		// labels: alnum + hyphens, no leading/trailing hyphen, TLD ≥2 chars
		return (bool)preg_match(
			'/^(?!-)[a-z0-9-]{1,63}(?<!-)(\.[a-z0-9-]{1,63}(?<!-))*\.[a-z]{2,63}$/',
			$d);
	}

	/**
	 * Normalize + validate an author-supplied domain list.
	 *
	 * @param list<string> $raw
	 * @return list<string>
	 * @throws \InvalidArgumentException on any invalid entry (uniform)
	 */
	public function normalizeDomains(array $raw): array
	{
		$out = [];
		foreach ($raw as $d) {
			$d = strtolower(trim((string)$d));
			$d = preg_replace('#^https?://#', '', $d) ?? $d;
			$d = explode('/', $d)[0];
			if (!$this->validDomain($d)) {
				throw new \InvalidArgumentException('invalid_domain:' . $d);
			}
			$out[$d] = true;
		}
		return array_keys($out);
	}

	/**
	 * Dot-boundary host match: 'example.org' allows 'example.org' and
	 * 'sub.example.org', never 'notexample.org' or 'example.org.evil.io'.
	 * Case-insensitive; trailing dot and IDNA-prefixed hosts tolerated.
	 */
	public function hostAllowed(string $host, array $allowedDomains): bool
	{
		$host = strtolower(rtrim(trim($host), '.'));
		if ($host === '' || !preg_match('/^[a-z0-9-]+(\.[a-z0-9-]+)*$/', $host)) {
			return false;
		}
		foreach ($allowedDomains as $d) {
			$d = strtolower($d);
			if ($host === $d || str_ends_with($host, '.' . $d)) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Origin/Referer gate for embed API calls (NN-22). Returns true when
	 * the given URL's host falls inside the link's declared domains.
	 * A link with no declared domains allows nothing.
	 */
	public function originAllowed(ShareLink $link, ?string $url): bool
	{
		if ($url === null || $url === '') {
			return false;
		}
		$host = parse_url($url, PHP_URL_HOST);
		if (!is_string($host)) {
			return false;
		}
		return $this->hostAllowed($host, $this->allowedDomains($link));
	}

	/**
	 * postMessage contract (§10.10): the embed script posts height + state
	 * events to the parent; the PARENT validates origin against the link's
	 * declared domains — this helper builds the client-side allowlist.
	 *
	 * @return list<string> https origins for embed.js
	 */
	public function embedOrigins(ShareLink $link): array
	{
		return array_map(
			static fn(string $d): string => 'https://' . $d,
			$this->allowedDomains($link));
	}
}
