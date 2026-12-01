<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\Dashboard;

use OCA\SurveyCheck\Db\ParticipationMapper;
use OCA\SurveyCheck\Db\SurveyMapper;
use OCA\SurveyCheck\Service\RoleService;
use OCP\Dashboard\IAPIWidgetV2;
use OCP\Dashboard\IIconWidget;
use OCP\Dashboard\IReloadableWidget;
use OCP\Dashboard\Model\WidgetItem;
use OCP\Dashboard\Model\WidgetItems;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\Util;

/**
 * "Open surveys for you" desklet (v1): the caller's pending assignments.
 * ACL-respecting: lists only rows the uid owes an answer to; no respondent
 * PII is rendered (NN-01 — anonymous ballots never join to identity here,
 * the participation row is the only link).
 */
class OpenSurveysWidget implements IAPIWidgetV2, IIconWidget, IReloadableWidget
{
	private const MAX_ITEMS = 20;

	public function __construct(
		private readonly IL10N $l10n,
		private readonly IURLGenerator $url,
		private readonly ParticipationMapper $participations,
		private readonly SurveyMapper $surveys,
		private readonly RoleService $roles,
	) {
	}

	public function getId(): string
	{
		return 'surveycheck-open';
	}

	public function getTitle(): string
	{
		return $this->l10n->t('Open surveys for you');
	}

	public function getOrder(): int
	{
		return 35;
	}

	public function getIconClass(): string
	{
		return 'icon-checkmark';
	}

	public function getIconUrl(): string
	{
		return $this->url->getAbsoluteURL($this->url->imagePath('surveycheck', 'app-dark.svg'));
	}

	public function getUrl(): ?string
	{
		return $this->url->linkToRoute('surveycheck.page.index');
	}

	public function getReloadInterval(): int
	{
		return 120;
	}

	public function load(): void
	{
		Util::addStyle('surveycheck', 'guest');
	}

	public function getItemsV2(string $userId, ?string $since = null, int $limit = 7): WidgetItems
	{
		$limit = max(1, min(self::MAX_ITEMS, $limit));
		if ($userId === '') {
			return new WidgetItems([], $this->l10n->t('Sign in to see your open surveys.'), '');
		}
		try {
			if (!$this->roles->mayEnter($userId)) {
				return new WidgetItems([], '', '');
			}
			$rows = $this->participations->listForRespondent($userId, 'pending');
		} catch (\Throwable) {
			return new WidgetItems([], '', '');
		}
		if ($rows === []) {
			return new WidgetItems([], '', $this->l10n->t('No open surveys'));
		}
		$items = [];
		foreach (array_slice($rows, 0, $limit) as $p) {
			$survey = $this->surveys->find((int)$p->getSurveyId());
			if ($survey === null || $survey->getStatus() === 'closed') {
				continue;
			}
			$title = mb_substr((string)$survey->getTitle(), 0, 80);
			$closesAt = $survey->getClosesAt();
			$items[] = new WidgetItem(
				$title === '' ? $this->l10n->t('Survey') : $title,
				$this->dueLabel($closesAt instanceof \DateTimeInterface ? $closesAt->getTimestamp() : null),
				$this->url->linkToRoute('surveycheck.page.answer', ['participationId' => (string)$p->getId()]),
				$this->getIconUrl(),
				(string)$p->getId(),
			);
		}
		return new WidgetItems(
			$items,
			$items === [] ? $this->l10n->t('No open surveys') : '',
			$this->l10n->t('%n open survey(s)', ['%n' => count($rows)]),
		);
	}

	private function dueLabel(?int $dueAt): string
	{
		if ($dueAt === null || $dueAt <= 0) {
			return $this->l10n->t('No deadline');
		}
		$now = time();
		$days = (int)floor(($dueAt - $now) / 86400);
		if ($days < 0) {
			return $this->l10n->t('Overdue');
		}
		if ($days === 0) {
			return $this->l10n->t('Due today');
		}
		return $this->l10n->t('Due in %n day(s)', ['%n' => $days]);
	}
}
