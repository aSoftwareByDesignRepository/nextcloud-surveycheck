<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\Controller;

use OCA\SurveyCheck\Db\Panel;
use OCA\SurveyCheck\Db\PanelMapper;
use OCA\SurveyCheck\Db\PanelMember;
use OCA\SurveyCheck\Db\PanelMemberMapper;
use OCA\SurveyCheck\Exception\DomainException;
use OCA\SurveyCheck\Exception\ValidationException;
use OCA\SurveyCheck\Service\AdminService;
use OCA\SurveyCheck\Service\AuditService;
use OCA\SurveyCheck\Service\ConfigService;
use OCA\SurveyCheck\Service\ErasureService;
use OCA\SurveyCheck\Service\LicenseService;
use OCA\SurveyCheck\Service\OptOutService;
use OCA\SurveyCheck\Service\RetentionService;
use OCA\SurveyCheck\Service\RoleService;
use OCA\SurveyCheck\Service\SanitizeService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\IRequest;
use OCP\IUserManager;
use OCP\IUserSession;

/**
 * Admin API — every route is behind the dedicated App-Admin role
 * (RoleService::isAppAdmin). Unknown IDs and unauthorized callers get
 * the same NOT_FOUND payload (api-security §1).
 */
class AdminApiController extends Controller
{
	use ApiTrait;

	public function __construct(
		string $appName,
		IRequest $request,
		private readonly IUserSession $userSession,
		private readonly IUserManager $userManager,
		private readonly ConfigService $config,
		private readonly RoleService $roles,
		private readonly AdminService $admin,
		private readonly AuditService $audit,
		private readonly RetentionService $retention,
		private readonly ErasureService $erasure,
		private readonly LicenseService $license,
		private readonly OptOutService $optOut,
		private readonly SanitizeService $sanitize,
		private readonly PanelMapper $panels,
		private readonly PanelMemberMapper $panelMembers,
	) {
		parent::__construct($appName, $request);
	}

	private function uid(): string
	{
		return $this->userSession->getUser()?->getUID() ?? '';
	}

	private function requireAdmin(): void
	{
		if (!$this->roles->isAppAdmin($this->uid())) {
			throw ValidationException::notFound();
		}
	}

	private function fail(\Throwable $e): DataResponse
	{
		if ($e instanceof ValidationException) {
			return new DataResponse([
				'success' => false, 'error' => $e->getErrorCode(),
				'message' => $e->getErrorCode() === 'not_found' ? 'Not found.' : $e->getMessage(),
				'fields' => $e->getFields(),
			], $e->getErrorCode() === 'not_found' ? Http::STATUS_NOT_FOUND : Http::STATUS_BAD_REQUEST);
		}
		if ($e instanceof DomainException) {
			return new DataResponse([
				'success' => false, 'error' => $e->errorCode,
				'message' => $e->getMessage(), 'fields' => [],
			], $e->httpStatus);
		}
		throw $e;
	}

	// ── settings (access door + flags + retention + admins) ─────────

	#[NoAdminRequired]
	public function getSettings(): DataResponse
	{
		try {
			$this->requireAdmin();
			return new DataResponse(['success' => true, 'settings' => [
				'access' => $this->roles->accessSettings(),
				'flags' => $this->config->exportPublicFlags(),
				'retention' => $this->retention->policy(),
				'admins' => $this->roles->adminList(),
				'org_name' => $this->config->get('org_name'),
			]]);
		} catch (\Throwable $e) {
			return $this->fail($e);
		}
	}

	#[NoAdminRequired]
	public function saveSettings(): DataResponse
	{
		try {
			$this->requireAdmin();
			$access = $this->request->getParam('access');
			if (is_array($access)) {
				$this->roles->saveAccess($access, $this->uid());
			}
			$flags = $this->request->getParam('flags');
			if (is_array($flags)) {
				$this->config->saveFlags($flags, $this->uid());
			}
			$months = $this->request->getParam('retention_months');
			if ($months !== null) {
				if (!is_numeric($months)) {
					throw ValidationException::field('retention_months', 'months_invalid');
				}
				$this->retention->save((int)$months, $this->uid());
			}
			$admins = $this->request->getParam('admins');
			if (is_array($admins)) {
				$this->roles->saveAdmins($admins, $this->uid());
			}
			$orgName = $this->request->getParam('org_name');
			if (is_string($orgName)) {
				$this->config->set('org_name', $this->sanitize->title($orgName, 128));
			}
			return new DataResponse(['success' => true]);
		} catch (\Throwable $e) {
			return $this->fail($e);
		}
	}

	// ── public-surface dashboard + kill switch ──────────────────────

	#[NoAdminRequired]
	public function surfaces(): DataResponse
	{
		try {
			$this->requireAdmin();
			return new DataResponse(['success' => true,
				'surfaces' => $this->admin->surfaces(),
				'stats' => $this->admin->stats(),
				'owner_inbox' => $this->admin->ownerInbox()]);
		} catch (\Throwable $e) {
			return $this->fail($e);
		}
	}

	#[NoAdminRequired]
	public function massRevoke(): DataResponse
	{
		try {
			$this->requireAdmin();
			$surveyId = $this->intParam('survey_id'); // null = instance-wide
			$n = $this->admin->massRevoke($surveyId, $this->uid());
			return new DataResponse(['success' => true, 'revoked' => $n]);
		} catch (\Throwable $e) {
			return $this->fail($e);
		}
	}

	// ── GDPR erasure ────────────────────────────────────────────────

