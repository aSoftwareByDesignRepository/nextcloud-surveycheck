<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\Controller;

use OCA\SurveyCheck\Db\TriggerMapper;
use OCA\SurveyCheck\Exception\DomainException;
use OCA\SurveyCheck\Exception\ValidationException;
use OCA\SurveyCheck\Integration\TicketCheck\TicketCheckContract;
use OCA\SurveyCheck\Service\LicenseService;
use OCA\SurveyCheck\Service\SurveyService;
use OCA\SurveyCheck\Service\TriggerService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\App\IAppManager;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * Trigger routes — licensed feature. Creation binds a survey + a
 * sibling-app event source + a resolver; dry-run previews the resolved
 * audience without persisting.
 */
class TriggerApiController extends Controller
{
	use ApiTrait;

	public function __construct(
		string $appName,
		IRequest $request,
		private readonly IUserSession $userSession,
		private readonly TriggerService $triggers,
		private readonly TriggerMapper $triggerMapper,
		private readonly SurveyService $surveys,
		private readonly LicenseService $license,
		private readonly IAppManager $appManager,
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
			return new DataResponse(['success' => false, 'error' => $e->getErrorCode(),
				'message' => 'Not found.', 'fields' => $e->getFields()],
				$e->getErrorCode() === 'not_found' ? Http::STATUS_NOT_FOUND : Http::STATUS_BAD_REQUEST);
		}
		if ($e instanceof DomainException) {
			return new DataResponse(['success' => false, 'error' => $e->errorCode,
				'message' => $e->getMessage(), 'fields' => []], $e->httpStatus);
		}
		throw $e;
	}

	private function sourceAvailable(string $appId): bool
	{
		try {
			return $this->appManager->isEnabledForAnyone($appId);
		} catch (\Throwable) {
			return false;
		}
	}

	#[NoAdminRequired]
	public function index(): DataResponse
	{
		try {
			$surveyId = $this->intParam('survey_id');
			if ($surveyId === null) {
				throw ValidationException::field('survey_id', 'required');
			}
			$this->surveys->findForUser($surveyId, $this->uid(), 'manager');
			$out = [];
			foreach ($this->triggerMapper->listForSurvey($surveyId) as $t) {
				$out[] = [
					'id' => (int)$t->getId(),
					'source' => $t->getSourceApp() . ':' . $t->getSourceEvent(),
					'source_available' => $this->sourceAvailable($t->getSourceApp()),
					'resolver' => $t->getResolver(),
					'status' => $t->getStatus(),
					'config' => json_decode((string)$t->getConfigJson(), true) ?: [],
					'last_fired' => $t->getLastFiredAt()?->format('c'),
				];
			}
			return new DataResponse(['success' => true, 'triggers' => $out, 'integrations' => [
				'ticketcheck_csat' => [
					'source_app' => TicketCheckContract::APP_ID,
					'source_event' => TicketCheckContract::EVENT_TICKET_RESOLVED,
					'resolver' => TicketCheckContract::RESOLVER_CSAT,
					'available' => $this->sourceAvailable(TicketCheckContract::APP_ID),
				],
			]]);
		} catch (\Throwable $e) {
			return $this->fail($e);
		}
	}

	#[NoAdminRequired]
	public function create(): DataResponse
	{
		try {
			if (!$this->license->allows(LicenseService::CAP_TRIGGERS)) {
				throw new DomainException('license_required',
					'Automation triggers require a SurveyCheck license.', 403);
			}
			$surveyId = $this->intParam('survey_id');
			if ($surveyId === null) {
				throw ValidationException::field('survey_id', 'required');
			}
			$s = $this->surveys->findForUser($surveyId, $this->uid(), 'manager');
			$config = $this->request->getParam('config', []);
			$t = $this->triggers->create($s,
				$this->strParam('source_app'), $this->strParam('source_event'),
				$this->strParam('resolver'),
				is_array($config) ? $config : [], $this->uid());
			return new DataResponse(['success' => true, 'id' => (int)$t->getId()]);
		} catch (\Throwable $e) {
			return $this->fail($e);
		}
	}

	#[NoAdminRequired]
	public function destroy(int $id): DataResponse
	{
		try {
			$t = $this->triggerMapper->find($id);
			if ($t === null) {
				throw ValidationException::notFound();
			}
			$this->surveys->findForUser($t->getSurveyId(), $this->uid(), 'manager');
			$this->triggers->disable($t, $this->uid());
			return new DataResponse(['success' => true]);
		} catch (\Throwable $e) {
			return $this->fail($e);
		}
	}

	#[NoAdminRequired]
	public function dryRun(): DataResponse
	{
		try {
			$resolver = $this->strParam('resolver');
			if ($resolver === '') {
				throw ValidationException::field('resolver', 'required');
			}
			$config = $this->request->getParam('config', []);
			$sample = $this->request->getParam('sample_payload', []);
			return new DataResponse(['success' => true,
				'preview' => $this->triggers->dryRun($resolver,
					is_array($config) ? $config : [],
					is_array($sample) ? $sample : [])]);
		} catch (\Throwable $e) {
			return $this->fail($e);
		}
	}
}
