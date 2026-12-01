<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\Trigger;

interface AudienceResolver
{
	public function key(): string;

	/**
	 * Map an event payload + trigger config → invitee e-mails.
	 *
	 * @param array<string,mixed> $config trigger config (delay, throttle…)
	 * @param array<string,mixed> $payload the sibling event payload
	 * @return list<string> e-mail addresses (may be empty — never throws)
	 */
	public function resolve(array $config, array $payload): array;
}
