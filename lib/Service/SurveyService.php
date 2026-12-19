<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\Service;

use OCA\SurveyCheck\Db\Question;
use OCA\SurveyCheck\Db\QuestionMapper;
use OCA\SurveyCheck\Db\Survey;
use OCA\SurveyCheck\Db\SurveyMapper;
use OCA\SurveyCheck\Exception\DomainException;
use OCA\SurveyCheck\Exception\ValidationException;

/**
 * Survey domain: CRUD, lifecycle (draft→scheduled→open→closed→archived),
 * clone-on-edit after first response (NN-04), CAS transitions (edge 15).
 *
 * Status machine:
 *   draft → open | scheduled
 *   scheduled → open (send job) | draft (unschedule) | closed
 *   open → closed (manual/close_at/quorum)
 *   closed → open (reopen) | archived
 *   archived → (terminal; new runs via duplicate → parent_survey_id)
 *
 * Immutability (NN-07): tier/results-visibility/one-response/allow_change
 * are frozen once response_count > 0. Edits to a live survey's questions
 * clone into a new survey bound by parent_survey_id.
 */
class SurveyService
{
	public const MAX_QUESTIONS_PER_SURVEY = 300;

	public const TIERS = ['anonymous', 'confidential', 'identified'];
	public const VISIBILITIES = ['owner', 'managers', 'participants', 'instance'];
	public const STATUSES = ['draft', 'scheduled', 'open', 'closed', 'archived'];

	public function __construct(
		private readonly SurveyMapper $surveys,
		private readonly QuestionMapper $questions,
		private readonly AclService $acl,
		private readonly AuditService $audit,
		private readonly SanitizeService $sanitize,
		private readonly QuestionTypeRegistry $types,
		private readonly RoleService $roles,
		private readonly \OCP\IDBConnection $db,
		private readonly OptionService $options,
		private readonly \OCA\SurveyCheck\Db\SvcOptionMapper $optionMapper,
		private readonly \OCA\SurveyCheck\Db\ThemeMapper $themes,
		private readonly \OCA\SurveyCheck\Db\ParticipationMapper $participations,
		private readonly NotifyService $notify,
		private readonly ConfigService $config,
	) {
	}

	public function findOrFail(int $id): Survey
	{
		$survey = $this->surveys->find($id);
		if ($survey === null) {
			throw ValidationException::notFound();
		}
		return $survey;
	}

	/**
	 * Resolve + authorize in one step — uniform-404 (api-security §1):
	 * "not found" and "not yours" collapse at the boundary.
	 */
	public function findForUser(int $id, string $uid, string $minLevel): Survey
	{
		if ($uid === '' || !$this->roles->mayEnter($uid)) {
			throw ValidationException::notFound();
		}
		$survey = $this->findOrFail($id);
		if (!$this->acl->atLeast($survey, $uid, $minLevel)) {
			throw ValidationException::notFound();
		}
		return $survey;
	}

	/**
	 * Door + resolve WITHOUT an ACL floor — for endpoints whose
	 * authorization is visibility-driven (results) rather than role-driven.
	 * Same uniform-404 collapse: a missing survey, a locked-out user and
	 * a failed visibility check are indistinguishable at the boundary.
	 */
	public function findVisible(int $id, string $uid): Survey
	{
		if ($uid === '' || !$this->roles->mayEnter($uid)) {
			throw ValidationException::notFound();
		}
		return $this->findOrFail($id);
	}

