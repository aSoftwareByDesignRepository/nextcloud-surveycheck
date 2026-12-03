<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\Controller;

use OCA\SurveyCheck\Db\ParticipationMapper;
use OCA\SurveyCheck\Db\QuestionMapper;
use OCA\SurveyCheck\Db\SvcOption;
use OCA\SurveyCheck\Db\SvcOptionMapper;
use OCA\SurveyCheck\Db\Survey;
use OCA\SurveyCheck\Exception\DomainException;
use OCA\SurveyCheck\Exception\ValidationException;
use OCA\SurveyCheck\Service\OptionService;
use OCA\SurveyCheck\Service\ParticipationService;
use OCA\SurveyCheck\Service\RoleService;
use OCA\SurveyCheck\Service\SurveyService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * US-027 owner edit/withdraw of own suggestions. Ownership is proven
 * through the participation row the suggestion is attributed to —
 * never through client claims. Anonymous-tier suggestions carry
 * proposed_by_part = NULL by schema (NN-13), so ownership is structurally
 * unprovable there and every probe collapses to the same uniform-404:
 * the anonymous tier cannot leak who suggested what, not even to the
 * suggester probing their own rows.
 *
 * ceiling: open-link guests never receive an ownership anchor at all
 * (no session, no participation attribution), so this surface covers
 * signed-in respondents only — documented in the audit notes.
 */
class OptionApiController extends Controller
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
		private readonly ParticipationMapper $participation,
		private readonly ParticipationService $participationService,
		private readonly RoleService $roles,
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

	/**
	 * Resolve an option the session user provably owns — or die uniform.
	 *
	 * @return array{0:SvcOption,1:\OCA\SurveyCheck\Db\Question,2:Survey}
	 * @throws ValidationException uniform not_found on any mismatch
	 */
	private function ownedOption(int $id, int $optionId): array
	{
		$uid = $this->uid();
		if ($uid === '' || !$this->roles->mayEnter($uid)) {
			throw ValidationException::notFound();
		}
		$option = $this->optionMapper->find($optionId);
		$question = $option !== null ? $this->questions->find($option->getQuestionId()) : null;
		if ($option === null || $question === null || $question->getSurveyId() !== $id) {
			throw ValidationException::notFound();
		}
		$survey = $this->surveys->findOrFail($id);
		$partId = $option->getProposedByPart();
		if ($partId === null) {
			// Anonymous tier or unattributed suggestion: ownership is
			// unprovable by design — uniform-404, never a hint.
			throw ValidationException::notFound();
		}
		$p = $this->participation->find($partId);
		if ($p === null || $p->getSurveyId() !== $id) {
			throw ValidationException::notFound();
		}
		$mine = $p->getRespondentUid() === $uid
			|| $p->getRespondentKey() === $this->participationService->respondentKey($survey, 'uid', $uid);
		if (!$mine) {
			throw ValidationException::notFound();
		}
		return [$option, $question, $survey];
	}

	#[NoAdminRequired]
	public function update(int $id, int $optionId): DataResponse
	{
		try {
			[$option, $question, $survey] = $this->ownedOption($id, $optionId);
			$dateValue = null;
			$rawDate = trim($this->strParam('date'));
			if ($rawDate !== '') {
				$date = \DateTime::createFromFormat('!Y-m-d', $rawDate, new \DateTimeZone('UTC'));
				if ($date === false || $date->format('Y-m-d') !== $rawDate) {
					throw ValidationException::field('date', 'date_invalid');
				}
				$dateValue = $date;
			}
			$option = $this->options->editOwn($option, $question, $survey, $this->strParam('text'), $this->uid(), $dateValue);
			return new DataResponse(['success' => true, 'option' => $this->serialize($option)]);
		} catch (\Throwable $e) {
			return $this->fail($e);
		}
	}

	#[NoAdminRequired]
	public function withdraw(int $id, int $optionId): DataResponse
	{
		try {
			[$option, $question, $survey] = $this->ownedOption($id, $optionId);
			$this->options->withdrawOwn($option, $survey, $this->uid());
			return new DataResponse(['success' => true]);
		} catch (\Throwable $e) {
			return $this->fail($e);
		}
	}

	/** @return array<string,mixed> */
	private function serialize(SvcOption $option): array
	{
		return [
			'id' => (int)$option->getId(),
			'question_id' => $option->getQuestionId(),
			'text' => $option->getText(),
			'date' => $option->getDateValue()?->format('Y-m-d'),
			'status' => $option->getStatus(),
			'updated_at' => $option->getUpdatedAt()->format('c'),
		];
	}
}
