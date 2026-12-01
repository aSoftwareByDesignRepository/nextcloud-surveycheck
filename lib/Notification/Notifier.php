<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\Notification;

use OCP\IURLGenerator;
use OCP\L10N\IFactory;
use OCP\Notification\INotification;
use OCP\Notification\INotifier;
use OCP\Notification\UnknownNotificationException;

/**
 * Push/notification renderer. Subjects carry semantic keys + a survey title
 * (author-provided, not respondent PII) — under anonymous tier nothing else
 * exists to leak (NN-01).
 */
class Notifier implements INotifier
{
	public function __construct(
		private readonly IFactory $l10nFactory,
		private readonly IURLGenerator $url,
	) {
	}

	public function getID(): string
	{
		return 'surveycheck';
	}

	public function getName(): string
	{
		return 'SurveyCheck';
	}

	public function prepare(INotification $notification, string $languageCode): INotification
	{
		if ($notification->getApp() !== 'surveycheck') {
			throw new UnknownNotificationException('not our app');
		}
		$l = $this->l10nFactory->get('surveycheck', $languageCode);
		$notification->setIcon($this->url->getAbsoluteURL($this->url->imagePath('surveycheck', 'app-dark.svg')));
		$notification->setLink($this->url->linkToRouteAbsolute('surveycheck.page.index'));

		$title = (string)($notification->getSubjectParameters()['title'] ?? '');
		$title = mb_substr($title, 0, 120);
		return match ($notification->getSubject()) {
			'svc.assigned' => $notification->setParsedSubject(
				$title === '' ? $l->t('A survey was assigned to you.')
					: $l->t('A survey was assigned to you: %s', [$title])),
			'svc.reminder' => $notification->setParsedSubject(
				$title === '' ? $l->t('Reminder: a survey is waiting for your answer.')
					: $l->t('Reminder: %s is waiting for your answer.', [$title])),
			'svc.due_soon' => $notification->setParsedSubject(
				$title === '' ? $l->t('A survey closes soon.')
					: $l->t('Survey %s closes soon.', [$title])),
			'svc.closed' => $notification->setParsedSubject($l->t('A survey you follow was closed.')),
			'svc.quorum' => $notification->setParsedSubject($l->t('A survey reached its quorum.')),
			'svc.moderation' => $notification->setParsedSubject($l->t('New suggestions are waiting for review.')),
			'svc.trigger_fired' => $notification->setParsedSubject($l->t('A survey trigger sent invitations.')),
			'svc.visibility_widened' => $notification->setParsedSubject(
				$title === '' ? $l->t('The owner widened who can see the results of a survey you answered.')
					: $l->t('The owner widened who can see the results: %s', [$title])),
			default => throw new UnknownNotificationException('unknown subject'),
		};
	}
}