	public function create(string $uid, string $title, ?string $description = null, ?string $templateKey = null): Survey
	{
		if (!$this->roles->canAuthor($uid)) {
			throw ValidationException::notFound(); // door: the app doesn't exist for you
		}
		$title = $this->sanitize->title($title);
		if ($title === '') {
			throw ValidationException::field('title', 'title_required');
		}
		$survey = new Survey();
		$survey->setOwnerUid($uid);
		$survey->setTitle($title);
		$survey->setDescription($description !== null ? $this->sanitize->plainText($description, 5000) : null);
		$survey->setStatus('draft');
		$survey->setTier('confidential'); // publish-time choice; safe default
		$survey->setTemplateKey($templateKey !== null && $templateKey !== ''
			? $this->sanitize->title($templateKey, 64) : null);
		$survey->setResultsVisibility('owner');
		$survey->setAllowChange(0);
		$survey->setOneResponse(1);
		$survey->setSendCopy(0);
		$survey->setAiAllowed(0); // anonymous-default-off convention (§12.5)
		$survey->setResponseCount(0);
		// Per-survey HMAC salt for respondent_key derivation — minted once,
		// lives in settings_json, breaks cross-survey linkability by design.
		$survey->setSettingsJson((string)json_encode(
			['key_salt' => bin2hex(random_bytes(32))], JSON_THROW_ON_ERROR));
		$survey->setCreatedAt(new \DateTime('now', new \DateTimeZone('UTC')));
		$survey->setUpdatedAt(new \DateTime('now', new \DateTimeZone('UTC')));
		$survey = $this->surveys->insert($survey);
		$this->audit->record('survey.create', $uid, (int)$survey->getId(), []);
		return $survey;
	}

