<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\Service;

use OCA\SurveyCheck\Db\AnswerMapper;
use OCA\SurveyCheck\Db\Question;
use OCA\SurveyCheck\Db\QuestionMapper;
use OCA\SurveyCheck\Db\Survey;
use OCA\SurveyCheck\Db\SurveyMapper;
use OCA\SurveyCheck\Db\SvcOption;
use OCA\SurveyCheck\Db\SvcOptionMapper;
use OCP\IDBConnection;
use OCA\SurveyCheck\Exception\DomainException;
use OCA\SurveyCheck\Exception\ValidationException;

/**
 * Suggestion pool (spec §10.8, MH-15/16): svc_option rows — seeds +
 * respondent suggestions, pre/post moderation, merge with vote carryover,
 * per-respondent deterministic shuffle.
 *
 * NN-11: open-link polls force pre-moderation — enforced HERE at suggest
 * time (a bypass via API can't smuggle an auto-approved suggestion onto
 * an open surface).
 * NN-13: anonymous tier sets proposed_by_participation_id = NULL always —
 * "who suggested what" is unanswerable by schema.
 * NN-15: suggestion text is plain text only (sanitize.suggestionText) —
 * never rendered clickable.
 * Votes reference svc_option rows, never text — merge/remove never
 * rewrites history (§10.8).
 */
class OptionService
{
	public function __construct(
		private readonly SvcOptionMapper $options,
		private readonly SanitizeService $sanitize,
		private readonly AuditService $audit,
		private readonly ?AnswerMapper $answers,
		private readonly IDBConnection $db,
		private readonly SurveyMapper $surveys,
		private readonly QuestionMapper $questions,
	) {
	}

	/**
	 * Seed author-provided options at question-create time.
	 */
	public function seedOptions(Question $question, array $seeds): void
	{
		$cfg = json_decode((string)$question->getPayloadJson(), true) ?: [];
		$pinSeeds = (($cfg['suggest'] ?? [])['pin_seed'] ?? true) === true;
		$ord = 0;
		foreach ($seeds as $text) {
			$row = new SvcOption();
			$row->setQuestionId((int)$question->getId());
			$row->setSource('seed');
			$row->setText($this->sanitize->suggestionText((string)$text, 255));
			$row->setStatus('approved');
			$row->setPinned($pinSeeds ? 1 : 0);
			$row->setOrd($ord++);
			$now = new \DateTime('now', new \DateTimeZone('UTC'));
			$row->setCreatedAt($now);
			$row->setUpdatedAt($now);
			$this->options->insert($row);
		}
	}

	/**
	 * Respondent suggestion. Returns the option (status pending|approved).
	 *
	 * @param array<string,mixed> $suggestCfg the question's suggest payload
	 * @param bool $openSurface the entry used an open link (forces pre)
	 * @throws DomainException|ValidationException
	 */
	public function suggest(
		Question $question,
		Survey $survey,
		array $suggestCfg,
		string $rawText,
		bool $openSurface,
		?int $participationId,
		?\DateTime $dateValue = null,
		string $respondentClass = 'open',
	): SvcOption {
		$maxLen = (int)($suggestCfg['max_len'] ?? 120);
		$text = $this->sanitize->suggestionText($rawText, $maxLen);
		if ($text === '') {
			throw ValidationException::field('suggestion', 'required');
		}
		if ($question->getType() === 'suggest_schedule' && $dateValue === null) {
			throw ValidationException::field('date', 'required');
		}
		// 'who' gate: internal = signed-in NC users only, invited = invitation
		// holders plus internal users, open = every respondent class. The
		// caller-declared surface is authoritative; an unknown or omitted
		// non-open class degrades to the most restrictive 'open' class rather
		// than widening access by accident.
		$who = (string)($suggestCfg['who'] ?? 'internal');
		$class = $openSurface ? 'open' : $respondentClass;
		if (!in_array($class, ['internal', 'invited', 'open'], true)) {
			$class = 'open';
		}
		$allowed = match ($class) {
			'internal' => true,
			'invited' => in_array($who, ['invited', 'open'], true),
			default => $who === 'open',
		};
		if (!$allowed) {
			throw ValidationException::notFound();
		}
		$cap = (int)($suggestCfg['max_per_respondent'] ?? 3);
		if ($participationId !== null
			&& $this->options->countByProposer((int)$question->getId(), $participationId) >= $cap) {
			throw new DomainException('suggest_cap', 'You have reached the suggestion limit for this poll.', 422);
		}

		// NN-11: open surface + suggestion poll → 'pre' regardless of what
		// the stored config says (open-link override).
		$moderation = (string)($suggestCfg['moderation'] ?? 'post');
		if ($openSurface) {
			$moderation = 'pre';
		}
		$status = $moderation === 'pre' ? 'pending' : 'approved';

		$row = new SvcOption();
		$row->setQuestionId((int)$question->getId());
		$row->setSource('suggested');
		$row->setText($text);
		$row->setDateValue($dateValue);
		// NN-13: anonymous tier → proposed_by NULL always. Even a caller
		// that passes a participation id cannot leave an attribution join.
		$row->setProposedByPart(
			$survey->getTier() === 'anonymous' ? null : $participationId);
		$row->setStatus($status);
		$row->setPinned(0);
		$row->setOrd(0);
		$now = new \DateTime('now', new \DateTimeZone('UTC'));
		$row->setCreatedAt($now);
		$row->setUpdatedAt($now);
		$row = $this->options->insert($row);
		$this->audit->record('option.suggest', null, (int)$survey->getId(),
			['option_id' => (int)$row->getId(), 'status' => $status]);
		return $row;
	}

