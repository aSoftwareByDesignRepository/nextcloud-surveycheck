<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\Repair;

use OCA\SurveyCheck\Service\RoleService;
use OCP\IGroupManager;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;

/**
 * Install-time defaults: make sure the App Admin group exists so admins can
 * bind the access door to a real role group. Idempotent.
 */
class EnsureSurveyCheckDefaults implements IRepairStep
{
	public function __construct(
		private readonly IGroupManager $groupManager,
	) {
	}

	public function getName(): string
	{
		return 'Ensure SurveyCheck defaults (app admin group)';
	}

	public function run(IOutput $output): void
	{
		if (!$this->groupManager->groupExists(RoleService::ADMIN_GROUP)) {
			$this->groupManager->createGroup(RoleService::ADMIN_GROUP);
			$output->info('SurveyCheck: created group ' . RoleService::ADMIN_GROUP);
			return;
		}
		$output->info('SurveyCheck: app admin group already exists');
	}
}
