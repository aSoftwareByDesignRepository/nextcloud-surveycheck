<?php

declare(strict_types=1);

namespace OCA\SurveyCheck\BackgroundJob;

use OCA\SurveyCheck\Service\MailSendService;
use OCA\SurveyCheck\Service\OutboxService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;

/**
 * Durable mail worker — claim-after-delivery: rows are claimed CAS
 * (queued→sending), sent, marked; a crashed job re-claims, never loses
 * or duplicates a send.
 */
class OutboxJob extends TimedJob
{
	public function __construct(
		ITimeFactory $time,
		private readonly OutboxService $outbox,
		private readonly MailSendService $sender,
	) {
		parent::__construct($time);
		$this->setInterval(60);
	}

	protected function run($argument): void
	{
		foreach ($this->outbox->claimDue(50) as $row) {
			$this->sender->deliver($row);
		}
	}
}
