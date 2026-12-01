<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\Controller;

use OCA\SurveyCheck\Exception\DomainException;
use OCA\SurveyCheck\Exception\ValidationException;
use OCA\SurveyCheck\Service\ReminderService;
use OCA\SurveyCheck\Service\SurveyService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * US-042 one-click reminders. POST-only (never a GET mutation — the
 * mail outbox is a side effect). Manager ACL is enforced server-side
 * through SurveyService::findForUser; missing/unowned surveys collapse
 * to uniform-404.
 *
 * Recipients are computed inside ReminderService::runManualForSurvey —
 * pending assignment rows and sent-but-unanswered invitations only;
 * the endpoint itself carries no recipient input, so a caller cannot
 * aim reminders at arbitrary users.
 */
class ReminderApiController extends Controller
{
	use ApiTrait;

	public function __construct(
		string $appName,
		IRequest $request,
		private readonly IUserSession $userSession,
		private readonly SurveyService $surveys,
		private readonly ReminderService $reminders,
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
				'message' => $e->getErrorCode() === 'not_found' ? 'Not found.' : $e->getMessage(),
				'fields' => $e->getFields()],
				$e->getErrorCode() === 'not_found' ? Http::STATUS_NOT_FOUND : Http::STATUS_BAD_REQUEST);
		}
		if ($e instanceof DomainException) {
			return new DataResponse(['success' => false, 'error' => $e->errorCode,
				'message' => $e->getMessage(), 'fields' => []], $e->httpStatus);
		}
		throw $e;
	}

	#[NoAdminRequired]
	public function send(int $id): DataResponse
	{
		try {
			$survey = $this->surveys->findForUser($id, $this->uid(), 'manager');
			if ($survey->getStatus() !== 'open') {
				// Reminding for a draft/closed/archived survey nags people
				// who cannot respond — refuse honestly, never silently.
				throw new DomainException('survey_not_open', 'Reminders can only be sent while the survey is open.', 409);
			}
			$result = $this->reminders->runManualForSurvey(
				$survey, $this->uid(), new \DateTime('now', new \DateTimeZone('UTC')));
			return new DataResponse(['success' => true] + $result);
		} catch (\Throwable $e) {
			return $this->fail($e);
		}
	}
}
