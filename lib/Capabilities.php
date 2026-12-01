<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck;

use OCA\SurveyCheck\Service\ConfigService;
use OCA\SurveyCheck\Service\LicenseService;
use OCA\SurveyCheck\Service\QuestionTypeRegistry;
use OCP\App\IAppManager;
use OCP\Capabilities\ICapability;
use OCP\IUserSession;

/**
 * Feature-flag contract (MH-14). Exposed on /ocs/v2.php/cloud/capabilities
 * for web JS, embed consumers, and any future family companion surface —
 * §13.1 records that SurveyCheck ships no dedicated companion; these flags
 * are the plug-in points a shared Check-companion would read.
 */
class Capabilities implements ICapability
{
	public function __construct(
		private readonly ConfigService $config,
		private readonly LicenseService $license,
		private readonly IAppManager $appManager,
		private readonly IUserSession $userSession,
	) {
	}

	/**
	 * @return array<string, mixed>
	 */
	public function getCapabilities(): array
	{
		$user = $this->userSession->getUser();
		$pushAvailable = $user !== null
			&& $this->appManager->isEnabledForUser('notifications', $user);

		return [
			'surveycheck' => [
				'version' => 1,
				'features' => [
					'public_links' => $this->config->getBool('public_links'),
					'identified_mode' => $this->config->getBool('identified_mode'),
					'external_invites' => $this->config->getBool('external_invites')
						&& $this->license->allows(LicenseService::CAP_EXTERNAL_INVITES),
					'embeds' => $this->config->getBool('embeds')
						&& $this->license->allows(LicenseService::CAP_EMBEDS),
					'custom_themes' => $this->config->getBool('custom_themes')
						&& $this->license->allows(LicenseService::CAP_CUSTOM_THEMES),
					'nojs_enabled' => $this->config->getBool('nojs_enabled'),
					'ai' => $this->config->getBool('ai_enabled')
						&& $this->license->allows(LicenseService::CAP_AI),
					'push' => $pushAvailable,
					'triggers' => $this->license->allows(LicenseService::CAP_TRIGGERS),
					'reports' => $this->license->allows(LicenseService::CAP_REPORTS),
					'collaboration' => $this->license->allows(LicenseService::CAP_COLLABORATION),
					'qr_posters' => $this->license->allows(LicenseService::CAP_QR_POSTERS),
					'panels' => $this->license->allows(LicenseService::CAP_PANELS),
					'pilot_sendout' => $this->license->allows(LicenseService::CAP_PILOT_SENDOUT),
					// Suggestion polls + moderation are free forever (spec §13.2).
					'suggestion_polls' => true,
					'voting_codes' => true,
				],
				'tiers' => [
					'identified' => $this->config->getBool('identified_mode'),
					'confidential' => true,
					'anonymous' => true,
				],
				'questionTypes' => QuestionTypeRegistry::TYPES,
				'aggregationFloor' => QuestionTypeRegistry::AGGREGATION_FLOOR,
				'free_caps' => [
					'links' => LicenseService::FREE_LINK_CAP,
					'external_responses_month' => LicenseService::FREE_EXTERNAL_MONTHLY_CAP,
				],
				'licensed' => $this->license->isPaid(),
				'companion' => null,
			],
		];
	}
}