	/**
	 * Respondent-owned live suggestions for the in-app ballot. Only
	 * non-anonymous tiers can carry the participation join; callers must not
	 * expose this list when ownership is structurally unattributed.
	 *
	 * @return list<SvcOption>
	 */
	public function listOwnForQuestion(Question $question, int $participationId): array
	{
		$rows = [];
		foreach ($this->options->listForQuestion((int)$question->getId()) as $option) {
			if ($option->getProposedByPart() === $participationId
				&& in_array($option->getStatus(), ['pending', 'approved'], true)) {
				$rows[] = $option;
			}
		}
		return $rows;
	}

	/**
	 * Approved options in per-respondent deterministic order
	 * (§10.8): hash(participation_key, option_id) shuffle — every
	 * respondent sees a stable-but-different rotation; pinned seeds first.
	 *
	 * @return list<SvcOption>
	 */
	public function ballotOrder(Question $question, string $respondentKey, bool $pinSeeds): array
	{
		$rows = $this->options->listApproved((int)$question->getId());
		$pinned = [];
		$rest = [];
		foreach ($rows as $r) {
			// Seeds are the author-pinned pool when pin_seed is on. The source
			// check also covers rows created before the pinned flag was written
			// correctly; pin_seed=false still leaves seeds in the fair shuffle.
			if ($pinSeeds && ($r->getPinned() === 1 || $r->getSource() === 'seed')) {
				$pinned[] = $r;
			} else {
				$rest[] = $r;
			}
		}
		usort($pinned, static function (SvcOption $a, SvcOption $b): int {
			$byOrd = $a->getOrd() <=> $b->getOrd();
			return $byOrd !== 0 ? $byOrd : ((int)$a->getId() <=> (int)$b->getId());
		});
		usort($rest, static function (SvcOption $a, SvcOption $b) use ($respondentKey): int {
			$ha = hash('sha256', 'svc-shuffle|' . $respondentKey . '|' . $a->getId());
			$hb = hash('sha256', 'svc-shuffle|' . $respondentKey . '|' . $b->getId());
			$byHash = strcmp($ha, $hb);
			// A sha256 collision is practically impossible, but the comparator
			// must still be total: never fall back to insertion order (NN-14).
			return $byHash !== 0 ? $byHash : ((int)$a->getId() <=> (int)$b->getId());
		});
		return array_merge($pinned, $rest);
	}

	/**
	 * Moderation act (MH-16): approve | remove | merge-with-vote-carryover.
	 * Merge retargets answer vote references to the surviving option —
	 * answers reference option ids, so carryover is an UPDATE, history kept.
	 *
	 * @throws DomainException
	 */
	public function moderate(SvcOption $option, string $action, ?int $mergeIntoId, string $actorUid): void
	{
		$now = new \DateTime('now', new \DateTimeZone('UTC'));
		match ($action) {
			'approve' => $this->transition($option, 'approved', $now),
			'reject', 'remove' => $this->transition($option, 'removed', $now),
			'merge' => $this->merge($option, $mergeIntoId, $now),
			default => throw new DomainException('moderation_invalid', 'Unknown moderation action.', 400),
		};
		$this->audit->record('option.moderate', $actorUid, null,
			['option_id' => (int)$option->getId(), 'kind' => $action,
				'merged_into' => $mergeIntoId !== null ? (string)$mergeIntoId : null]);
	}

	private function transition(SvcOption $option, string $to, \DateTime $now): void
	{
		if ($this->options->transitionStatus((int)$option->getId(), $option->getStatus(), $to) !== 1) {
			throw new DomainException('state_conflict', 'The option state changed — reload and retry.', 409);
		}
		$option->setStatus($to);
		$option->setUpdatedAt($now);
	}

