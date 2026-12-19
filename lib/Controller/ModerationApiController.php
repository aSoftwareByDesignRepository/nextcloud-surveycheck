<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\Controller;

use OCA\SurveyCheck\Db\QuestionMapper;
use OCA\SurveyCheck\Db\SvcOption;
use OCA\SurveyCheck\Db\SvcOptionMapper;
use OCA\SurveyCheck\Exception\DomainException;
use OCA\SurveyCheck\Exception\ValidationException;
use OCA\SurveyCheck\Service\OptionService;
use OCA\SurveyCheck\Service\SurveyService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * Suggestion moderation queue (spec §8). Ownership of an option is
 * proven via its question → survey join; every action is a single
 * state transition through OptionService::moderate.
 */
class ModerationApiController extends Controller
{
	use ApiTrait;

	public function __construct(
		string $appName,
		IRequest $request,
		private readonly IUserSession $userSession,
		private readonly SurveyService $surveys,
		private readonly OptionService $options,
		private readonly SvcOptionMapper $optionMapper,
		private readonly QuestionMapper $questions,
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

	#[NoAdminRequired]
	public function queue(int $id): DataResponse
	{
		try {
			$s = $this->surveys->findForUser($id, $this->uid(), 'moderator');
			$questionTitles = [];
			foreach ($this->questions->listForSurvey((int)$s->getId()) as $q) {
				$questionTitles[(int)$q->getId()] = (string)$q->getTitle();
			}
			$queue = [];
			foreach ($this->optionMapper->listPendingForSurvey((int)$s->getId()) as $o) {
				$queue[] = [
					'id' => (int)$o->getId(), 'question_id' => $o->getQuestionId(),
					'question' => $questionTitles[(int)$o->getQuestionId()] ?? '',
					'text' => $o->getText(), 'status' => $o->getStatus(),
					'pinned' => $o->getPinned() === 1,
					'suggested_at' => $o->getCreatedAt()->format('c'),
				];
			}
			$approved = [];
			foreach ($this->optionMapper->listApprovedForSurvey((int)$s->getId()) as $o) {
				$approved[] = [
					'id' => (int)$o->getId(), 'question_id' => $o->getQuestionId(),
					'text' => $o->getText(),
				];
			}
			return new DataResponse(['success' => true, 'queue' => $queue, 'approved' => $approved]);
		} catch (\Throwable $e) {
			return $this->fail($e);
		}
	}

	/**
	 * POST {action: approve|reject|merge, merge_target?: int}
	 */
	#[NoAdminRequired]
	public function act(int $id, int $optionId): DataResponse
	{
		try {
			$s = $this->surveys->findForUser($id, $this->uid(), 'moderator');
			$action = $this->strParam('action');
			if (!in_array($action, ['approve', 'reject', 'merge'], true)) {
				throw ValidationException::field('action', 'action_invalid');
			}
			$option = $this->ownedOption($optionId, (int)$s->getId());
			$mergeTarget = null;
			if ($action === 'merge') {
				$mergeTarget = $this->intParam('merge_target');
				if ($mergeTarget === null || $mergeTarget === $optionId) {
					throw ValidationException::field('merge_target', 'required');
				}
				// Prove the target belongs to the same survey.
				$this->ownedOption($mergeTarget, (int)$s->getId());
			}
			$this->options->moderate($option, $action, $mergeTarget, $this->uid());
			return new DataResponse(['success' => true]);
		} catch (\Throwable $e) {
			return $this->fail($e);
		}
	}

	/**
	 * Option → question → survey join: the option only "exists" if its
	 * question belongs to the resolved survey (uniform-404 otherwise).
	 */
	private function ownedOption(int $optionId, int $surveyId): SvcOption
	{
		$o = $this->optionMapper->find($optionId);
		if ($o === null) {
			throw ValidationException::notFound();
		}
		$q = $this->questions->find($o->getQuestionId());
		if ($q === null || $q->getSurveyId() !== $surveyId) {
			throw ValidationException::notFound();
		}
		return $o;
	}
}
