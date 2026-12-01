<?php

declare(strict_types=1);

namespace OCA\SurveyCheck\BackgroundJob;

use OCA\SurveyCheck\Service\AuditService;
use OCA\SurveyCheck\Service\ConfigService;
use OCA\SurveyCheck\Service\RetentionService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;

/** Retention horizon enforcement (spec MH-11): delete identifiable rows
 * past their horizon; anonymous ballots age out with the survey. */
class RetentionJob extends TimedJob
{
	public function __construct(
		ITimeFactory $time,
		private readonly RetentionService $retention,
		private readonly ConfigService $config,
		private readonly AuditService $audit,
	) {
		parent::__construct($time);
		$this->setInterval(86400);
	}

	protected function run($argument): void
	{
		$months = $this->config->getInt('retention_months');
		if ($months <= 0) {
			return; // keep forever
		}
		$purged = $this->retention->enforce($months);
		if ($purged > 0) {
			$this->audit->record('retention.enforce', 'system', null, ['count' => $purged, 'months' => $months]);
		}
	}
}
