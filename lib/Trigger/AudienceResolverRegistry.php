<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\Trigger;

use OCA\SurveyCheck\Trigger\Resolver\TicketResolvedCsatResolver;

/**
 * Registry of audience resolvers (spec §10.7): each keyed resolver maps a
 * sibling-app event payload → invitee e-mail/uids. Resolvers degrade
 * best-effort when the sibling app is disabled (isEnabledForUser).
 */
class AudienceResolverRegistry
{
	/** @var array<string,AudienceResolver> */
	private array $resolvers = [];

	public function __construct(TicketResolvedCsatResolver $csat)
	{
		$this->resolvers[$csat->key()] = $csat;
	}

	public function get(string $key): ?AudienceResolver
	{
		return $this->resolvers[$key] ?? null;
	}

	/**
	 * @return list<string>|null
	 */
	public function resolve(string $key, array $config, array $payload): ?array
	{
		return $this->get($key)?->resolve($config, $payload);
	}

	/** @return list<string> resolver keys for the trigger UI */
	public function keys(): array
	{
		return array_keys($this->resolvers);
	}
}
