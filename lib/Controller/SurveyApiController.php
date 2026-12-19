<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\Controller;

use OCA\SurveyCheck\Db\InvitationMapper;
use OCA\SurveyCheck\Db\QuestionMapper;
use OCA\SurveyCheck\Db\ShareLinkMapper;
use OCA\SurveyCheck\Db\SurveyAclMapper;
use OCA\SurveyCheck\Db\SurveyMapper;
use OCA\SurveyCheck\Service\ErasureService;
use OCA\SurveyCheck\Exception\DomainException;
use OCA\SurveyCheck\Exception\ValidationException;
use OCA\SurveyCheck\Service\AclService;
use OCA\SurveyCheck\Service\AdminService;
use OCA\SurveyCheck\Service\EmbedService;
use OCA\SurveyCheck\Service\ExportService;
use OCA\SurveyCheck\Service\LicenseService;
use OCA\SurveyCheck\Service\OutcomeService;
use OCA\SurveyCheck\Service\ParticipationService;
use OCA\SurveyCheck\Service\ResultsService;
use OCA\SurveyCheck\Service\SurveyService;
use OCA\SurveyCheck\Service\VotingCodeService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Http\DataResponse;
use OCP\IGroupManager;
use OCP\IDBConnection;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use OCP\IUserSession;

/**
 * Survey API (spec §10.6). Every route: access door → survey ACL →
 * service. "not found" and "not yours" collapse into one NOT_FOUND
 * payload (api-security §1) — centrally in fail().
 */
class SurveyApiController extends Controller
{
	use ApiTrait;

	public function __construct(
		string $appName,
		IRequest $request,
		private readonly IUserSession $userSession,
		private readonly SurveyService $surveys,
		private readonly SurveyMapper $surveyMapper,
		private readonly ShareLinkMapper $links,
		private readonly InvitationMapper $invitations,
		private readonly SurveyAclMapper $aclMapper,
		private readonly QuestionMapper $questions,
		private readonly ErasureService $erasure,
		private readonly AclService $acl,
		private readonly \OCA\SurveyCheck\Service\CircleService $circles,
		private readonly ParticipationService $participation,
		private readonly VotingCodeService $codes,
		private readonly ResultsService $results,
		private readonly ExportService $exports,
		private readonly OutcomeService $outcomes,
		private readonly LicenseService $license,
		private readonly EmbedService $embeds,
		private readonly AdminService $admin,
		private readonly IURLGenerator $urlGenerator,
		private readonly \OCA\SurveyCheck\Service\TokenService $tokens,
		private readonly \OCP\Defaults $defaults,
		private readonly IDBConnection $db,
		private readonly ILockingProvider $lockProvider,
		private readonly \OCA\SurveyCheck\Service\TemplateService $templates,
		private readonly \OCA\SurveyCheck\Service\RoleService $roles,
		private readonly IGroupManager $groupManager,
	) {
		parent::__construct($appName, $request);
	}

