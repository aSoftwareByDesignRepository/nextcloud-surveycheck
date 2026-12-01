<?php

declare(strict_types=1);

namespace OCA\SurveyCheck\BackgroundJob;

use OCA\SurveyCheck\Db\SurveyMapper;
use OCA\SurveyCheck\Db\TrigEventMapper;
use OCA\SurveyCheck\Db\TriggerMapper;
use OCA\SurveyCheck\Service\TriggerService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use OCP\IURLGenerator;

/** Fires due trigger events (delay/scheduled fan-out, §10.7). */
class TriggerJob extends TimedJob
{
	public function __construct(
		ITimeFactory $time,
		private readonly TrigEventMapper $events,
		private readonly TriggerMapper $triggers,
		private readonly SurveyMapper $surveys,
		private readonly TriggerService $service,
		private readonly IURLGenerator $url,
	) {
		parent::__construct($time);
		$this->setInterval(300);
	}

	protected function run($argument): void
	{
		$now = new \DateTime('now', new \DateTimeZone('UTC'));
		$base = $this->url->getAbsoluteURL('/apps/surveycheck');
		foreach ($this->events->listDue($now, 50) as $event) {
			$trigger = $this->triggers->find($event->getTriggerId());
			if ($trigger === null || $trigger->getStatus() !== 'active') {
				$this->events->markFired((int)$event->getId(), $now);
				continue;
			}
			$survey = $this->surveys->find($trigger->getSurveyId());
			if ($survey === null) {
				$this->events->markFired((int)$event->getId(), $now);
				continue;
			}
			$this->service->fire($event, $trigger, $survey, $base);
		}
	}
}
