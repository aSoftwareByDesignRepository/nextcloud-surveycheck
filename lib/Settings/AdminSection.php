<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\Settings;

use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\Settings\IIconSection;

class AdminSection implements IIconSection
{
	public function __construct(
		private readonly IL10N $l,
		private readonly IURLGenerator $urlGenerator,
	) {
	}

	public function getID(): string
	{
		return 'surveycheck';
	}

	public function getName(): string
	{
		return $this->l->t('SurveyCheck');
	}

	public function getPriority(): int
	{
		return 50;
	}

	public function getIcon(): string
	{
		return $this->urlGenerator->imagePath('surveycheck', 'app-dark.svg');
	}
}