	#[NoAdminRequired]
	public function erasure(): DataResponse
	{
		try {
			$this->requireAdmin();
			$identity = $this->strParam('identity');
			if ($identity === '') {
				throw ValidationException::field('identity', 'required');
			}
			$kind = $this->strParam('kind');
			$report = $this->erasure->eraseIdentity($identity, $kind !== '' ? $kind : null);
			// If the identity is a uid, hand ownerless surveys to the pool.
			if ($this->userManager->get($identity) !== null
				|| $this->strParam('kind') === 'uid') {
				$report['transferred'] = $this->erasure->transferOwnerlessSurveys(
					$identity, $this->roles->adminList());
			}
			return new DataResponse(['success' => true, 'report' => $report]);
		} catch (\Throwable $e) {
			return $this->fail($e);
		}
	}

	// ── opt-out register (hashes only — never reversible e-mail) ────

	#[NoAdminRequired]
	public function listOptouts(): DataResponse
	{
		try {
			$this->requireAdmin();
			return new DataResponse(['success' => true, 'rows' => $this->optOut->listAll()]);
		} catch (\Throwable $e) {
			return $this->fail($e);
		}
	}

	#[NoAdminRequired]
	public function addOptout(): DataResponse
	{
		try {
			$this->requireAdmin();
			$email = $this->strParam('email');
			if (!$this->sanitize->validEmail($email)) {
				throw ValidationException::field('email', 'email_invalid');
			}
			$scope = $this->strParam('scope', OptOutService::SCOPE_INSTANCE);
			if (!in_array($scope, [OptOutService::SCOPE_INSTANCE, OptOutService::SCOPE_SURVEY], true)) {
				throw ValidationException::field('scope', 'scope_invalid');
			}
			$this->optOut->suppress($email, $scope, $this->intParam('survey_id'), 'admin');
			return new DataResponse(['success' => true]);
		} catch (\Throwable $e) {
			return $this->fail($e);
		}
	}

	#[NoAdminRequired]
	public function removeOptout(int $id): DataResponse
	{
		try {
			$this->requireAdmin();
			$this->optOut->release($id, $this->uid());
			return new DataResponse(['success' => true]);
		} catch (\Throwable $e) {
			return $this->fail($e);
		}
	}

	// ── audit tail ──────────────────────────────────────────────────

	#[NoAdminRequired]
	public function audit(): DataResponse
	{
		try {
			$this->requireAdmin();
			return new DataResponse(['success' => true,
				'events' => $this->audit->tail($this->intParam('limit', 100) ?? 100)]);
		} catch (\Throwable $e) {
			return $this->fail($e);
		}
	}

	// ── panels (reusable recipient lists) ───────────────────────────

	#[NoAdminRequired]
	public function panels(): DataResponse
	{
		try {
			$this->requireAdmin();
			if (!$this->license->allows(LicenseService::CAP_PANELS)) {
				throw new DomainException('license_required', 'Audience panels require a SurveyCheck license.', 403);
			}
			$out = [];
			foreach ($this->panels->listForUser($this->uid()) as $panel) {
				$members = [];
				foreach ($this->panelMembers->listForPanel((int)$panel->getId()) as $m) {
					$members[] = [
						'email' => $m->getEmailNorm() !== null ? '(registered)' : null,
						'display_name' => $m->getDisplayName(), 'uid' => $m->getUid(),
					];
				}
				$out[] = [
					'id' => (int)$panel->getId(), 'name' => $panel->getName(),
					'members' => $members,
				];
			}
			return new DataResponse(['success' => true, 'panels' => $out]);
		} catch (\Throwable $e) {
			return $this->fail($e);
		}
	}

	#[NoAdminRequired]
	public function savePanel(): DataResponse
	{
		try {
			$this->requireAdmin();
			if (!$this->license->allows(LicenseService::CAP_PANELS)) {
				throw new DomainException('license_required', 'Audience panels require a SurveyCheck license.', 403);
			}
			$panelId = $this->intParam('id');
			$panel = $panelId !== null ? $this->panels->find($panelId) : new Panel();
			if ($panel === null) {
				throw ValidationException::notFound();
			}
			$name = $this->sanitize->title($this->strParam('name'), 128);
			if ($name === '') {
				throw ValidationException::field('name', 'required');
			}
			$panel->setName($name);
			$panel->setCreatedBy($this->uid());
			$now = new \DateTime('now', new \DateTimeZone('UTC'));
			if ($panelId === null) {
				$panel->setCreatedAt($now);
				$panel = $this->panels->insert($panel);
			} else {
				$panel = $this->panels->update($panel);
			}
			// Replace membership wholesale — panel lists are small.
			$members = $this->request->getParam('members', []);
			if (is_array($members)) {
				$this->panelMembers->deleteForPanel((int)$panel->getId());
				foreach ($members as $m) {
					$member = new PanelMember();
					$member->setPanelId((int)$panel->getId());
					$email = $this->sanitize->emailNorm((string)($m['email'] ?? ''));
					$uid = trim((string)($m['uid'] ?? ''));
					if ($uid !== '' && $this->userManager->get($uid) === null) {
						throw ValidationException::field('members', 'user_unknown');
					}
					$member->setEmailNorm($email !== '' ? $email : null);
					$member->setDisplayName(
						isset($m['name']) ? $this->sanitize->title((string)$m['name'], 120) : null);
					$member->setUid($uid !== '' ? $uid : null);
					$this->panelMembers->insert($member);
				}
			}
			return new DataResponse(['success' => true, 'id' => (int)$panel->getId()]);
		} catch (\Throwable $e) {
			return $this->fail($e);
		}
	}
}
