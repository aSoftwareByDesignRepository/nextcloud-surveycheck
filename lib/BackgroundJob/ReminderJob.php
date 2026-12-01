<?php

declare(strict_types=1);

namespace OCA\SurveyCheck\BackgroundJob;

use OCA\SurveyCheck\Db\SurveyMapper;
use OCA\SurveyCheck\Service\ReminderService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use OCP\IURLGenerator;

/** Daily reminder-ladder scan over open surveys with due dates. */
class ReminderJob extends TimedJob
{
	public function __construct(
		ITimeFactory $time,
		private readonly SurveyMapper $surveys,
		private readonly ReminderService $reminders,
		private readonly IURLGenerator $url,
	) {
		parent::__construct($time);
		$this->setInterval(3600);
	}

	protected function run($argument): void
	{
		$now = new \DateTime('now', new \DateTimeZone('UTC'));
		$base = $this->url->getAbsoluteURL('/apps/surveycheck');
		foreach ($this->surveys->listByStatus('open') as $survey) {
			$this->reminders->runForSurvey($survey, $now, $base);
		}
	}
}
