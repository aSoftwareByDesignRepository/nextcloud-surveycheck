<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\Exception;

/**
 * Stable wire contract (spec §12.5.3): licensed routes answer
 * `403 license_required`, never a fake success and never a hidden-button
 * client-side-only check.
 */
class LicenseRequiredException extends DomainException
{
	public function __construct(string $feature)
	{
		parent::__construct('license_required', 'This feature requires a SurveyCheck license (' . $feature . ').', 403);
	}
}
