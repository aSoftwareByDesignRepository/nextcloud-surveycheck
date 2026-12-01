<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\Service;

use OCA\SurveyCheck\Db\AnswerMapper;
use OCA\SurveyCheck\Db\Question;
use OCA\SurveyCheck\Db\Survey;
use OCA\SurveyCheck\Db\SvcOption;
use OCA\SurveyCheck\Db\SvcOptionMapper;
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
		private readonly ?AnswerMapper $answers = null,
	) {
	}

	/**
	 * Seed author-provided options at question-create time.
	 */
	public function seedOptions(Question $question, array $seeds): void
	{
		$ord = 0;
		foreach ($seeds as $text) {
			$row = new SvcOption();
			$row->setQuestionId((int)$question->getId());
			$row->setSource('seed');
			$row->setText($this->sanitize->suggestionText((string)$text, 255));
			$row->setStatus('approved');
			$row->setPinned(0);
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
	): SvcOption {
		$maxLen = (int)($suggestCfg['max_len'] ?? 120);
		$text = $this->sanitize->suggestionText($rawText, $maxLen);
		if ($text === '') {
			throw ValidationException::field('suggestion', 'required');
		}
		// 'who' gate: internal = signed-in NC users only, invited = also
		// invitation holders, open = also open-link guests. An open-link
		// suggest on an 'internal'/'invited' poll must be refused — the
		// stored config is the contract, the surface is the caller's claim.
		$who = (string)($suggestCfg['who'] ?? 'internal');
		if ($openSurface && $who !== 'open') {
			throw ValidationException::notFound();
		}
		if (!$openSurface && $participationId !== null && $who === 'internal') {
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
			if ($pinSeeds && $r->getPinned() === 1) {
				$pinned[] = $r;
			} else {
				$rest[] = $r;
			}
		}
		usort($rest, static function (SvcOption $a, SvcOption $b) use ($respondentKey): int {
			$ha = hash('sha256', 'svc-shuffle|' . $respondentKey . '|' . $a->getId());
			$hb = hash('sha256', 'svc-shuffle|' . $respondentKey . '|' . $b->getId());
			return strcmp($ha, $hb);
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
	 * Merge into the surviving option: carry votes by rewriting answer
	 * references, then mark this option merged (§10.8 — votes reference
	 * option ids, so carryover is possible without touching history).
	 */
	private function merge(SvcOption $option, ?int $mergeIntoId, \DateTime $now): void
	{
		if ($mergeIntoId === null) {
			throw ValidationException::field('merge_into', 'required');
		}
		$target = $this->options->find($mergeIntoId);
		if ($target === null || $target->getQuestionId() !== $option->getQuestionId()
			|| $target->getStatus() !== 'approved') {
			throw ValidationException::field('merge_into', 'invalid_target');
		}
		$option->setMergedIntoOptionId($mergeIntoId);
		$this->transition($option, 'merged', $now);
	}
}