	private function uid(): string
	{
		return $this->userSession->getUser()?->getUID() ?? '';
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

	#[NoAdminRequired]
	public function index(): DataResponse
	{
		$uid = $this->uid();
		$list = [];
		if ($uid === '' || !$this->roles->mayEnter($uid)) {
			return new DataResponse(['success' => true, 'surveys' => $list]);
		}
		$byId = [];
		foreach ($this->surveyMapper->listForOwner($uid) as $s) {
			$byId[(int)$s->getId()] = $s;
		}
		// Shared surveys must appear beside owned ones: ACL grants are the
		// collaboration contract, not a hidden second listing. Direct user and
		// group grants are indexed; effective level is re-evaluated before
		// serialization so stale/contradictory rows cannot widen visibility.
		$grants = $this->aclMapper->listForUser($uid);
		$user = $this->userSession->getUser();
		if ($user !== null) {
			$grants = array_merge($grants, $this->aclMapper->listForGroups(
				$this->groupManager->getUserGroupIds($user)));
		}
		// Circle grants cannot be indexed by membership because membership is
		// live. They are discovery candidates only; the per-circle check and the
		// final effective-level check keep dissolved/left circles inert.
		$checkedCircles = [];
		foreach ($this->aclMapper->listForType('circle') as $grant) {
			$circleId = (string)$grant->getGranteeId();
			if (!array_key_exists($circleId, $checkedCircles)) {
				$checkedCircles[$circleId] = $this->circles->isUserInCircle($uid, $circleId);
			}
			if ($checkedCircles[$circleId]) {
				$grants[] = $grant;
			}
		}
		foreach ($grants as $grant) {
			$surveyId = (int)$grant->getSurveyId();
			if (isset($byId[$surveyId])) {
				continue;
			}
			$s = $this->surveyMapper->find($surveyId);
			if ($s !== null && $this->acl->atLeast($s, $uid, 'viewer')) {
				$byId[$surveyId] = $s;
			}
		}
		$surveys = array_values($byId);
		usort($surveys, static function ($a, $b): int {
			return $b->getUpdatedAt() <=> $a->getUpdatedAt();
		});
		foreach ($surveys as $s) {
			$list[] = $this->surveyJson($s, $uid);
		}
		return new DataResponse(['success' => true, 'surveys' => $list]);
	}

	#[NoAdminRequired]
	public function templates(): DataResponse
	{
		return new DataResponse(['success' => true, 'templates' => $this->templates->catalog()]);
	}

	#[NoAdminRequired]
	public function create(): DataResponse
	{
		try {
			$templateKey = $this->strParam('template_key', '');
			$s = $this->surveys->create($this->uid(),
				$this->strParam('title'),
				$this->strParam('description', '') ?: null,
				$templateKey !== '' ? $templateKey : null);
			if ($templateKey !== '') {
				$s = $this->surveys->saveQuestions($s,
					$this->templates->defs($templateKey)['questions'], $this->uid());
			}
			return new DataResponse(['success' => true, 'survey' => $this->surveyJson($s, $this->uid())]);
		} catch (\Throwable $e) {
			return $this->fail($e);
		}
	}

	#[NoAdminRequired]
	public function show(int $id): DataResponse
	{
		try {
			$s = $this->surveys->findForUser($id, $this->uid(), 'viewer');
			return new DataResponse(['success' => true, 'survey' => $this->surveyJson($s, $this->uid(), true)]);
		} catch (\Throwable $e) {
			return $this->fail($e);
		}
	}

	#[NoAdminRequired]
	public function update(int $id): DataResponse
	{
		try {
			$s = $this->surveys->findForUser($id, $this->uid(), 'manager');
			$fields = [];
			$sentinel = new \stdClass();
			foreach (['title', 'description', 'tier', 'results_visibility',
				'allow_change', 'one_response', 'opens_at', 'closes_at',
				'scheduled_send_at', 'quorum_count', 'quorum_pct', 'theme_id',
				'thank_you_text', 'redirect_url', 'send_copy', 'ai_allowed',
				'widen_ack', 'settings_json', 'template_key'] as $k) {
				$v = $this->request->getParam($k, $sentinel);
				if ($v !== $sentinel) {
					// explicit null must survive — clearing a field is a
					// legitimate update the !==null check would silently drop
					$fields[$k] = $v;
				}
			}
			$s = $this->surveys->update($s, $fields, $this->uid());
			return new DataResponse(['success' => true, 'survey' => $this->surveyJson($s, $this->uid())]);
		} catch (\Throwable $e) {
			return $this->fail($e);
		}
	}

	#[NoAdminRequired]
	public function destroy(int $id): DataResponse
	{
		try {
			$s = $this->surveys->findForUser($id, $this->uid(), 'owner');
			$this->erasure->eraseSurvey($s, $this->uid());
			return new DataResponse(['success' => true]);
		} catch (\Throwable $e) {
			return $this->fail($e);
		}
	}

	#[NoAdminRequired]
	public function publish(int $id): DataResponse
	{
		try {
			$s = $this->surveys->findForUser($id, $this->uid(), 'manager');
			$this->surveys->publish($s, $this->uid());
			return new DataResponse(['success' => true, 'status' => 'open']);
		} catch (\Throwable $e) {
			return $this->fail($e);
		}
	}

	#[NoAdminRequired]
	public function close(int $id): DataResponse
	{
		try {
			$s = $this->surveys->findForUser($id, $this->uid(), 'manager');
			$this->surveys->close($s, $this->uid());
			return new DataResponse(['success' => true, 'status' => 'closed']);
		} catch (\Throwable $e) {
			return $this->fail($e);
		}
	}

	#[NoAdminRequired]
	public function reopen(int $id): DataResponse
	{
		try {
			$s = $this->surveys->findForUser($id, $this->uid(), 'manager');
			$this->surveys->reopen($s, $this->uid());
			return new DataResponse(['success' => true, 'status' => 'open']);
		} catch (\Throwable $e) {
			return $this->fail($e);
		}
	}

	#[NoAdminRequired]
	public function archive(int $id): DataResponse
	{
		try {
			$s = $this->surveys->findForUser($id, $this->uid(), 'manager');
			$this->surveys->archive($s, $this->uid());
			return new DataResponse(['success' => true, 'status' => 'archived']);
		} catch (\Throwable $e) {
			return $this->fail($e);
		}
	}

	#[NoAdminRequired]
	public function duplicate(int $id): DataResponse
	{
		try {
			$s = $this->surveys->findForUser($id, $this->uid(), 'viewer');
			$clone = $this->surveys->duplicate($s, $this->uid());
			return new DataResponse(['success' => true, 'survey' => $this->surveyJson($clone, $this->uid())]);
		} catch (\Throwable $e) {
			return $this->fail($e);
		}
	}

	#[NoAdminRequired]
	public function saveQuestions(int $id): DataResponse
	{
		try {
			$s = $this->surveys->findForUser($id, $this->uid(), 'manager');
			$defs = $this->request->getParam('questions', []);
			$s = $this->surveys->saveQuestions($s, is_array($defs) ? $defs : [], $this->uid());
			return new DataResponse(['success' => true, 'survey_id' => (int)$s->getId()]);
		} catch (\Throwable $e) {
			return $this->fail($e);
		}
	}

	#[NoAdminRequired]
	public function shareLinks(int $id): DataResponse
	{
		try {
			$s = $this->surveys->findForUser($id, $this->uid(), 'manager');
			$out = [];
			foreach ($this->links->listForSurvey((int)$s->getId()) as $link) {
				$out[] = [
					'id' => (int)$link->getId(),
					'label' => $link->getLabel(),
					'purpose' => $link->getPurpose(),
					'kiosk' => $link->getKiosk() === 1,
					'allowed_domains' => $link->getAllowedDomains() !== null
						? json_decode((string)$link->getAllowedDomains(), true) : [],
					'expires_at' => $link->getExpiresAt()?->format('c'),
					'revoked' => $link->getRevokedAt() !== null,
					'created_at' => $link->getCreatedAt()->format('c'),
				];
			}
			return new DataResponse(['success' => true, 'links' => $out]);
		} catch (\Throwable $e) {
			return $this->fail($e);
		}
	}

	#[NoAdminRequired]
	public function createShareLink(int $id): DataResponse
	{
		try {
			$s = $this->surveys->findForUser($id, $this->uid(), 'manager');
			$domains = [];
			$raw = $this->request->getParam('allowed_domains', []);
			if (is_array($raw) && $raw !== []) {
				try {
					$domains = $this->embeds->normalizeDomains($raw);
				} catch (\InvalidArgumentException) {
					throw ValidationException::field('allowed_domains', 'invalid_domain');
				}
				if (!$this->license->allows(LicenseService::CAP_EMBEDS)) {
					throw new DomainException('license_required', 'Embeds require a SurveyCheck license.', 403);
				}
			}
			$expires = null;
			$expStr = $this->strParam('expires_at', '');
			if ($expStr !== '') {
				$expires = new \DateTime($expStr, new \DateTimeZone('UTC'));
			}
			// The cap is instance-wide, so a per-survey row lock is not enough:
			// serialize the check with the insert. Without this, N parallel
			// creates all see "0 live links" and overshoot the cap (proven
			// under 5-way concurrency). Bounded wait, then an honest 503.
			$lock = 'svc.link-cap';
			$acquired = false;
			for ($i = 0; $i < 40 && !$acquired; $i++) {
				try {
					$this->lockProvider->acquireLock($lock, ILockingProvider::LOCK_EXCLUSIVE, 'share link cap');
					$acquired = true;
				} catch (LockedException) {
					usleep(25000);
				}
			}
			if (!$acquired) {
				throw new DomainException('busy', 'Another share link is being created — try again in a moment.', 503);
			}
			try {
				if ($this->license->atLinkCap()) {
					throw new DomainException('license_required', 'Free tier allows one concurrent share link — upgrade for more.', 403);
				}
				// One transaction: a failing audit append must never leave a
				// created link behind an error response.
				$this->db->beginTransaction();
				try {
					$link = $this->participation->createShareLink(
						$s, $this->strParam('label', '') ?: null, $expires, $domains,
						$this->boolParam('kiosk'), $this->uid());
					$this->db->commit();
				} catch (\Throwable $e) {
					$this->db->rollBack();
					throw $e;
				}
			} finally {
				$this->lockProvider->releaseLock($lock, ILockingProvider::LOCK_EXCLUSIVE);
			}
			// The raw token is returned exactly once — it is never stored
			// readable and never appears in list endpoints.
			return new DataResponse(['success' => true, 'link_id' => $link['id'],
				'url' => $this->urlGenerator->getAbsoluteURL('/apps/surveycheck/s/' . $link['token'])]);
		} catch (\Throwable $e) {
			return $this->fail($e);
		}
	}

	#[NoAdminRequired]
	public function revokeShareLink(int $id, int $linkId): DataResponse
	{
		try {
			$s = $this->surveys->findForUser($id, $this->uid(), 'manager');
			// Revocation is the emergency brake for a leaked public URL. It must
			// stay available even when the paid QR/embed feature set is not.
			$link = $this->links->find($linkId);
			if ($link === null || $link->getSurveyId() !== (int)$s->getId()) {
				throw ValidationException::notFound();
			}
			$this->links->revoke($linkId, new \DateTime('now', new \DateTimeZone('UTC')));
			return new DataResponse(['success' => true]);
		} catch (\Throwable $e) {
			return $this->fail($e);
		}
	}

	/**
	 * QR poster (US-066). The client POSTs the link URL it received at
	 * creation — tokens are hash-only at rest, so the URL can never be
	 * rebuilt server-side. We prove the posted URL IS this link by
	 * hashing its last path segment against the stored token_hash.
	 */
	#[NoAdminRequired]
	public function shareLinkQr(int $id, int $linkId): DataResponse|DataDownloadResponse
	{
		try {
			$s = $this->surveys->findForUser($id, $this->uid(), 'manager');
			$link = $this->links->find($linkId);
			if ($link === null || $link->getSurveyId() !== (int)$s->getId()
				|| $link->getRevokedAt() !== null) {
				throw ValidationException::notFound();
			}
			$url = trim($this->strParam('url'));
			$path = (string)(parse_url($url, PHP_URL_PATH) ?? '');
			$seg = basename(rtrim($path, '/'));
			$host = (string)(parse_url($url, PHP_URL_HOST) ?? '');
			$own = (string)(parse_url($this->urlGenerator->getAbsoluteURL('/'), PHP_URL_HOST) ?? '');
			if ($url === '' || $seg === '' || $host !== $own
				|| !hash_equals((string)$link->getTokenHash(), $this->tokens->hash($seg))) {
				throw ValidationException::field('url', 'url_invalid');
			}
			return new DataDownloadResponse(
				$this->exports->qrPoster($url, $this->defaults->getName(), $s),
				'surveycheck-' . $id . '-poster.svg', 'image/svg+xml');
		} catch (\Throwable $e) {
			return $this->fail($e);
		}
	}

	#[NoAdminRequired]
	public function createAssignments(int $id): DataResponse
	{
		try {
			$s = $this->surveys->findForUser($id, $this->uid(), 'manager');
			if ($this->strParam('wave', 'full') === 'pilot'
				&& !$this->license->allows(LicenseService::CAP_PILOT_SENDOUT)) {
				throw new DomainException('license_required', 'Pilot sendouts require a SurveyCheck license.', 403);
			}
			$targets = $this->request->getParam('targets', []);
			$due = null;
			if ($this->strParam('due_at', '') !== '') {
				$due = new \DateTime($this->strParam('due_at'), new \DateTimeZone('UTC'));
			}
			$result = $this->participation->createAssignments(
				$s, is_array($targets) ? $targets : [], $due,
				$this->strParam('wave', 'full'), $this->uid());
			return new DataResponse(['success' => true] + $result);
		} catch (\Throwable $e) {
			return $this->fail($e);
		}
	}

	#[NoAdminRequired]
	public function createInvitations(int $id): DataResponse
	{
		try {
			$s = $this->surveys->findForUser($id, $this->uid(), 'manager');
			if (!$this->license->allows(LicenseService::CAP_EXTERNAL_INVITES)) {
				throw new DomainException('license_required', 'External invitations require a SurveyCheck license.', 403);
			}
			if ($this->license->atExternalCap()) {
				throw new DomainException('quota_exceeded', 'Free-tier external response cap reached for this month.', 429);
			}
			if ($this->strParam('wave', 'full') === 'pilot'
				&& !$this->license->allows(LicenseService::CAP_PILOT_SENDOUT)) {
				throw new DomainException('license_required', 'Pilot sendouts require a SurveyCheck license.', 403);
			}
			$recipients = $this->request->getParam('recipients', []);
			$sendAfter = null;
			if ($this->strParam('send_after', '') !== '') {
				if (!$this->license->allows(LicenseService::CAP_SCHEDULED_SENDOUT)) {
					throw new DomainException('license_required', 'Scheduled sendouts require a license.', 403);
				}
				$sendAfter = new \DateTime($this->strParam('send_after'), new \DateTimeZone('UTC'));
			}
			$result = $this->participation->createInvitations(
				$s, is_array($recipients) ? $recipients : [], $sendAfter,
				$this->strParam('wave', 'full'), $this->uid(),
				$this->urlGenerator->getAbsoluteURL('/apps/surveycheck'),
				$this->request->getParam('send') === true);
			unset($result['links']); // tokens never return to the listing
			return new DataResponse(['success' => true] + $result);
		} catch (\Throwable $e) {
			return $this->fail($e);
		}
	}

	#[NoAdminRequired]
	public function listInvitations(int $id): DataResponse
	{
		try {
			$s = $this->surveys->findForUser($id, $this->uid(), 'manager');
			$out = [];
			foreach ($this->invitations->listForSurvey((int)$s->getId()) as $inv) {
				$out[] = self::invitationRow($s, $inv);
			}
			return new DataResponse(['success' => true, 'invitations' => $out]);
		} catch (\Throwable $e) {
			return $this->fail($e);
		}
	}

	/**
	 * Manager-facing invitation row. Anonymous-tier answer/decline states are
	 * deliberately indistinguishable from a delivered invitation: the owner may
	 * manage transport, but must never learn WHICH external respondent answered
	 * (NN-01). Aggregate turnout remains available through participationMatrix.
	 *
	 * @return array<string,mixed>
	 */
	private static function invitationRow(\OCA\SurveyCheck\Db\Survey $survey, \OCA\SurveyCheck\Db\Invitation $inv): array
	{
		$status = $inv->getStatus();
		$answeredAt = $inv->getAnsweredAt()?->format('c');
		if ($survey->getTier() === 'anonymous' && in_array($status, ['answered', 'declined'], true)) {
			$status = 'sent';
			$answeredAt = null;
		}
		return [
			'id' => (int)$inv->getId(), 'email' => $inv->getEmail(),
			'status' => $status, 'wave' => $inv->getWave(),
			'sent_at' => $inv->getSentAt()?->format('c'),
			'answered_at' => $answeredAt,
		];
	}

	#[NoAdminRequired]
	public function mintVoteCodes(int $id): DataResponse
	{
		try {
			$s = $this->surveys->findForUser($id, $this->uid(), 'manager');
			$count = $this->intParam('count', 0);
			if ($count === null || $count < 1 || $count > 10_000) {
				throw ValidationException::field('count', 'invalid_count');
			}
			$batchId = bin2hex(random_bytes(13));
			$codes = $this->codes->mintBatch((int)$s->getId(), $count, $batchId);
			return new DataResponse(['success' => true, 'codes' => $codes, 'batch_id' => $batchId]);
		} catch (\Throwable $e) {
			return $this->fail($e);
		}
	}

	#[NoAdminRequired]
	public function revokeVoteCodeBatch(int $id, string $batchId): DataResponse
	{
		try {
			$s = $this->surveys->findForUser($id, $this->uid(), 'manager');
			$n = $this->codes->revokeBatch((int)$s->getId(), $batchId);
			return new DataResponse(['success' => true, 'revoked' => $n]);
		} catch (\Throwable $e) {
			return $this->fail($e);
		}
	}

	#[NoAdminRequired]
	public function participation(int $id): DataResponse
	{
		try {
			$s = $this->surveys->findForUser($id, $this->uid(), 'manager');
			return new DataResponse(['success' => true,
				'matrix' => $this->results->participationMatrix($s),
				'turnout' => $this->results->turnout($s)]);
		} catch (\Throwable $e) {
			return $this->fail($e);
		}
	}

	#[NoAdminRequired]
	public function results(int $id): DataResponse
	{
		try {
			// Uniform-404 ladder: app-access door → owner/manager/ACL level
			// OR an actual answered participation (participants visibility)
			// OR instance visibility — all inside mayViewResults.
			$s = $this->surveys->findVisible($id, $this->uid());
			if (!$this->results->mayViewResults($s, $this->uid())) {
				throw ValidationException::notFound();
			}
			$sliceQ = $this->request->getParam('slice_q');
			$sliceO = $this->request->getParam('slice_o');
			$results = ($sliceQ !== null && $sliceO !== null)
				? $this->results->slicedResultsFor($s, (int)$sliceQ, (string)$sliceO)
				: $this->results->resultsFor($s);
			$outcomes = [];
			foreach ($this->outcomes->timeline($s) as $outcome) {
				$outcomes[] = [
					'id' => (int)$outcome->getId(),
					'body' => $outcome->getBody(),
					'published_at' => $outcome->getPublishedAt()?->format('c'),
				];
			}
			return new DataResponse(['success' => true,
				'results' => $results,
				'outcomes' => $outcomes,
				'trend' => $this->results->trendFor($s)]);
		} catch (\Throwable $e) {
			return $this->fail($e);
		}
	}

	/**
	 * US-045 cross-survey aggregates — manager-level, ≤10 surveys per call.
	 */
	#[NoAdminRequired]
	public function aggregate(): DataResponse
	{
		try {
			$ids = array_filter(array_map('intval',
				explode(',', (string)$this->request->getParam('ids', ''))));
			if (count($ids) < 2 || count($ids) > 10) {
				throw ValidationException::field('ids', 'pick_2_to_10_surveys');
			}
			$surveys = [];
			foreach (array_unique($ids) as $sid) {
				$s = $this->surveys->findForUser($sid, $this->uid(), 'manager');
				if (!$this->results->mayViewResults($s, $this->uid())) {
					throw ValidationException::notFound();
				}
				$surveys[] = $s;
			}
			return new DataResponse(['success' => true,
				'aggregate' => $this->results->crossAggregate($surveys)]);
		} catch (\Throwable $e) {
			return $this->fail($e);
		}
	}

	#[NoAdminRequired]
	public function pool(int $id): DataResponse
	{
		try {
			$s = $this->surveys->findForUser($id, $this->uid(), 'manager');
			return new DataResponse(['success' => true,
				'pool' => $this->results->poolSummary($s)]);
		} catch (\Throwable $e) {
			return $this->fail($e);
		}
	}

	#[NoAdminRequired]
	public function export(int $id, string $format): DataResponse|DataDownloadResponse
	{
		try {
			$s = $this->surveys->findForUser($id, $this->uid(), 'analyst');
			if ($format === 'pdf'
				&& !$this->license->allows(LicenseService::CAP_REPORTS)) {
				throw new DomainException('license_required',
					'Board reports require a SurveyCheck license.', 403);
			}
			return match ($format) {
				'csv' => new DataDownloadResponse(
					$this->exports->resultsCsv($s, $this->uid()),
					'surveycheck-' . $id . '.csv', 'text/csv'),
				'ods' => new DataDownloadResponse(
					$this->exports->resultsOds($s, $this->uid()),
					'surveycheck-' . $id . '.ods',
					'application/vnd.oasis.opendocument.spreadsheet'),
				'pdf' => new DataDownloadResponse(
					$this->exports->boardReportPdf($s, $this->uid()),
					'surveycheck-' . $id . '-report.pdf', 'application/pdf'),
				default => throw ValidationException::notFound(),
			};
		} catch (\Throwable $e) {
			return $this->fail($e);
		}
	}

	#[NoAdminRequired]
	public function saveAcl(int $id): DataResponse
	{
		try {
			$s = $this->surveys->findForUser($id, $this->uid(), 'owner');
			if (!$this->license->allows(LicenseService::CAP_COLLABORATION)) {
				throw new DomainException('license_required', 'Per-survey collaboration requires a SurveyCheck license.', 403);
			}
			$grants = $this->request->getParam('grants', []);
			$this->acl->replaceAcl((int)$s->getId(), is_array($grants) ? $grants : [], $this->uid());
			return new DataResponse(['success' => true]);
		} catch (\Throwable $e) {
			return $this->fail($e);
		}
	}

	#[NoAdminRequired]
	public function listAcl(int $id): DataResponse
	{
		try {
			$s = $this->surveys->findForUser($id, $this->uid(), 'owner');
			if (!$this->license->allows(LicenseService::CAP_COLLABORATION)) {
				throw new DomainException('license_required', 'Per-survey collaboration requires a SurveyCheck license.', 403);
			}
			$out = [];
			foreach ($this->aclMapper->listForSurvey((int)$s->getId()) as $g) {
				$out[] = ['type' => $g->getGranteeType(), 'id' => $g->getGranteeId(), 'level' => $g->getLevel()];
			}
			return new DataResponse(['success' => true, 'grants' => $out]);
		} catch (\Throwable $e) {
			return $this->fail($e);
		}
	}

	#[NoAdminRequired]
	public function publishOutcome(int $id): DataResponse
	{
		try {
			$s = $this->surveys->findForUser($id, $this->uid(), 'manager');
			$outcome = $this->outcomes->publish($s, $this->strParam('body'), $this->uid());
			return new DataResponse(['success' => true, 'id' => (int)$outcome->getId()]);
		} catch (\Throwable $e) {
			return $this->fail($e);
		}
	}

	/** @return array<string,mixed> */
	private function surveyJson(\OCA\SurveyCheck\Db\Survey $s, string $uid, bool $withAcl = false): array
	{
		$out = [
			'id' => (int)$s->getId(),
			'title' => $s->getTitle(),
			'description' => $s->getDescription(),
			'status' => $s->getStatus(),
			'tier' => $s->getTier(),
			'results_visibility' => $s->getResultsVisibility(),
			'allow_change' => $s->getAllowChange() === 1,
			'one_response' => $s->getOneResponse() === 1,
			'response_count' => $s->getResponseCount(),
			'my_level' => $this->acl->levelFor($s, $uid),
			'owner' => $s->getOwnerUid(),
			'opens_at' => $s->getOpensAt()?->format('c'),
			'closes_at' => $s->getClosesAt()?->format('c'),
			'scheduled_send_at' => $s->getScheduledSendAt()?->format('c'),
			'quorum_count' => $s->getQuorumCount(),
			'quorum_pct' => $s->getQuorumPct(),
			'parent_survey_id' => $s->getParentSurveyId(),
			'theme_id' => $s->getThemeId(),
			'thank_you_text' => $s->getThankYouText(),
			'redirect_url' => $s->getRedirectUrl(),
			'send_copy' => $s->getSendCopy() === 1,
			'ai_allowed' => $s->getAiAllowed() === 1,
			'template_key' => $s->getTemplateKey(),
			'settings_json' => json_decode((string)$s->getSettingsJson(), true),
			'updated_at' => $s->getUpdatedAt()?->format('c'),
		];
		if ($withAcl) {
			$out['questions'] = [];
			foreach ($this->questions->listForSurvey((int)$s->getId()) as $q) {
				$out['questions'][] = [
					'id' => (int)$q->getId(), 'ord' => $q->getOrd(),
					'section' => $q->getSection(), 'section_title' => $q->getSectionTitle(),
					'type' => $q->getType(), 'title' => $q->getTitle(),
					'help' => $q->getHelpText(), 'required' => $q->getRequired() === 1,
				'demographic' => $q->getDemographic() === 1,
					'payload' => json_decode((string)$q->getPayloadJson(), true) ?: [],
				];
			}
		}
		return $out;
	}
}
