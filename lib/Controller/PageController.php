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
use OCA\SurveyCheck\ConfigTransfer\TransferReceiptStore;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IDateTimeZone;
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
		private readonly IDateTimeZone $dateTimeZone,
		private readonly TransferReceiptStore $transferReceipts,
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
		$isAdmin = $this->roles->isAppAdmin($uid);
		$lang = method_exists($this->l, 'getLanguageCode') ? (string)$this->l->getLanguageCode() : 'en';
		$htmlLang = str_replace('_', '-', $lang);
		if (strlen($htmlLang) === 2) {
			$htmlLang = strtolower($htmlLang) . '-' . strtoupper($htmlLang === 'en' ? 'GB' : $htmlLang);
		}
		try {
			$timezone = $this->dateTimeZone->getTimeZone()->getName();
		} catch (\Throwable) {
			$timezone = 'UTC';
		}
		$homeUrl = $this->urlGenerator->linkToRoute('surveycheck.page.index');
		$surveysUrl = $this->urlGenerator->linkToRoute('surveycheck.page.surveys');
		$settingsUrl = $this->urlGenerator->linkToRoute('surveycheck.page.settings');
		$navItemActive = $template !== 'settings';
		$view = [
			'urlGenerator' => $this->urlGenerator,
			'svc_uid' => $uid,
			'svc_roles' => $this->roles->rolesFor($uid),
			'svc_admin' => $isAdmin,
			'config' => $this->config->getAll(),
			'roleLabel' => $isAdmin ? $this->l->t('App admin') : $this->l->t('Member'),
			'brandIcon' => 'clipboard-check',
			'brandTitle' => $this->l->t('SurveyCheck'),
			'brandSubtitle' => $this->l->t('Privacy-first surveys'),
			'pageIcon' => $template === 'settings' ? 'settings' : 'clipboard-list',
			'clientHints' => ['locale' => $lang, 'htmlLang' => $htmlLang, 'timezone' => $timezone],
			'glossary' => [],
			'homeUrl' => $homeUrl,
			'navGroups' => [[
				'label' => $this->l->t('Work'),
				'items' => [[
					'id' => 'surveys',
					'label' => $this->l->t('Surveys'),
					'hint' => $this->l->t('Create, answer and analyse'),
					'href' => $surveysUrl,
					'icon' => 'clipboard-list',
					'active' => $navItemActive,
				]],
			]],
			'settingsNav' => $isAdmin ? [[
				'id' => 'settings',
				'label' => $this->l->t('Administration'),
				'hint' => $this->l->t('Access, retention and transfer'),
				'href' => $settingsUrl,
				'icon' => 'settings',
				'active' => $template === 'settings',
			]] : [],
			'pageActions' => [],
			'urls' => ['home' => $homeUrl, 'surveys' => $surveysUrl, 'settings' => $settingsUrl],
		];
		if ($template === 'settings') {
			$view['transferLastReceipt'] = $this->transferReceipts->lastReceipt();
			$view['transferExportBlurb'] = $this->l->t('Download SurveyCheck settings, themes and configuration data as one encrypted file — then import it on your production instance. Response ballots and license ledger rows are never exported.');
		}
		$merged = array_merge($view, $params);
		// Templates may declare partial URL maps; missing/empty entries must keep
		// the canonical shell URLs instead of erasing the breadcrumb/navigation.
		$urls = $view['urls'];
		foreach ((array)($params['urls'] ?? []) as $key => $value) {
			if ($value !== null && $value !== '') {
				$urls[$key] = $value;
			}
		}
		$merged['urls'] = $urls;
		return new TemplateResponse('surveycheck', $template, $merged);
	}
}
