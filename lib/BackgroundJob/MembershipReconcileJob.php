<?php

declare(strict_types=1);

namespace OCA\SurveyCheck\BackgroundJob;

use OCA\SurveyCheck\Db\SurveyMapper;
use OCA\SurveyCheck\Service\ParticipationService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use Psr\Log\LoggerInterface;

/**
 * Group-membership reconcile (spec §10.5, edge 2): join → new pending
 * participation row; leave → pending assign rows of users no longer
 * covered by any current user/group assignment are removed (answered
 * and declined rows survive — the matrix stays honest). The actual
 * coverage math lives in ParticipationService::reconcileGroupMembership
 * so the same dedupe/key derivation is shared with the fan-out path.
 */
class MembershipReconcileJob extends TimedJob
{
	public function __construct(
		ITimeFactory $time,
		private readonly SurveyMapper $surveys,
		private readonly ParticipationService $participation,
		private readonly LoggerInterface $logger,
	) {
		parent::__construct($time);
		$this->setInterval(900);
	}

	protected function run($argument): void
	{
		foreach ($this->surveys->listByStatus('open') as $survey) {
			try {
				$this->participation->reconcileGroupMembership($survey);
			} catch (\Throwable $e) {
				// One broken survey must not starve the rest of the fleet —
				// the next interval retries.
				$this->logger->warning('surveycheck membership reconcile failed for survey {id}: {msg}', [
					'id' => $survey->getId(), 'msg' => $e->getMessage(),
				]);
			}
		}
	}
}