	/**
	 * Votes ever cast on an option (US-027 gate). Counted over ALL answer
	 * rows of the question — including superseded responses — because a
	 * vote cast even once means the text is part of response history.
	 * Covers both stored shapes: choice ballots (`option_ids` list) and
	 * scheduling ballots (`votes` map keyed by option id).
	 *
	 * ponytail: O(answers of question) PHP-side decode per edit/withdraw
	 * call; fine at poll scale, upgrade path is a materialized vote-count
	 * column. Fail-closed: when the answer mapper is unavailable the
	 * count is unknown and the caller must treat the option as locked.
	 */
	public function votesCast(int $questionId, int $optionId): int
	{
		if ($this->answers === null) {
			return PHP_INT_MAX; // unknown → treat as locked, never silently editable
		}
		$needle = (string)$optionId;
		$count = 0;
		foreach ($this->answers->listValuesForQuestion($questionId) as $json) {
			$value = json_decode($json, true);
			if (!is_array($value)) {
				continue;
			}
			if (isset($value['option_ids']) && is_array($value['option_ids'])
				&& in_array($needle, array_map('strval', $value['option_ids']), true)) {
				$count++;
				continue;
			}
			if (isset($value['votes']) && is_array($value['votes'])
				&& array_key_exists($needle, $value['votes'])) {
				$count++;
			}
		}
		return $count;
	}

