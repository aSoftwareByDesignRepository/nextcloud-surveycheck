<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\Controller;

use OCA\SurveyCheck\Exception\DomainException;
use OCA\SurveyCheck\Service\AclService;
use OCA\SurveyCheck\Service\ConfigService;
use OCA\SurveyCheck\Service\RoleService;
use OCA\SurveyCheck\Service\SurveyService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IL10N;
use OCP\IUserSession;
use OCP\Util;

/**
 * In-app shell pages. The access door runs FIRST on every page — a user
 * outside the door sees the guest-styled denied page, never the app.
 * Per-survey pages ALSO enforce the survey ACL: a survey you can't see
 * renders the same denied page (uniform inside-session handling).
 */
class PageController extends Controller
{
	public function __construct(
		string $appName,
		IRequest $request,
		private readonly IUserSession $userSession,
		private readonly RoleService $roles,
		private readonly ConfigService $config,
		private readonly SurveyService $surveys,
		private readonly AclService $acl,
		private readonly IURLGenerator $urlGenerator,
		private readonly IL10N $l,
	) {
		parent::__construct($appName, $request);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function index(): TemplateResponse
	{
		return $this->guard() ?? $this->render('surveys');
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function surveys(): TemplateResponse
	{
		return $this->guard() ?? $this->render('surveys');
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function editor(int $id): TemplateResponse
	{
		return $this->guardSurvey($id, 'manager') ?? $this->render('editor', ['surveyId' => $id]);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function results(int $id): TemplateResponse
	{
		return $this->guardSurvey($id, 'viewer') ?? $this->render('results', ['surveyId' => $id]);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function participation(int $id): TemplateResponse
	{
		return $this->guardSurvey($id, 'manager') ?? $this->render('participation', ['surveyId' => $id]);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function moderation(int $id): TemplateResponse
	{
		return $this->guardSurvey($id, 'moderator') ?? $this->render('moderation', ['surveyId' => $id]);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function answer(int $participationId): TemplateResponse
	{
		return $this->guard() ?? $this->render('answer', ['participationId' => $participationId]);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function settings(): TemplateResponse
	{
		return $this->guard() ?? $this->render('settings');
	}

	private function uid(): string
	{
		return $this->userSession->getUser()?->getUID() ?? '';
	}

	/**
	 * Access door — outside → guest-styled 403 denied page.
	 */
	private function guard(): ?TemplateResponse
	{
		$uid = $this->uid();
		if ($uid === '' || !$this->roles->mayEnter($uid)) {
			return $this->denied();
		}
		return null;
	}

	private function guardSurvey(int $id, string $minLevel): ?TemplateResponse
	{
		if (($deny = $this->guard()) !== null) {
			return $deny;
		}
		try {
			$this->surveys->findForUser($id, $this->uid(), $minLevel);
		} catch (DomainException) {
			return $this->denied();
		}
		return null;
	}

	private function denied(): TemplateResponse
	{
		$res = new TemplateResponse('surveycheck', 'denied', [
			'roleLabel' => $this->l->t('Access restricted'),
		], TemplateResponse::RENDER_AS_GUEST);
		$res->setStatus(403);
		return $res;
	}

	private function render(string $template, array $params = []): TemplateResponse
	{
		\OCA\SurveyCheck\Support\AssetRegistrar::registerStyles();
		\OCA\SurveyCheck\Support\AssetRegistrar::registerScripts();
		Util::addScript('surveycheck', 'pages');
		Util::addScript('surveycheck', 'common/view-components');
		if ($template === 'settings') {
			Util::addStyle('surveycheck', 'common/transfer');
			Util::addScript('surveycheck', 'transfer');
		}
		Util::addStyle('surveycheck', 'common/license-page');
		$uid = $this->uid();
		\OCP\Server::get(\OCP\IInitialStateService::class)->provideInitialState(
			'surveycheck', 'boot', [
				'role' => $this->roles->rolesFor($uid),
				'admin' => $this->roles->isAppAdmin($uid),
				'apiBase' => '/api',
			]);
		return new TemplateResponse('surveycheck', $template, array_merge([
			'urlGenerator' => $this->urlGenerator,
			'svc_uid' => $uid,
			'svc_roles' => $this->roles->rolesFor($uid),
			'svc_admin' => $this->roles->isAppAdmin($uid),
			'config' => $this->config->getAll(),
		], $params));
	}
}
