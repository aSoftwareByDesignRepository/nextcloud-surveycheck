<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\Settings;

use OCP\AppFramework\Http\TemplateResponse;
use OCP\Settings\ISettings;

/**
 * Admin settings entry — delegates to the in-app settings page
 * (the full surface lives under /apps/surveycheck/settings).
 */
class AdminSettings implements ISettings
{
	public function getForm(): TemplateResponse
	{
		return new TemplateResponse('surveycheck', 'admin-redirect', [], 'blank');
	}

	public function getSection(): string
	{
		return 'surveycheck';
	}

	public function getPriority(): int
	{
		return 50;
	}
}
