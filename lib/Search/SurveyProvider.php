<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\Search;

use OCA\SurveyCheck\Db\Survey;
use OCA\SurveyCheck\Db\SurveyAclMapper;
use OCA\SurveyCheck\Db\SurveyMapper;
use OCA\SurveyCheck\Service\RoleService;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\Search\IProvider;
use OCP\Search\ISearchQuery;
use OCP\Search\SearchResult;
use OCP\Search\SearchResultEntry;

/**
 * Unified search over surveys the caller may manage — owned + any ACL grant
 * (direct user grant or group membership). Title/subtitle match, LIKE in PHP
 * over the ACL-scoped candidate set (small by construction).
 */
class SurveyProvider implements IProvider
{
	private const LIMIT = 25;

	public function __construct(
		private readonly SurveyMapper $surveys,
		private readonly SurveyAclMapper $acl,
		private readonly RoleService $roles,
		private readonly IGroupManager $groupManager,
		private readonly IURLGenerator $url,
		private readonly IL10N $l10n,
	) {
	}

	public function getId(): string
	{
		return 'surveycheck';
	}

	public function getName(): string
	{
		return $this->l10n->t('Surveys');
	}

	public function getOrder(string $route, array $routeParameters): ?int
	{
		return 40;
	}

	public function search(IUser $user, ISearchQuery $query): SearchResult
	{
		$term = trim((string)$query->getTerm());
		$uid = $user->getUID();
		if ($term === '' || !$this->roles->mayEnter($uid)) {
			return SearchResult::complete($this->getName(), []);
		}
		$candidates = [];
		foreach ($this->surveys->listForOwner($uid) as $s) {
			$candidates[(int)$s->getId()] = $s;
		}
		$groupIds = $this->groupManager->getUserGroupIds($user);
		foreach ($this->acl->listForUser($uid) as $grant) {
			if (!isset($candidates[(int)$grant->getSurveyId()])) {
				$s = $this->surveys->find((int)$grant->getSurveyId());
				if ($s !== null) {
					$candidates[(int)$s->getId()] = $s;
				}
			}
		}
		foreach ($this->acl->listForGroups($groupIds) as $grant) {
			if (!isset($candidates[(int)$grant->getSurveyId()])) {
				$s = $this->surveys->find((int)$grant->getSurveyId());
				if ($s !== null) {
					$candidates[(int)$s->getId()] = $s;
				}
			}
		}

		$needle = mb_strtolower($term);
		$entries = [];
		foreach ($candidates as $s) {
			$hay = mb_strtolower((string)$s->getTitle() . ' ' . (string)$s->getDescription());
			if (!str_contains($hay, $needle)) {
				continue;
			}
			$entries[] = new SearchResultEntry(
				$this->url->getAbsoluteURL($this->url->imagePath('surveycheck', 'app-dark.svg')),
				mb_substr((string)$s->getTitle(), 0, 120),
				$s->getStatus(),
				$this->url->linkToRouteAbsolute('surveycheck.page.editor', ['id' => (string)$s->getId()]),
				'',
				true,
			);
			if (count($entries) >= self::LIMIT) {
				break;
			}
		}
		return SearchResult::complete($this->getName(), $entries);
	}
}
