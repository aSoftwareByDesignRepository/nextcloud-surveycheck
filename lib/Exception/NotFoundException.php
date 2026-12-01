<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\Exception;

/**
 * Uniform-404 (spec §3.2a): a survey/invitation/link you cannot access does
 * not exist. Controllers map this to the identical "not found" surface for
 * missing, revoked, unauthorized and out-of-scope objects — no oracle.
 */
class NotFoundException extends DomainException
{
	public function __construct(string $message = 'Not found')
	{
		parent::__construct('not_found', $message, 404);
	}
}