	/**
	 * US-027 owner edit. Editable while `pending` (pre-moderation — no
	 * votes can exist) or while `approved` with zero votes cast (AC-1).
	 * Once any vote exists the text is response history: refused with the
	 * merge/copy path explained (AC-2, edge 27). The row is never deleted
	 * and votes are never rewritten — history stays interpretable.
	 *
	 * The vote scan and CAS update run inside the survey write lock used by
	 * submissions, so a concurrent ballot cannot slip between them.
	 *
	 * @throws DomainException|ValidationException
	 */
	public function editOwn(SvcOption $option, Question $question, Survey $survey, string $rawText, string $actorUid, ?\DateTime $dateValue = null): SvcOption
	{
		if ($option->getSource() !== 'suggested') {
			throw ValidationException::notFound(); // seeds are author content, not owner-editable here
		}
		if (!in_array($option->getStatus(), ['pending', 'approved'], true)) {
			throw new DomainException('state_conflict', 'This suggestion can no longer be edited.', 409);
		}
		$cfg = json_decode((string)$question->getPayloadJson(), true) ?: [];
		$maxLen = (int)(($cfg['suggest'] ?? [])['max_len'] ?? 120);
		$text = $this->sanitize->suggestionText($rawText, $maxLen);
		if ($text === '') {
			throw ValidationException::field('text', 'required');
		}
		if ($question->getType() === 'suggest_schedule' && $dateValue === null) {
			throw ValidationException::field('date', 'required');
		}
		if ($question->getType() !== 'suggest_schedule') {
			$dateValue = null;
		}
		$this->db->beginTransaction();
		try {
			if ($this->surveys->findForUpdate((int)$survey->getId()) === null) {
				throw ValidationException::notFound();
			}
			if ($option->getStatus() === 'approved' && $this->votesCast((int)$question->getId(), (int)$option->getId()) > 0) {
				throw new DomainException('suggestion_locked',
					'Votes have already been cast on this suggestion, so its text is part of the response history. Withdraw it and add a corrected copy, or ask a moderator to merge it.', 409);
			}
			if ($this->options->updateTextCas((int)$option->getId(), $option->getStatus(), $text, $dateValue) !== 1) {
				throw new DomainException('state_conflict', 'The suggestion state changed — reload and retry.', 409);
			}
			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
		$option->setText($text);
		$option->setDateValue($dateValue);
		$this->audit->record('option.edit', $actorUid, (int)$survey->getId(),
			['option_id' => (int)$option->getId(), 'status' => $option->getStatus()]);
		return $option;
	}

	/**
	 * US-027 owner withdraw. The row transitions to `withdrawn` — never
	 * deleted: audit trail, moderation funnel and any historical reference
	 * stay intact. Allowed while `pending` (no votes possible) or while
	 * `approved` with zero votes cast; with votes present the option is
	 * response history and only the moderation remove/merge path applies.
	 *
	 * `withdrawn` is a new status VALUE, not a schema change — the column
	 * is a length-10 string and every consumer filters by explicit status
	 * lists, so unlisted states simply never render.
	 *
	 * @throws DomainException|ValidationException
	 */
	public function withdrawOwn(SvcOption $option, Survey $survey, string $actorUid): void
	{
		if ($option->getSource() !== 'suggested') {
			throw ValidationException::notFound();
		}
		if (!in_array($option->getStatus(), ['pending', 'approved'], true)) {
			throw new DomainException('state_conflict', 'This suggestion is already withdrawn or moderated.', 409);
		}
		$this->db->beginTransaction();
		try {
			if ($this->surveys->findForUpdate((int)$survey->getId()) === null) {
				throw ValidationException::notFound();
			}
			if ($option->getStatus() === 'approved' && $this->votesCast($option->getQuestionId(), (int)$option->getId()) > 0) {
				throw new DomainException('suggestion_locked',
					'Votes have already been cast on this suggestion. Ask a moderator to remove or merge it instead — withdrawing would hide live votes.', 409);
			}
			if ($this->options->transitionStatus((int)$option->getId(), $option->getStatus(), 'withdrawn') !== 1) {
				throw new DomainException('state_conflict', 'The suggestion state changed — reload and retry.', 409);
			}
			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
		$this->audit->record('option.withdraw', $actorUid, (int)$survey->getId(),
			['option_id' => (int)$option->getId(), 'from' => $option->getStatus()]);
	}

	/**
	 * Merge into the surviving option. The survey row is locked first — the
	 * same lock submissions take — so a ballot cannot validate the duplicate
	 * just before the merge and write it just after the re-key scan. Existing
	 * choice ballots are retargeted and deduplicated; schedule ballots carry
	 * the source vote only when the respondent has no target vote yet (the
	 * canonical target wins collisions, preserving one vote per respondent).
	 */
	private function merge(SvcOption $option, ?int $mergeIntoId, \DateTime $now): void
	{
		if ($mergeIntoId === null) {
			throw ValidationException::field('merge_into', 'required');
		}
		if ($mergeIntoId === (int)$option->getId()) {
			throw ValidationException::field('merge_into', 'invalid_target');
		}
		$question = $this->questions->find((int)$option->getQuestionId());
		if ($question === null) {
			throw ValidationException::notFound();
		}

		$this->db->beginTransaction();
		try {
			// SubmissionService serializes ballot writes on this row. Taking the
			// same lock here closes the merge/submission race instead of narrowing it.
			if ($this->surveys->findForUpdate((int)$question->getSurveyId()) === null) {
				throw ValidationException::notFound();
			}
			$target = $this->options->find($mergeIntoId);
			if ($target === null || $target->getQuestionId() !== $option->getQuestionId()
				|| $target->getStatus() !== 'approved') {
				throw ValidationException::field('merge_into', 'invalid_target');
			}
			if (!in_array($option->getStatus(), ['pending', 'approved'], true)) {
				throw new DomainException('state_conflict', 'The option state changed — reload and retry.', 409);
			}
			if ($this->options->transitionMerged((int)$option->getId(), $option->getStatus(), $mergeIntoId) !== 1) {
				throw new DomainException('state_conflict', 'The option state changed — reload and retry.', 409);
			}
			$this->carryVotes((int)$option->getQuestionId(), (int)$option->getId(), $mergeIntoId);
			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}

		$option->setMergedIntoOptionId($mergeIntoId);
		$option->setStatus('merged');
		$option->setUpdatedAt($now);
	}

	/**
	 * Re-key stored votes from a merged duplicate to its surviving target.
	 * Runs inside the survey write lock; both current and superseded answer
	 * rows are rewritten because aggregates and history must describe the
	 * same canonical option. Returns the number of answer rows changed.
	 */
	private function carryVotes(int $questionId, int $sourceId, int $targetId): int
	{
		if ($this->answers === null) {
			throw new DomainException('state_conflict', 'Vote carryover is unavailable.', 409);
		}
		$source = (string)$sourceId;
		$target = (string)$targetId;
		$changedRows = 0;
		foreach ($this->answers->listAllForQuestion($questionId) as $answer) {
			$value = json_decode($answer->getValueJson(), true);
			if (!is_array($value)) {
				continue;
			}
			$changed = false;

			if (isset($value['option_ids']) && is_array($value['option_ids'])) {
				$ids = [];
				$seen = [];
				foreach ($value['option_ids'] as $id) {
					$id = (string)$id;
					if ($id === $source) {
						$id = $target;
						$changed = true;
					}
					if (!isset($seen[$id])) {
						$seen[$id] = true;
						$ids[] = $id;
					}
				}
				if ($changed) {
					$value['option_ids'] = $ids;
				}
			}

			if (isset($value['votes']) && is_array($value['votes'])
				&& array_key_exists($source, $value['votes'])) {
				if (!array_key_exists($target, $value['votes'])) {
					$value['votes'][$target] = $value['votes'][$source];
				}
				unset($value['votes'][$source]);
				$changed = true;
			}

			if ($changed) {
				$this->answers->updateValue((int)$answer->getId(), (string)json_encode($value));
				$changedRows++;
			}
		}
		return $changedRows;
	}
}
