<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\Trigger\Resolver;

use OCA\SurveyCheck\Integration\TicketCheck\TicketCheckContract;
use OCA\SurveyCheck\Trigger\AudienceResolver;
use OCP\App\IAppManager;

/**
 * MH-13: TicketCheck CSAT — a `ticket_resolved` event carries the
 * customer's e-mail; resolver maps payload → one invitee. Degrades to []
 * when TicketCheck is absent/disabled or the payload lacks a usable address
 * (best-effort, never throws).
 */
class TicketResolvedCsatResolver implements AudienceResolver
{
	public function __construct(
		private readonly IAppManager $appManager,
	) {
	}

	public function key(): string
	{
		return TicketCheckContract::RESOLVER_CSAT;
	}

	public function resolve(array $config, array $payload): array
	{
		try {
			if (!$this->appManager->isEnabledForAnyone(TicketCheckContract::APP_ID)) {
				return [];
			}
		} catch (\Throwable) {
			return [];
		}

		$email = $this->payloadEmail($payload);
		if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
			return [];
		}
		return [mb_strtolower($email)];
	}

	/** @param array<string,mixed> $payload */
	private function payloadEmail(array $payload): string
	{
		$candidates = [
			$payload['customer_email'] ?? null,
			$payload['customerEmail'] ?? null,
			$payload['requester_email'] ?? null,
			$payload['requesterEmail'] ?? null,
		];
		if (isset($payload['ticket']) && is_array($payload['ticket'])) {
			$ticket = $payload['ticket'];
			$candidates[] = $ticket['customer_email'] ?? null;
			$candidates[] = $ticket['customerEmail'] ?? null;
		}
		foreach ($candidates as $candidate) {
			if (is_scalar($candidate) && trim((string)$candidate) !== '') {
				return trim((string)$candidate);
			}
		}
		return '';
	}
}
