<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\Controller;

use OCA\SurveyCheck\Db\Draft;
use OCA\SurveyCheck\Db\DraftMapper;
use OCA\SurveyCheck\Db\ParticipationMapper;
use OCA\SurveyCheck\Db\QuestionMapper;
use OCA\SurveyCheck\Db\ResponseMapper;
use OCA\SurveyCheck\Db\SurveyMapper;
use OCA\SurveyCheck\Exception\DomainException;
use OCA\SurveyCheck\Exception\ValidationException;
use OCA\SurveyCheck\Service\ParticipationService;
use OCA\SurveyCheck\Service\RoleService;
use OCA\SurveyCheck\Service\SubmissionContext;
use OCA\SurveyCheck\Service\SubmissionService;
use OCA\SurveyCheck\Service\SurveyService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\IDBConnection;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * In-app answering — participation-scoped (the row IS the credential).
 * Ownership check: the row's respondent must resolve to the session uid
 * for every tier (anonymous rows carry respondent_uid on the
 * participation row only — the ballot never joins it).
 */
class AnswerApiController extends Controller
{
	use ApiTrait;

	public function __construct(
		string $appName,
		IRequest $request,
		private readonly IUserSession $userSession,
		private readonly SurveyService $surveys,
		private readonly SubmissionService $submission,
		private readonly ParticipationService $participationService,
		private readonly ParticipationMapper $participation,
		private readonly ResponseMapper $responses,
		private readonly QuestionMapper $questions,
		private readonly DraftMapper $drafts,
		private readonly RoleService $roles,
		private readonly SurveyMapper $surveyMapper,
		private readonly IDBConnection $db,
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

	/**
	 * Ownership proof for every tier: either the row literally carries
	 * the uid, or the computed respondentKey matches (covers rows where
	 * respondent_uid is NULL on anonymous tier).
	 *
	 * @throws ValidationException uniform not_found
	 */
	private function ownedParticipation(int $participationId): array
	{
		$uid = $this->uid();
		$p = $this->participation->find($participationId);
		if ($p === null || $uid === '' || !$this->roles->mayEnter($uid)) {
			throw ValidationException::notFound();
		}
		$survey = $this->surveys->findOrFail($p->getSurveyId());
		$mine = $p->getRespondentUid() === $uid
			|| $p->getRespondentKey() === $this->participationService->respondentKey($survey, 'uid', $uid);
		if (!$mine) {
			throw ValidationException::notFound();
		}
		return [$p, $survey];
	}

	#[NoAdminRequired]
	public function show(int $participationId): DataResponse
	{
		try {
			[$p, $survey] = $this->ownedParticipation($participationId);
			$questionDefs = [];
			foreach ($this->questions->listForSurvey((int)$survey->getId()) as $q) {
				$questionDefs[] = [
					'id' => (int)$q->getId(), 'ord' => $q->getOrd(),
					'section' => $q->getSection(),
					'section_title' => $q->getSectionTitle(),
					'type' => $q->getType(), 'title' => $q->getTitle(),
					'help' => $q->getHelpText(), 'required' => $q->getRequired() === 1,
					'payload' => json_decode((string)$q->getPayloadJson(), true) ?: [],
				];
			}
			// Anonymous tier must never load a server-side draft: the draft is
			// keyed to the respondent and would re-link "anonymous" answers.
			$draft = $survey->getTier() === 'anonymous'
				? null
				: $this->drafts->findByKey((int)$survey->getId(), $p->getRespondentKey());
			return new DataResponse(['success' => true, 'answer' => [
				'status' => $p->getStatus(),
				'survey' => [
					'id' => (int)$survey->getId(), 'title' => $survey->getTitle(),
					'description' => $survey->getDescription(),
					'status' => $survey->getStatus(),
					'allow_change' => $survey->getAllowChange() === 1,
					'tier' => $survey->getTier(),
				],
				'questions' => $questionDefs,
				'draft' => $draft !== null
					? json_decode((string)$draft->getAnswersJson(), true) : null,
			]]);
		} catch (\Throwable $e) {
			return $this->fail($e);
		}
	}

	#[NoAdminRequired]
	public function saveDraft(int $participationId): DataResponse
	{
		try {
			[$p, $survey] = $this->ownedParticipation($participationId);
			if ($survey->getTier() === 'anonymous') {
				// No server-side drafts on the anonymous tier (spec privacy
				// contract): the key would re-identify the respondent.
				throw new DomainException('draft_not_available', 'Drafts stay in the browser for this survey.', 409);
			}
			$answers = $this->request->getParam('answers', []);
			$this->db->beginTransaction();
			try {
				$this->surveyMapper->findForUpdate((int)$survey->getId());
				$fresh = $this->participation->findForUpdate((int)$p->getId());
				if ($fresh === null || $fresh->getStatus() === 'answered' || $fresh->getStatus() === 'declined') {
					throw new DomainException('already_answered', 'This ballot was already submitted.', 409);
				}
				$draft = $this->drafts->findByKey((int)$survey->getId(), $p->getRespondentKey());
				if ($draft === null) {
					$draft = new Draft();
					$draft->setSurveyId((int)$survey->getId());
					$draft->setRespondentKey($p->getRespondentKey());
				}
				$draft->setAnswersJson((string)json_encode(
					is_array($answers) ? $answers : [], JSON_THROW_ON_ERROR));
				$draft->setUpdatedAt(new \DateTime('now', new \DateTimeZone('UTC')));
				if ($draft->getId() === null) {
					$this->drafts->insert($draft);
				} else {
					$this->drafts->update($draft);
				}
				$this->db->commit();
			} catch (\Throwable $e) {
				$this->db->rollBack();
				throw $e;
			}
			return new DataResponse(['success' => true]);
		} catch (\Throwable $e) {
			return $this->fail($e);
		}
	}

	#[NoAdminRequired]
	public function submit(int $participationId): DataResponse
	{
		try {
			[$p, $survey] = $this->ownedParticipation($participationId);
			$answers = $this->request->getParam('answers', []);
			$ctx = new SubmissionContext(
				participation: $p,
				respondentKey: $p->getRespondentKey(),
				credentialHash: 'uid:' . $this->uid() . '|' . $p->getSurveyId(),
				amendKey: $this->strParam('amend_key'),
				source: 'web',
				actorUid: $this->uid());
			$result = $this->submission->submit($survey,
				is_array($answers) ? $answers : [],
				$this->strParam('idem_key'), $ctx);
			// A submitted ballot kills its draft — retention keeps no
			// half-written copies of a delivered answer.
			$this->drafts->deleteByKey((int)$survey->getId(), $p->getRespondentKey());
			return new DataResponse(['success' => true,
				'amended' => $result['amended'],
				'replayed' => $result['replayed'],
				'amend_key' => $result['amend_key'] ?? null]);
		} catch (\Throwable $e) {
			return $this->fail($e);
		}
	}

	#[NoAdminRequired]
	public function decline(int $participationId): DataResponse
	{
		try {
			[$p, $survey] = $this->ownedParticipation($participationId);
			$this->db->beginTransaction();
			try {
				$this->surveyMapper->findForUpdate((int)$survey->getId());
				$fresh = $this->participation->findForUpdate((int)$p->getId());
				$changed = $fresh === null ? 0 : $this->participation->markDeclined((int)$p->getId(),
					new \DateTime('now', new \DateTimeZone('UTC')));
				if ($changed > 0) {
					$this->drafts->deleteByKey((int)$survey->getId(), $p->getRespondentKey());
				}
				$this->db->commit();
			} catch (\Throwable $e) {
				$this->db->rollBack();
				throw $e;
			}
			return new DataResponse(['success' => true, 'declined' => $changed > 0]);
		} catch (\Throwable $e) {
			return $this->fail($e);
		}
	}
}
