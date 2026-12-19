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
use OCA\SurveyCheck\Service\OptionService;
use OCA\SurveyCheck\Service\ParticipationService;
use OCA\SurveyCheck\Service\QuestionTypeRegistry;
use OCA\SurveyCheck\Service\RoleService;
use OCA\SurveyCheck\Service\ResultsService;
use OCA\SurveyCheck\Service\SanitizeService;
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
		private readonly OptionService $options,
		private readonly SanitizeService $sanitize,
		private readonly QuestionTypeRegistry $types,
		private readonly ResultsService $results,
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
				$type = $q->getType();
				$payload = json_decode((string)$q->getPayloadJson(), true) ?: [];
				$def = [
					'id' => (int)$q->getId(), 'ord' => $q->getOrd(),
					'section' => $q->getSection(),
					'section_title' => $q->getSectionTitle(),
					'type' => $type, 'title' => $q->getTitle(),
					'help' => $q->getHelpText(), 'required' => $q->getRequired() === 1,
					'payload' => $payload,
				];
				if (in_array($type, ['suggest_choice', 'suggest_schedule'], true)) {
					// NN-14: approved-only pool in this respondent's stable fair
					// order. Seeds may be pinned first, but no suggester identity
					// or participation provenance is ever part of the ballot DTO.
					$suggestCfg = (array)($payload['suggest'] ?? []);
					$pool = [];
					foreach ($this->options->ballotOrder(
						$q,
						$p->getRespondentKey(),
						($suggestCfg['pin_seed'] ?? true) === true,
					) as $option) {
						$pool[] = [
							'id' => (int)$option->getId(),
							'text' => $option->getText(),
							'date' => $option->getDateValue()?->format('Y-m-d'),
							'seed' => $option->getSource() === 'seed',
							'pinned' => $option->getPinned() === 1,
						];
					}
					$def['approved_options'] = $pool;
					$def['can_suggest'] = true; // every configured class includes internal respondents
					$own = [];
					if ($survey->getTier() !== 'anonymous') {
						foreach ($this->options->listOwnForQuestion($q, (int)$p->getId()) as $option) {
							$own[] = [
								'id' => (int)$option->getId(),
								'text' => $option->getText(),
								'date' => $option->getDateValue()?->format('Y-m-d'),
								'status' => $option->getStatus(),
							];
						}
					}
					$def['own_suggestions'] = $own;
				}
				if ($type === 'info') {
					$def['info_html'] = $this->sanitize->markdownSubset((string)($payload['markdown'] ?? ''));
				}
				$questionDefs[] = $def;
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
					// US-024: the post-submit screen may offer results only when
					// this caller's visibility tier actually lets them read them.
					'may_view_results' => $this->results->mayViewResults($survey, $this->uid()),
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

	/**
	 * Boundary pre-validation solely for field-error attribution. The submit
	 * engine remains the authoritative validator and repeats every check inside
	 * its transaction; here we only learn WHICH question failed so the response
	 * can carry q_<id> keys the answer page can place next to their controls.
	 *
	 * @param array<int|string,mixed> $rawAnswers
	 * @throws ValidationException
	 */
	private function validateForFieldAttribution(\OCA\SurveyCheck\Db\Survey $survey, \OCA\SurveyCheck\Db\Participation $p, array $rawAnswers): void
	{
		foreach ($this->questions->listForSurvey((int)$survey->getId()) as $q) {
			$type = $q->getType();
			if (!$this->types->isAnswered($type)) {
				continue;
			}
			$raw = $rawAnswers[$q->getId()] ?? $rawAnswers[(string)$q->getId()] ?? null;
			if ($raw === null) {
				if ($q->getRequired() === 1) {
					throw new ValidationException('required', 'required', ['q_' . $q->getId() => 'required']);
				}
				continue;
			}
			$payload = json_decode((string)$q->getPayloadJson(), true) ?: [];
			$approved = [];
			if (in_array($type, ['suggest_choice', 'suggest_schedule'], true)) {
				$suggestCfg = (array)($payload['suggest'] ?? []);
				foreach ($this->options->ballotOrder($q, $p->getRespondentKey(), ($suggestCfg['pin_seed'] ?? true) === true) as $option) {
					$approved[] = (string)$option->getId();
				}
			}
			try {
				$this->types->normalizeAnswer($type, (array)$raw, $payload, $approved);
			} catch (ValidationException $e) {
				throw new ValidationException($e->getErrorCode(), $e->getMessage(),
					['q_' . $q->getId() => $e->getErrorCode()]);
			}
		}
	}

	#[NoAdminRequired]
	public function submit(int $participationId): DataResponse
	{
		try {
			[$p, $survey] = $this->ownedParticipation($participationId);
			$answers = $this->request->getParam('answers', []);
			if (is_array($answers)) {
				$this->validateForFieldAttribution($survey, $p, $answers);
			}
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

	/**
	 * Respondent suggestion for a dynamic poll. This mirrors the guest
	 * surface's moderation decision while classifying the caller as an
	 * authenticated internal respondent; the participation row remains the
	 * ownership credential and anonymous tiers still store no proposer join.
	 *
	 * Route wiring lives in appinfo/routes.php (owned separately); the method
	 * is intentionally small and uniform-404-safe for that route.
	 */
	#[NoAdminRequired]
	public function suggest(int $participationId): DataResponse
	{
		try {
			[$p, $survey] = $this->ownedParticipation($participationId);
			if ($survey->getStatus() !== 'open') {
				throw new DomainException('closed', 'This survey is not accepting suggestions.', 410);
			}
			$questionId = $this->intParam('question_id');
			if ($questionId === null) {
				throw ValidationException::field('question_id', 'required');
			}
			$question = $this->questions->find($questionId);
			if ($question === null || $question->getSurveyId() !== (int)$survey->getId()) {
				throw ValidationException::notFound();
			}
			if (!in_array($question->getType(), ['suggest_choice', 'suggest_schedule'], true)) {
				throw ValidationException::field('question_id', 'invalid_type');
			}
			$payload = json_decode((string)$question->getPayloadJson(), true) ?: [];
			$dateValue = null;
			$rawDate = trim($this->strParam('date'));
			if ($rawDate !== '') {
				$date = \DateTime::createFromFormat('!Y-m-d', $rawDate, new \DateTimeZone('UTC'));
				if ($date === false || $date->format('Y-m-d') !== $rawDate) {
					throw ValidationException::field('date', 'date_invalid');
				}
				$dateValue = $date;
			}
			$option = $this->options->suggest(
				$question,
				$survey,
				(array)($payload['suggest'] ?? []),
				$this->strParam('text'),
				false,
				(int)$p->getId(),
				$dateValue,
				'internal',
			);
			return new DataResponse(['success' => true, 'suggestion' => [
				'id' => (int)$option->getId(),
				'status' => $option->getStatus(),
				'text' => $option->getText(),
				'date' => $option->getDateValue()?->format('Y-m-d'),
			]]);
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
