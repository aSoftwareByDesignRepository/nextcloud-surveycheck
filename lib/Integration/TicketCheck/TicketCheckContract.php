<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\Integration\TicketCheck;

/**
 * Wire contract metadata for the optional TicketCheck integration.
 *
 * These are strings only: SurveyCheck must remain installable and bootable
 * without TicketCheck, so no class from the sibling app is ever imported or
 * type-hinted here.
 */
final class TicketCheckContract
{
	public const APP_ID = 'ticketcheck';
	public const EVENT_TICKET_RESOLVED = 'ticket_resolved';
	public const RESOLVER_CSAT = 'ticketcheck.ticket_resolved.csat';

	/**
	 * Canonical typed event name TicketCheck dispatches when a ticket enters
	 * its terminal done state. Kept as a string deliberately: the class is
	 * absent when the sibling app is not installed.
	 */
	public const TICKET_RESOLVED_EVENT_CLASS = 'OCA\\Ticketcheck\\Event\\TicketResolvedEvent';

	private function __construct()
	{
	}
}
