<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\Service;

use OCP\Activity\IManager as IActivityManager;
use OCP\Notification\IManager as INotificationManager;
use Psr\Log\LoggerInterface;

/**
 * NC unified push + notification bell entries (US-020/025/063). Fail-open:
 * a notifications-app outage must never block assignment fan-out.
 */
class NotifyService
{
	public const SUBJECTS = [
		'assigned' => 'svc.assigned',
		'reminder' => 'svc.reminder',
		'due_soon' => 'svc.due_soon',
		'closed' => 'svc.closed',
		'quorum' => 'svc.quorum',
		'moderation' => 'svc.moderation',
		'trigger_fired' => 'svc.trigger_fired',
		'visibility_widened' => 'svc.visibility_widened',
	];

	/** Stream-only subjects — never pushed (the actor already knows). */
	private const ACTIVITY_SUBJECTS = [
		'submitted' => 'svc.submitted',
		'published' => 'svc.published',
	];

	public function __construct(
		private readonly INotificationManager $notifications,
		private readonly IActivityManager $activity,
		private readonly LoggerInterface $logger,
	) {
	}

	/**
	 * Activity-stream entry (NN-01 compliant): subject + survey title only,
	 * never respondent identity — affectedUid is the stream owner, not a
	 * leaked attribute.
	 */
	public function activity(string $uid, string $kind, int $surveyId, string $title = ''): void
	{
		$subject = self::SUBJECTS[$kind] ?? self::ACTIVITY_SUBJECTS[$kind] ?? null;
		if ($subject === null || $uid === '') {
			return;
		}
		$eventSubject = $subject;
		try {
			$e = $this->activity->generateEvent();
			$e->setApp('surveycheck')
				->setType('surveycheck')
				->setAffectedUser($uid)
				->setAuthor($uid)
				->setTimestamp(time())
				->setSubject($eventSubject, ['title' => $title])
				->setObject('survey', $surveyId, mb_substr($title, 0, 120));
			$this->activity->publish($e);
		} catch (\Throwable $ex) {
			$this->logger->warning('SurveyCheck activity failed: ' . $ex->getMessage());
		}
	}

	public function push(string $uid, string $kind, int $surveyId, string $title = ''): void
	{
		$subject = self::SUBJECTS[$kind] ?? null;
		if ($subject === null || $uid === '') {
			return;
		}
		try {
			$n = $this->notifications->createNotification();
			$n->setApp('surveycheck')
				->setUser($uid)
				->setDateTime(new \DateTime('now', new \DateTimeZone('UTC')))
				->setObject('survey', (string)$surveyId)
				->setSubject($subject, ['title' => $title]);
			$this->notifications->notify($n);
		} catch (\Throwable $e) {
			$this->logger->warning('SurveyCheck push failed: ' . $e->getMessage());
		}
	}

	/**
	 * @param list<string> $uids
	 */
	public function pushMany(array $uids, string $kind, int $surveyId, string $title = ''): int
	{
		$sent = 0;
		foreach (array_unique(array_filter($uids)) as $uid) {
			$this->push($uid, $kind, $surveyId, $title);
			$sent++;
		}
		return $sent;
	}
}
