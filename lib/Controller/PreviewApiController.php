<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\Controller;

use OCA\SurveyCheck\Db\QuestionMapper;
use OCA\SurveyCheck\Db\SvcOptionMapper;
use OCA\SurveyCheck\Exception\DomainException;
use OCA\SurveyCheck\Exception\ValidationException;
use OCA\SurveyCheck\Service\ConfigService;
use OCA\SurveyCheck\Service\SurveyService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * US-006 respondent-mode preview. READ-ONLY: this endpoint never creates
 * a participation, never persists a draft, never submits anything — it
 * renders the same question definitions + approved option pool a real
 * respondent ballot is built from, so the preview is the real skin by
 * construction, not a mockup (AC-1).
 *
 * Modes: internal (in-app chrome), invited (guest invitation page),
 * open (open-link guest page). Instance toggles decide availability;
 * an unavailable mode is still returned but flagged `available: false`
 * so the UI can label it instead of silently omitting it (AC-2).
 *
 * Manager-level ACL, uniform-404 — the preview leaks the full question
 * text of a draft, so it sits behind the same gate as the editor.
 */
class PreviewApiController extends Controller
{
	use ApiTrait;

	private const MODES = ['internal', 'invited', 'open'];

	public function __construct(
		string $appName,
		IRequest $request,
		private readonly IUserSession $userSession,
		private readonly SurveyService $surveys,
		private readonly QuestionMapper $questions,
		private readonly SvcOptionMapper $optionMapper,
		private readonly ConfigService $config,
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

	/** @return array<string,bool> mode → available on this instance */
	private function modeAvailability(): array
	{
		return [
			// Internal answering is the in-app spine — always renderable.
			'internal' => true,
			'invited' => $this->config->getBool('external_invites'),
			'open' => $this->config->getBool('public_links'),
		];
	}

	#[NoAdminRequired]
	public function show(int $id): DataResponse
	{
		try {
			$survey = $this->surveys->findForUser($id, $this->uid(), 'manager');
			$mode = $this->strParam('mode', 'internal');
			if (!in_array($mode, self::MODES, true)) {
				throw ValidationException::field('mode', 'mode_invalid');
			}

			$questionDefs = [];
			foreach ($this->questions->listForSurvey((int)$survey->getId()) as $q) {
				$def = [
					'id' => (int)$q->getId(), 'ord' => $q->getOrd(),
					'section' => $q->getSection(),
					'section_title' => $q->getSectionTitle(),
					'type' => $q->getType(), 'title' => $q->getTitle(),
					'help' => $q->getHelpText(), 'required' => $q->getRequired() === 1,
					'payload' => json_decode((string)$q->getPayloadJson(), true) ?: [],
				];
				if (in_array($q->getType(), ['suggest_choice', 'suggest_schedule'], true)) {
					// The ballot pool as respondents see it today: approved
					// options only — pending/withdrawn/removed never render.
					$pool = [];
					foreach ($this->optionMapper->listApproved((int)$q->getId()) as $o) {
						$pool[] = [
							'id' => (int)$o->getId(), 'text' => $o->getText(),
							'date_value' => $o->getDateValue()?->format('Y-m-d'),
							'pinned' => $o->getPinned() === 1,
							'source' => $o->getSource(),
						];
					}
					$def['approved_options'] = $pool;
				}
				$questionDefs[] = $def;
			}

			$availability = $this->modeAvailability();
			return new DataResponse(['success' => true, 'preview' => [
				'read_only' => true,
				'mode' => $mode,
				'available' => $availability[$mode],
				'modes' => $availability,
				'chrome' => $mode === 'internal' ? 'app' : 'guest',
				'survey' => [
					'id' => (int)$survey->getId(), 'title' => $survey->getTitle(),
					'description' => $survey->getDescription(),
					'status' => $survey->getStatus(),
					'tier' => $survey->getTier(),
					'allow_change' => $survey->getAllowChange() === 1,
					'thank_you_text' => $survey->getThankYouText(),
					'theme_id' => $survey->getThemeId(),
				],
				'questions' => $questionDefs,
			]]);
		} catch (\Throwable $e) {
			return $this->fail($e);
		}
	}
}
