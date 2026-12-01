<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\BackgroundJob;

use OCA\SurveyCheck\Db\AiJobMapper;
use OCA\SurveyCheck\Service\AiWorker;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use OCP\TaskProcessing\IManager as ITaskManager;

class AiWorkerJob extends TimedJob
{
	public function __construct(
		ITimeFactory $time,
		private readonly AiJobMapper $jobs,
		private readonly ?ITaskManager $taskManager = null,
	) {
		parent::__construct($time);
		$this->setInterval(120);
		$this->setTimeSensitivity(TimedJob::TIME_INSENSITIVE);
	}

	protected function run($argument): void
	{
		AiWorker::run($this->jobs, $this->taskManager);
	}
}
