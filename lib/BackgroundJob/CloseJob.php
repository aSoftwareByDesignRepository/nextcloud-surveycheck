<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\BackgroundJob;

use OCA\SurveyCheck\Db\SurveyMapper;
use OCA\SurveyCheck\Service\SurveyService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use Psr\Log\LoggerInterface;

/**
 * Deadline lifecycle sweep: an open survey whose closes_at instant has
 * passed enters `closed` exactly once. In-flight ballots remain acceptable
 * for the documented 15-minute grace inside SubmissionService, but no new
 * ballot page is served after the deadline.
 */
class CloseJob extends TimedJob
{
	public function __construct(
		ITimeFactory $time,
		private readonly SurveyMapper $surveys,
		private readonly SurveyService $surveyService,
		private readonly LoggerInterface $logger,
	) {
		parent::__construct($time);
		$this->setInterval(300);
	}

	protected function run($argument): void
	{
		$now = new \DateTime('now', new \DateTimeZone('UTC'));
		foreach ($this->surveys->listExpiredOpen($now) as $survey) {
			try {
				$this->surveyService->close($survey, 'system');
			} catch (\Throwable $e) {
				// A concurrent manual/quorum close is a harmless CAS loss; log
				// and continue so one row cannot starve the rest of the fleet.
				$this->logger->info('surveycheck deadline close skipped for survey {id}: {msg}', [
					'id' => $survey->getId(), 'msg' => $e->getMessage(),
				]);
			}
		}
	}
}