	/**
	 * Update publish-time settings. Frozen once first response lands
	 * (NN-04/NN-07): attempts relax after responses → clone-on-edit or refuse.
	 *
	 * @param array<string,mixed> $fields allowed: title, description,
	 *        tier, results_visibility, allow_change, one_response,
	 *        opens_at, closes_at, scheduled_send_at, quorum_count,
	 *        quorum_pct, theme_id, thank_you_text, redirect_url,
	 *        send_copy, ai_allowed, settings_json
	 * @throws DomainException immutable
	 */
	public function update(Survey $survey, array $fields, string $actorUid): Survey
	{
		foreach (['allow_change', 'one_response', 'send_copy', 'ai_allowed', 'widen_ack'] as $key) {
			if (!array_key_exists($key, $fields)) {
				continue;
			}
			$value = filter_var($fields[$key], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
			if ($value === null) {
				throw ValidationException::field($key, 'invalid_boolean');
			}
			$fields[$key] = $value;
		}
		$this->db->beginTransaction();
		try {
			$fresh = $this->surveys->findForUpdate((int)$survey->getId());
			if ($fresh === null) {
				throw ValidationException::notFound();
			}
			$result = $this->applyUpdate($fresh, $fields, $actorUid);
			$this->db->commit();
			return $result;
		} catch (\Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
	}

	private function applyUpdate(Survey $survey, array $fields, string $actorUid): Survey
	{
		$frozen = $survey->getResponseCount() > 0;
		$now = new \DateTime('now', new \DateTimeZone('UTC'));

		if (isset($fields['title'])) {
			$t = $this->sanitize->title((string)$fields['title']);
			if ($t === '') {
				throw ValidationException::field('title', 'title_required');
			}
			$survey->setTitle($t);
		}
		if (array_key_exists('description', $fields)) {
			$survey->setDescription($fields['description'] !== null
				? $this->sanitize->plainText((string)$fields['description'], 5000) : null);
		}

		// ── frozen-after-first-response publish settings ──
		$frozenFields = [
			'tier' => fn ($v) => $this->validTier($v, $survey->getTier()),
			'results_visibility' => fn ($v) => $this->validVisibility($v, $survey->getResultsVisibility()),
			'allow_change' => fn ($v) => $v ? 1 : 0,
			'one_response' => fn ($v) => $v ? 1 : 0,
		];
		foreach ($frozenFields as $key => $norm) {
			if (!array_key_exists($key, $fields)) {
				continue;
			}
			$new = $norm($fields[$key]);
			$current = match ($key) {
				'tier' => $survey->getTier(),
				'results_visibility' => $survey->getResultsVisibility(),
				'allow_change' => $survey->getAllowChange(),
				'one_response' => $survey->getOneResponse(),
				default => null,
			};
			if ($new === $current) {
				continue;
			}
			if ($frozen) {
				// NN-07: tier relaxation is refused after first response;
				// tightening remains allowed and applies to new joins only (§10.3).
				if ($key === 'tier') {
					$relaxing = array_search((string)$new, self::TIERS, true)
						> array_search((string)$current, self::TIERS, true);
					if ($relaxing) {
						throw new DomainException(
							'immutable_after_responses',
							'The anonymity tier cannot be relaxed once the survey has responses.',
							409);
					}
				} elseif ($key === 'results_visibility'
					&& array_search($new, self::VISIBILITIES, true) < array_search($current, self::VISIBILITIES, true)) {
					throw new DomainException(
						'immutable_after_responses',
						'This setting is locked once the survey has responses — duplicate the survey to change it.',
						409);
				}
				if ($key === 'results_visibility') {
					// §3.2b/NN-07: widening needs an explicit actor ack AND a
					// re-announcement to identifiable participants — never
					// silently.
					if (!($fields['widen_ack'] ?? false)) {
						throw new DomainException(
							'widen_requires_reannounce',
							'Widening results visibility re-announces it to all participants — confirm to proceed.',
							409);
					}
					$survey->setResultsVisibility($new);
					$this->audit->record('survey.visibility_widened', $actorUid,
						(int)$survey->getId(), ['from' => $current, 'to' => $new]);
					$uids = [];
					foreach ($this->participations->listForSurvey((int)$survey->getId()) as $p) {
						if ($p->getRespondentUid() !== null && $p->getRespondentUid() !== '') {
							$uids[] = $p->getRespondentUid();
						}
					}
					$this->notify->pushMany($uids, 'visibility_widened',
						(int)$survey->getId(), (string)$survey->getTitle());
					continue;
				}
				if ($key !== 'tier') {
					throw new DomainException(
						'immutable_after_responses',
						'This setting is locked once the survey has responses.',
						409);
				}
			}
			match ($key) {
				'tier' => $survey->setTier($new),
				'results_visibility' => $survey->setResultsVisibility($new),
				'allow_change' => $survey->setAllowChange($new),
				'one_response' => $survey->setOneResponse($new),
				default => null,
			};
		}

		foreach (['opens_at', 'closes_at', 'scheduled_send_at'] as $k) {
			if (array_key_exists($k, $fields)) {
				$survey->{'set' . ucfirst(str_replace('_', '', ucwords($k, '_')))}(
					$this->parseDateTime($fields[$k]));
			}
		}
		foreach (['quorum_count' => 'QuorumCount', 'quorum_pct' => 'QuorumPct'] as $k => $setter) {
			if (array_key_exists($k, $fields)) {
				$survey->{'set' . $setter}($fields[$k] !== null ? (int)$fields[$k] : null);
			}
		}
		if (array_key_exists('theme_id', $fields)) {
			$tid = $fields['theme_id'] !== null ? (int)$fields['theme_id'] : null;
			// FK existence leg (api-security §2): a dangling theme silently
			// falls back at render — reject it at write time instead.
			if ($tid !== null && $this->themes->find($tid) === null) {
				throw ValidationException::field('theme_id', 'theme_unknown');
			}
			$survey->setThemeId($tid);
		}
		if (array_key_exists('thank_you_text', $fields)) {
			$survey->setThankYouText($fields['thank_you_text'] !== null
				? $this->sanitize->plainText((string)$fields['thank_you_text'], 2000) : null);
		}
		if (array_key_exists('redirect_url', $fields)) {
			$u = (string)($fields['redirect_url'] ?? '');
			$survey->setRedirectUrl($u !== '' && str_starts_with($u, 'https://') ? $u : null);
		}
		if (array_key_exists('send_copy', $fields)) {
			$survey->setSendCopy($fields['send_copy'] ? 1 : 0);
		}
		if (array_key_exists('ai_allowed', $fields)) {
			// AI ack: enabling requires an explicit actor acknowledgement —
			// the anonymous-default-off convention needs an audit trail.
			$enable = $fields['ai_allowed'] === true || $fields['ai_allowed'] === 1;
			$survey->setAiAllowed($enable ? 1 : 0);
			if ($enable) {
				$survey->setAiAckUid($actorUid);
				$survey->setAiAckAt($now);
			}
		}
		if (array_key_exists('settings_json', $fields)) {
			$survey->setSettingsJson($fields['settings_json'] !== null
				? (string)json_encode($fields['settings_json'], JSON_THROW_ON_ERROR) : null);
		}
		if (array_key_exists('template_key', $fields)) {
			$survey->setTemplateKey($fields['template_key'] !== null
				? $this->sanitize->title((string)$fields['template_key'], 64) : null);
		}

		// US-009 AC-2: an anonymous survey has no identity to send a copy of
		// the answers to — the setting cannot survive a tier that forbids it.
		if ($survey->getTier() === 'anonymous') {
			$survey->setSendCopy(0);
		}

		$survey->setUpdatedAt($now);
		$this->surveys->update($survey);
		return $survey;
	}

	private function validTier(mixed $v, string $current): string
	{
		$t = (string)$v;
		if (!in_array($t, self::TIERS, true)) {
			throw ValidationException::field('tier', 'tier_invalid');
		}
		if ($t === 'identified' && !$this->config->getBool('identified_mode')) {
			throw ValidationException::field('tier', 'identified_mode_disabled');
		}
		// Relaxation is refused pre-responses too unless still draft —
		// direction check lives here so callers can't relax silently.
		return $t;
	}

	private function validVisibility(mixed $v, string $current): string
	{
		$vis = (string)$v;
		if (!in_array($vis, self::VISIBILITIES, true)) {
			throw ValidationException::field('results_visibility', 'visibility_invalid');
		}
		return $vis;
	}

	private function parseDateTime(mixed $v): ?\DateTime
	{
		if ($v === null || $v === '') {
			return null;
		}
		try {
			return new \DateTime((string)$v, new \DateTimeZone('UTC'));
		} catch (\Throwable) {
			throw ValidationException::field('datetime', 'datetime_invalid');
		}
	}

	/**
	 * CAS lifecycle transition — one conditional UPDATE; a concurrent
	 * publish+first-response race loses cleanly (edge 15).
	 *
	 * @param list<string> $from allowed current statuses
	 * @throws DomainException state_conflict
	 */
	public function transition(Survey $survey, array $from, string $to, string $actorUid): void
	{
		if (!in_array($to, self::STATUSES, true)) {
			throw new \InvalidArgumentException('bad status');
		}
		$affected = $this->surveys->transitionStatus((int)$survey->getId(), $from, $to);
		if ($affected !== 1) {
			throw new DomainException(
				'state_conflict',
				'The survey state changed underneath you — reload and retry.',
				409);
		}
		$this->audit->record('survey.status', $actorUid, (int)$survey->getId(),
			['from' => implode(',', $from), 'to' => $to]);
		$survey->setStatus($to);
	}

	public function publish(Survey $survey, string $actorUid): void
	{
		$this->db->beginTransaction();
		try {
			$fresh = $this->surveys->findForUpdate((int)$survey->getId());
			if ($fresh === null) {
				throw ValidationException::notFound();
			}
			if ($this->questions->countForSurvey((int)$fresh->getId()) === 0) {
				throw ValidationException::field('questions', 'questions_required');
			}
			if ($fresh->getTier() === 'identified' && !$this->config->getBool('identified_mode')) {
				throw ValidationException::field('tier', 'identified_mode_disabled');
			}
		// NN-11: any live open link forces pre-moderation on suggestion
		// questions — check at publish AND at link creation.
			$this->transition($fresh, ['draft', 'scheduled'], 'open', $actorUid);
			$this->db->commit();
			$survey->setStatus('open');
		} catch (\Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
	}

	public function close(Survey $survey, string $actorUid): void
	{
		$this->transition($survey, ['open', 'scheduled'], 'closed', $actorUid);
	}

	public function reopen(Survey $survey, string $actorUid): void
	{
		$this->transition($survey, ['closed'], 'open', $actorUid);
	}

	public function archive(Survey $survey, string $actorUid): void
	{
		$this->transition($survey, ['closed', 'draft'], 'archived', $actorUid);
	}

	/**
	 * Save the full question set (draft or → clone-on-edit after first
	 * response, NN-04). Returns the survey the questions landed on — on a
	 * live survey that is a NEW clone bound via parent_survey_id.
	 *
	 * @param list<array<string,mixed>> $questionDefs
	 */
	public function saveQuestions(Survey $survey, array $questionDefs, string $actorUid): Survey
	{
		if ($survey->getResponseCount() > 0) {
			// NN-04: live survey edits clone. The original keeps its
			// ballots; the clone starts as draft, zeroed responses.
			$survey = $this->cloneOnEdit($survey, $actorUid);
		}
		// US-007 AC-2: with zero responses the edit is in place, even while the
		// survey is open (in-flight drafts map by question id, US-003 AC-2).
		// Archived is terminal; it is never edited.
		if ($survey->getStatus() === 'archived') {
			throw new DomainException('state_conflict', 'Archived surveys cannot be edited.', 409);
		}
		$surveyId = (int)$survey->getId();
		if (count($questionDefs) > self::MAX_QUESTIONS_PER_SURVEY) {
			throw ValidationException::field('questions', 'too_many');
		}
		$existingById = [];
		foreach ($this->questions->listForSurvey($surveyId) as $old) {
			$existingById[(int)$old->getId()] = $old;
		}

		// Validate + build EVERY row before touching the table — a bad def
		// must never leave a half-saved question set or an emptied survey.
		// A def that carries an id of THIS survey keeps that row (upsert):
		// stable question ids are what keep in-flight drafts mapped (US-003 AC-2).
		$rows = [];
		$ord = 0;
		foreach ($questionDefs as $def) {
			$type = (string)($def['type'] ?? '');
			if (!$this->types->isType($type)) {
				throw ValidationException::field('type', 'unknown_type');
			}
			$qid = (int)($def['id'] ?? 0);
			$q = $qid > 0 && isset($existingById[$qid]) ? $existingById[$qid] : null;
			$isNew = $q === null;
			if ($isNew) {
				$q = new Question();
				$q->setSurveyId($surveyId);
			}
			$q->setOrd($ord++);
			$q->setSection((int)($def['section'] ?? 0));
			$q->setSectionTitle(isset($def['section_title'])
				? $this->sanitize->title((string)$def['section_title'], 120) : null);
			$q->setType($type);
			$title = $this->sanitize->title((string)($def['title'] ?? ''));
			if ($title === '' && $type !== 'info') {
				throw ValidationException::field('title', 'title_required');
			}
			$q->setTitle($title);
			$q->setHelpText(isset($def['help_text'])
				? $this->sanitize->plainText((string)$def['help_text'], 1000) : null);
			$q->setRequired(($def['required'] ?? false) === true ? 1 : 0);
			$q->setDemographic(($def['demographic'] ?? false) === true ? 1 : 0);
			$q->setPayloadJson((string)json_encode(
				$this->types->normalizePayload($type, (array)($def['payload'] ?? [])),
				JSON_THROW_ON_ERROR));
			$rows[] = ['question' => $q, 'isNew' => $isNew];
		}
		$this->db->beginTransaction();
		try {
			$fresh = $this->surveys->findForUpdate($surveyId);
			if ($fresh === null) {
				throw ValidationException::notFound();
			}
			if ($fresh->getResponseCount() > 0 || $fresh->getStatus() === 'archived') {
				throw new DomainException('state_conflict', 'The survey changed — reload and retry.', 409);
			}
			$currentById = [];
			foreach ($this->questions->listForSurvey($surveyId) as $old) {
				$currentById[(int)$old->getId()] = $old;
			}
			$keep = [];
			foreach ($rows as $row) {
				if (!$row['isNew']) {
					$qid = (int)$row['question']->getId();
					if (!isset($currentById[$qid])) {
						throw new DomainException('state_conflict', 'The survey changed — reload and retry.', 409);
					}
					$keep[$qid] = true;
				}
			}
			foreach ($currentById as $old) {
				if (isset($keep[(int)$old->getId()])) {
					continue;
				}
				$this->optionMapper->deleteForQuestion((int)$old->getId());
				$this->questions->delete($old);
			}
			foreach ($rows as $row) {
				$q = $row['question'];
				if ($row['isNew']) {
					$q = $this->questions->insert($q);
				} else {
					$this->questions->update($q);
				}
				if (!$row['isNew'] || !in_array($q->getType(), ['suggest_choice', 'suggest_schedule'], true)) {
					continue;
				}
				$pl = json_decode((string)$q->getPayloadJson(), true) ?: [];
				$seeds = (array)($pl['suggest']['seed_options'] ?? []);
				if ($seeds !== []) {
					$this->options->seedOptions($q, $seeds);
				}
			}
			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
		$this->audit->record('survey.questions', $actorUid, $surveyId,
			['count' => $ord]);
		return $survey;
	}


	/**
	 * NN-04 clone-on-edit: copy survey + questions into a draft descendant.
	 */
	private function cloneOnEdit(Survey $survey, string $actorUid): Survey
	{
		$clone = new Survey();
		$clone->setOwnerUid($survey->getOwnerUid());
		$clone->setTitle($survey->getTitle());
		$clone->setDescription($survey->getDescription());
		$clone->setStatus('draft');
		$clone->setTier($survey->getTier());
		$clone->setResultsVisibility($survey->getResultsVisibility());
		$clone->setAllowChange($survey->getAllowChange());
		$clone->setOneResponse($survey->getOneResponse());
		$clone->setOpensAt($survey->getOpensAt());
		$clone->setClosesAt($survey->getClosesAt());
		$clone->setScheduledSendAt($survey->getScheduledSendAt());
		$clone->setQuorumCount($survey->getQuorumCount());
		$clone->setQuorumPct($survey->getQuorumPct());
		$clone->setThemeId($survey->getThemeId());
		$clone->setParentSurveyId((int)$survey->getId());
		$clone->setThankYouText($survey->getThankYouText());
		$clone->setRedirectUrl($survey->getRedirectUrl());
		$clone->setSendCopy($survey->getSendCopy());
		$clone->setAiAllowed($survey->getAiAllowed());
		$clone->setAiAckUid($survey->getAiAckUid());
		$clone->setAiAckAt($survey->getAiAckAt());
		$clone->setTemplateKey($survey->getTemplateKey());
		$clone->setResponseCount(0);
		$clone->setSettingsJson($survey->getSettingsJson());
		$now = new \DateTime('now', new \DateTimeZone('UTC'));
		$clone->setCreatedAt($now);
		$clone->setUpdatedAt($now);
		$clone = $this->surveys->insert($clone);

		$questionMap = [];
		foreach ($this->questions->listForSurvey((int)$survey->getId()) as $q) {
			$copy = new Question();
			$copy->setSurveyId((int)$clone->getId());
			$copy->setOrd($q->getOrd());
			$copy->setSection($q->getSection());
			$copy->setSectionTitle($q->getSectionTitle());
			$copy->setType($q->getType());
			$copy->setTitle($q->getTitle());
			$copy->setHelpText($q->getHelpText());
			$copy->setRequired($q->getRequired());
			$copy->setDemographic($q->getDemographic());
			$copy->setPayloadJson($q->getPayloadJson());
			$copy = $this->questions->insert($copy);
			$questionMap[$q->getId()] = $copy->getId();
		}
		$this->audit->record('survey.clone_on_edit', $actorUid, (int)$clone->getId(),
			['from' => (string)$survey->getId()]);
		return $clone;
	}

	/**
	 * Explicit duplicate (new run of a template/closed survey).
	 */
	public function duplicate(Survey $survey, string $actorUid): Survey
	{
		return $this->cloneOnEdit($survey, $actorUid);
	}
}
