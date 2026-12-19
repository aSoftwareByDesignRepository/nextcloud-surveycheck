<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\Activity;

use OCP\Activity\IEvent;
use OCP\Activity\IProvider;
use OCP\IURLGenerator;
use OCP\L10N\IFactory;

/**
 * Activity renderer for assignment/reminder/due events. Semantic subjects
 * only — respondent identity is never rendered (NN-01).
 */
class Provider implements IProvider
{
	public function __construct(
		private readonly IFactory $l10nFactory,
		private readonly IURLGenerator $url,
	) {
	}

	public function parse($language, IEvent $event, ?IEvent $previousEvent = null): IEvent
	{
		if ($event->getApp() !== 'surveycheck') {
			throw new \InvalidArgumentException('not our app');
		}
		$l = $this->l10nFactory->get('surveycheck', $language);
		$title = mb_substr((string)($event->getSubjectParameters()['title'] ?? ''), 0, 120);
		$event->setIcon($this->url->getAbsoluteURL($this->url->imagePath('surveycheck', 'app-dark.svg')));
		$event->setLink($this->url->linkToRouteAbsolute('surveycheck.page.index'));

		return match ($event->getSubject()) {
			'svc.assigned' => $event->setParsedSubject(
				$title === '' ? $l->t('A survey was assigned to you.')
					: $l->t('A survey was assigned to you: %s', [$title])),
			'svc.reminder' => $event->setParsedSubject(
				$title === '' ? $l->t('Reminder: a survey is waiting for your answer.')
					: $l->t('Reminder: %s is waiting for your answer.', [$title])),
			'svc.due_soon' => $event->setParsedSubject(
				$title === '' ? $l->t('A survey closes soon.')
					: $l->t('Survey %s closes soon.', [$title])),
			'svc.submitted' => $event->setParsedSubject($l->t('You submitted a survey answer.')),
			'svc.published' => $event->setParsedSubject(
				$title === '' ? $l->t('A survey was published.')
					: $l->t('Survey %s was published.', [$title])),
			'svc.closed' => $event->setParsedSubject(
				$title === '' ? $l->t('A survey was closed.')
					: $l->t('Survey %s was closed.', [$title])),
			'svc.quorum' => $event->setParsedSubject(
				$title === '' ? $l->t('A survey reached its quorum.')
					: $l->t('Survey %s reached its quorum.', [$title])),
			'svc.moderation' => $event->setParsedSubject($l->t('New suggestions are waiting for review.')),
			'svc.trigger_fired' => $event->setParsedSubject($l->t('A survey trigger sent invitations.')),
			default => throw new \InvalidArgumentException('unknown subject'),
		};
	}
}
