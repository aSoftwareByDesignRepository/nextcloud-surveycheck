<?php

declare(strict_types=1);

namespace OCA\SurveyCheck\BackgroundJob;

use OCA\SurveyCheck\Db\AlertRuleMapper;
use OCA\SurveyCheck\Db\SurveyMapper;
use OCA\SurveyCheck\Service\AlertService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;

/** Owner alert rules (NH-17): response-rate/NPS/moderation thresholds. */
class AlertJob extends TimedJob
{
	public function __construct(
		ITimeFactory $time,
		private readonly AlertRuleMapper $rules,
		private readonly SurveyMapper $surveys,
		private readonly AlertService $alerts,
	) {
		parent::__construct($time);
		$this->setInterval(3600);
	}

	protected function run($argument): void
	{
		foreach ($this->rules->listActive() as $rule) {
			$survey = $this->surveys->find($rule->getSurveyId() ?? 0);
			$this->alerts->evaluate($rule, $survey);
		}
	}
}
