<?php

declare(strict_types=1);

namespace OCA\SurveyCheck\BackgroundJob;

use OCA\SurveyCheck\Db\IdemKeyMapper;
use OCA\SurveyCheck\Service\FormTokenService;
use OCA\SurveyCheck\Db\RateBucketMapper;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;

/** Idempotency-key + form-token + rate-bucket purge (ticketcheck precedent). */
class IdempotencyPurgeJob extends TimedJob
{
	public function __construct(
		ITimeFactory $time,
		private readonly IdemKeyMapper $idem,
		private readonly FormTokenService $formTokens,
		private readonly RateBucketMapper $rate,
	) {
		parent::__construct($time);
		$this->setInterval(86400);
	}

	protected function run($argument): void
	{
		$cutoff = new \DateTime('@' . (time() - 30 * 86400));
		$this->idem->purgeOlderThan($cutoff->setTimezone(new \DateTimeZone('UTC')));
		$this->formTokens->purgeOlderThan(86400);
		$this->rate->purgeExpired(new \DateTime('now', new \DateTimeZone('UTC')));
	}
}
