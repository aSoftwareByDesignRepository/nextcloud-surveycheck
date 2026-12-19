<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\Service;

use OCA\SurveyCheck\Exception\ValidationException;

/**
 * The §10.2 question-type contract: for each of the 12 types — payload
 * (author config) validation, answer-value validation, and aggregation.
 *
 * Every answer value is validated server-side against this contract at
 * submit — never trusted client-side. Malformed payloads are a defect
 * class, not user error (NN-class). `info` carries no answer at all.
 *
 * Answer storage shape: `{v: 1, ...}` — versioned (§10.2 rule c).
 */
class QuestionTypeRegistry
{
	/** Collection ceilings: every unbounded array an author controls would
	 *  otherwise multiply into ballots, POST bodies and aggregation cost. */
	public const MAX_OPTIONS_PER_QUESTION = 100;
	public const MAX_LIKERT_ROWS = 50;
	public const MAX_LIKERT_SCALE = 10;
	public const MAX_SEED_OPTIONS = 100;

	public const TYPES = [
		'single', 'multi', 'rating', 'nps', 'likert',
		'text_short', 'text_long', 'date',
		'suggest_choice', 'suggest_schedule',
		'info', 'consent',
	];

	/** Types that store an answer row at all (info is display-only). */
	public const ANSWERED_TYPES = [
		'single', 'multi', 'rating', 'nps', 'likert',
		'text_short', 'text_long', 'date',
		'suggest_choice', 'suggest_schedule', 'consent',
	];

	public const AGGREGATION_FLOOR = 5; // NN-02 — n≥5 everywhere incl. exports

	public function __construct(
		private readonly SanitizeService $sanitize,
	) {
	}

	public function isType(string $type): bool
	{
		return in_array($type, self::TYPES, true);
	}

	public function isAnswered(string $type): bool
	{
		return in_array($type, self::ANSWERED_TYPES, true);
	}

	/**
	 * Validate + normalize an author payload for a question type.
	 *
	 * @param array<string,mixed> $payload raw author config
	 * @return array<string,mixed> normalized payload (safe to store)
	 * @throws ValidationException
	 */
	public function normalizePayload(string $type, array $payload): array
	{
		return match ($type) {
			'single' => $this->normSingle($payload),
			'multi' => $this->normMulti($payload),
			'rating' => $this->normRating($payload),
			'nps' => $this->normNps($payload),
			'likert' => $this->normLikert($payload),
			'text_short' => $this->normTextShort($payload),
			'text_long' => $this->normTextLong($payload),
			'date' => $this->normDate($payload),
			'suggest_choice' => $this->normSuggest($payload, 'single|multi'),
			'suggest_schedule' => $this->normSuggest($payload, 'three_state'),
			'info' => $this->normInfo($payload),
			'consent' => $this->normConsent($payload),
			default => throw ValidationException::field('type', 'unknown_type'),
		};
	}

	/**
	 * Validate a submitted answer value against the type contract; returns
	 * the normalized `{v:1,…}` stored shape.
	 *
	 * @param array<string,mixed> $value raw answer value from the client
	 * @param array<string,mixed> $payload normalized question payload
	 * @param list<string> $approvedOptionIds for suggest_* types, approved pool ids
	 * @return array<string,mixed>
	 * @throws ValidationException
	 */
	public function normalizeAnswer(
		string $type,
		array $value,
		array $payload,
		array $approvedOptionIds = [],
	): array {
		$norm = match ($type) {
			'single' => $this->ansSingle($value, $payload),
			'multi' => $this->ansMulti($value, $payload),
			'rating' => $this->ansIntInRange($value, (int)$payload['min'], (int)$payload['max'], 'value'),
			'nps' => $this->ansIntInRange($value, 0, 10, 'value'),
			'likert' => $this->ansLikert($value, $payload),
			'text_short' => $this->ansText($value, (int)($payload['max_len'] ?? 500)),
			'text_long' => $this->ansText($value, (int)($payload['max_len'] ?? 5000)),
			'date' => $this->ansDate($value, $payload),
			'suggest_choice' => $this->ansSuggestChoice($value, $payload, $approvedOptionIds),
			'suggest_schedule' => $this->ansSuggestSchedule($value, $approvedOptionIds),
			'consent' => $this->ansConsent($value),
			default => throw ValidationException::field('answers', 'type_not_answered'),
		};
		$norm['v'] = 1;
		return $norm;
	}

	/**
	 * Aggregate a list of stored answer values (already JSON-decoded) for
	 * one question. Caller enforces the n≥5 floor BEFORE calling — this
	 * function assumes it may aggregate.
	 *
	 * @param list<array<string,mixed>> $answers
	 * @param array<string,mixed> $payload
	 * @return array<string,mixed>
	 */
	public function aggregate(string $type, array $answers, array $payload): array
	{
		return match ($type) {
			'single' => $this->aggChoice($answers, $payload, false),
			'multi' => $this->aggChoice($answers, $payload, true),
			'rating' => $this->aggNumeric($answers, (int)$payload['min'], (int)$payload['max']),
			'nps' => $this->aggNps($answers),
			'likert' => $this->aggLikert($answers, $payload),
			'text_short', 'text_long' => [
				'texts' => array_values(array_filter(array_map(
					static fn(array $a): ?string => isset($a['text']) ? (string)$a['text'] : null,
					$answers))),
				'count' => count($answers),
			],
			'date' => $this->aggDate($answers),
			'suggest_choice' => $this->aggChoice($answers, ['options' => []], true),
			'suggest_schedule' => $this->aggSchedule($answers, $payload),
			'consent' => [
				'granted' => count(array_filter($answers, static fn(array $a): bool => ($a['accepted'] ?? false) === true)),
				'count' => count($answers),
			],
			default => ['count' => count($answers)],
		};
	}

	// ── payload normalizers ─────────────────────────────────────────

	private function optionPool(array $payload): array
	{
		$options = $payload['options'] ?? null;
		if (!is_array($options) || $options === []) {
			throw ValidationException::field('options', 'options_required');
		}
		if (count($options) > self::MAX_OPTIONS_PER_QUESTION) {
			throw ValidationException::field('options', 'too_many');
		}
		$out = [];
		$seen = [];
		foreach ($options as $i => $opt) {
			if (!is_array($opt)) {
				throw ValidationException::field('options', 'option_invalid');
			}
			$id = isset($opt['id']) ? (string)$opt['id'] : 'o' . $i;
			if (isset($seen[$id]) || $id === '') {
				throw ValidationException::field('options', 'option_id_invalid');
			}
			$seen[$id] = true;
			$text = $this->sanitize->title((string)($opt['text'] ?? ''), 255);
			if ($text === '') {
				throw ValidationException::field('options', 'option_text_required');
			}
			$out[] = ['id' => $id, 'text' => $text];
		}
		if (count($out) < 1) {
			throw ValidationException::field('options', 'options_required');
		}
		return $out;
	}

	private function normSingle(array $p): array
	{
		return [
			'options' => $this->optionPool($p),
			'other_free_text' => ($p['other_free_text'] ?? false) === true,
			'render' => ($p['render'] ?? 'radio') === 'dropdown' ? 'dropdown' : 'radio',
		];
	}

	private function normMulti(array $p): array
	{
		$options = $this->optionPool($p);
		$min = max(0, (int)($p['min'] ?? 0));
		$max = isset($p['max']) ? (int)$p['max'] : count($options);
		$max = min($max, count($options));
		if ($max < 1 || $min > $max) {
			throw ValidationException::field('options', 'bounds_invalid');
		}
		return ['options' => $options, 'min' => $min, 'max' => $max];
	}

	private function normRating(array $p): array
	{
		$min = (int)($p['min'] ?? 1);
		$max = (int)($p['max'] ?? 5);
		if (!in_array($max, [5, 7, 10], true) || $min < 0 || $min >= $max) {
			throw ValidationException::field('max', 'rating_bounds');
		}
		$render = in_array(($p['render'] ?? 'stars'), ['stars', 'numbers'], true)
			? (string)($p['render'] ?? 'stars') : 'stars';
		return [
			'min' => $min, 'max' => $max, 'render' => $render,
			'labels' => [
				'low' => $this->sanitize->title((string)($p['labels']['low'] ?? ''), 80),
				'high' => $this->sanitize->title((string)($p['labels']['high'] ?? ''), 80),
			],
		];
	}

	private function normNps(array $p): array
	{
		return [
			'labels' => [
				'detractor' => $this->sanitize->title((string)($p['labels']['detractor'] ?? ''), 80),
				'promoter' => $this->sanitize->title((string)($p['labels']['promoter'] ?? ''), 80),
			],
		];
	}

	private function normLikert(array $p): array
	{
		$rows = $p['rows'] ?? null;
		$scale = $p['scale'] ?? null;
		if (!is_array($rows) || $rows === [] || !is_array($scale) || count($scale) < 2) {
			throw ValidationException::field('rows', 'likert_shape');
		}
		if (count($rows) > self::MAX_LIKERT_ROWS || count($scale) > self::MAX_LIKERT_SCALE) {
			throw ValidationException::field('rows', 'too_many');
		}
		$scaleOut = [];
		foreach ($scale as $i => $s) {
			$id = is_array($s) ? (string)($s['id'] ?? 's' . $i) : 's' . $i;
			$text = $this->sanitize->title((string)(is_array($s) ? ($s['text'] ?? '') : $s), 80);
			if ($text === '') {
				throw ValidationException::field('scale', 'scale_text_required');
			}
			$scaleOut[] = [
				'id' => $id, 'text' => $text,
				'weight' => is_array($s) ? (int)($s['weight'] ?? $i) : $i,
			];
		}
		$rowsOut = [];
		foreach ($rows as $i => $r) {
			$id = is_array($r) ? (string)($r['id'] ?? 'r' . $i) : 'r' . $i;
			$text = $this->sanitize->title((string)(is_array($r) ? ($r['text'] ?? '') : $r), 255);
			if ($text === '') {
				throw ValidationException::field('rows', 'row_text_required');
			}
			$rowsOut[] = ['id' => $id, 'text' => $text];
		}
		return ['rows' => $rowsOut, 'scale' => $scaleOut];
	}

	private function normTextShort(array $p): array
	{
		return [
			'max_len' => min(500, max(10, (int)($p['max_len'] ?? 500))),
			'placeholder' => $this->sanitize->title((string)($p['placeholder'] ?? ''), 120),
		];
	}

	private function normTextLong(array $p): array
	{
		return ['max_len' => min(5000, max(100, (int)($p['max_len'] ?? 5000)))];
	}

	private function normDate(array $p): array
	{
		$out = ['include_time' => ($p['include_time'] ?? false) === true];
		foreach (['min_date', 'max_date'] as $k) {
			if (isset($p[$k]) && is_string($p[$k]) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $p[$k])) {
				$out[$k] = $p[$k];
			}
		}
		return $out;
	}

	/**
	 * §10.8 suggest config. $voteModes constrains the allowed vote_mode —
	 * suggest_schedule is pinned to three_state.
	 */
	private function normSuggest(array $p, string $voteModes): array
	{
		$s = is_array($p['suggest'] ?? null) ? $p['suggest'] : [];
		$who = in_array(($s['who'] ?? 'internal'), ['internal', 'invited', 'open'], true)
			? (string)$s['who'] : 'internal';
		$moderation = in_array(($s['moderation'] ?? 'post'), ['pre', 'post'], true)
			? (string)$s['moderation'] : 'post';
		// NN-11: open-link suggestion polls force pre-moderation — enforced
		// at publish-time in SurveyService (it sees the link surface); the
		// payload carries the author's intent here.
		$voteMode = in_array(($s['vote_mode'] ?? 'single'), explode('|', $voteModes), true)
			? (string)$s['vote_mode'] : explode('|', $voteModes)[0];
		$seeds = [];
		if (count((array)($s['seed_options'] ?? [])) > self::MAX_SEED_OPTIONS) {
			throw ValidationException::field('seed_options', 'too_many');
		}
		foreach ((array)($s['seed_options'] ?? []) as $seed) {
			$t = $this->sanitize->suggestionText((string)$seed, 120);
			if ($t !== '') {
				$seeds[] = $t;
			}
		}
		return [
			'suggest' => [
				'who' => $who,
				'max_per_respondent' => min(10, max(1, (int)($s['max_per_respondent'] ?? 3))),
				'max_len' => min(255, max(10, (int)($s['max_len'] ?? 120))),
				'moderation' => $moderation,
				'show_suggester' => in_array(($s['show_suggester'] ?? 'tier'), ['never', 'tier'], true)
					? (string)($s['show_suggester'] ?? 'tier') : 'tier',
				'vote_mode' => $voteMode,
				'seed_options' => $seeds,
				'pin_seed' => ($s['pin_seed'] ?? true) === true,
			],
		];
	}

	private function normInfo(array $p): array
	{
		$md = (string)($p['markdown'] ?? '');
		return ['markdown' => $this->sanitize->plainText($md, 20_000)];
	}

	private function normConsent(array $p): array
	{
		$text = $this->sanitize->plainText((string)($p['text'] ?? ''), 2000);
		if ($text === '') {
			throw ValidationException::field('text', 'consent_text_required');
		}
		return ['text' => $text, 'required' => true];
	}

	// ── answer normalizers ──────────────────────────────────────────

	private function ansSingle(array $v, array $p): array
	{
		if (isset($v['other']) && $v['other'] !== '') {
			if (($p['other_free_text'] ?? false) !== true) {
				throw ValidationException::field('answers', 'other_not_allowed');
			}
			$t = $this->sanitize->plainText((string)$v['other'], 500);
			if ($t === '') {
				throw ValidationException::field('answers', 'answer_required');
			}
			return ['other' => $t];
		}
		$id = (string)($v['option_id'] ?? '');
		foreach ($p['options'] as $o) {
			if ($o['id'] === $id) {
				return ['option_id' => $id];
			}
		}
		throw ValidationException::field('answers', 'option_invalid');
	}

	private function ansMulti(array $v, array $p): array
	{
		$ids = $v['option_ids'] ?? null;
		if (!is_array($ids)) {
			throw ValidationException::field('answers', 'answer_required');
		}
		$valid = array_column($p['options'], 'id');
		$clean = [];
		foreach ($ids as $id) {
			$id = (string)$id;
			if (!in_array($id, $valid, true)) {
				throw ValidationException::field('answers', 'option_invalid');
			}
			$clean[$id] = true;
		}
		$n = count($clean);
		if ($n < (int)$p['min'] || $n > (int)$p['max']) {
			throw ValidationException::field('answers', 'count_out_of_bounds');
		}
		return ['option_ids' => array_keys($clean)];
	}

	/** @return array<string,int> */
	private function ansIntInRange(array $v, int $min, int $max, string $key): array
	{
		$raw = $v[$key] ?? null;
		if (!is_int($raw) && !(is_string($raw) && preg_match('/^\d+$/', $raw) === 1)) {
			throw ValidationException::field('answers', 'invalid_int');
		}
		$n = (int)$raw;
		if ($n < $min || $n > $max) {
			throw ValidationException::field('answers', 'value_out_of_range');
		}
		return [$key => $n];
	}

	private function ansLikert(array $v, array $p): array
	{
		$rowIds = array_column($p['rows'], 'id');
		$scaleIds = array_column($p['scale'], 'id');
		$answers = $v['rows'] ?? $v;
		if (!is_array($answers)) {
			throw ValidationException::field('answers', 'answer_required');
		}
		$out = [];
		foreach ($rowIds as $rowId) {
			$cell = $answers[$rowId] ?? null;
			if (!in_array($cell, $scaleIds, true)) {
				throw ValidationException::field('answers', 'likert_row_unanswered');
			}
			$out[$rowId] = $cell;
		}
		return ['rows' => $out];
	}

	private function ansText(array $v, int $maxLen): array
	{
		$t = $this->sanitize->plainText((string)($v['text'] ?? ''), $maxLen);
		if ($t === '') {
			throw ValidationException::field('answers', 'answer_required');
		}
		return ['text' => $t];
	}

	private function ansDate(array $v, array $p): array
	{
		$d = (string)($v['date'] ?? '');
		$withTime = ($p['include_time'] ?? false) === true;
		$re = $withTime ? '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/' : '/^\d{4}-\d{2}-\d{2}$/';
		if (preg_match($re, $d) !== 1) {
			throw ValidationException::field('answers', 'date_invalid');
		}
		$day = substr($d, 0, 10);
		if (isset($p['min_date']) && $day < $p['min_date']
			|| isset($p['max_date']) && $day > $p['max_date']) {
			throw ValidationException::field('answers', 'date_out_of_bounds');
		}
		return ['date' => $d];
	}

	private function ansSuggestChoice(array $v, array $payload, array $approvedIds): array
	{
		$ids = $v['option_ids'] ?? null;
		if (!is_array($ids) || $ids === []) {
			throw ValidationException::field('answers', 'answer_required');
		}
		$clean = [];
		foreach ($ids as $id) {
			$id = (string)$id;
			if (!in_array($id, $approvedIds, true)) {
				throw ValidationException::field('answers', 'option_invalid');
			}
			if (!in_array($id, $clean, true)) {
				$clean[] = $id; // list, not map: numeric-string ids must stay strings
			}
		}
		$count = count($clean);
		$voteMode = (string)(($payload['suggest'] ?? [])['vote_mode'] ?? 'multi');
		if ($voteMode === 'single' && $count !== 1) {
			throw ValidationException::field('answers', 'exactly_one_required');
		}
		// §10.8 documents multi as one-or-more picks from the approved pool.
		// The pool membership check above is the upper bound; this explicit
		// comparison keeps that contract fail-closed even if a future caller
		// passes a malformed pool containing duplicate ids.
		if ($voteMode !== 'single' && ($count < 1 || $count > count(array_unique($approvedIds)))) {
			throw ValidationException::field('answers', 'count_out_of_bounds');
		}
		return ['option_ids' => $clean];
	}

	private function ansSuggestSchedule(array $v, array $approvedIds): array
	{
		$votes = $v['votes'] ?? null;
		if (!is_array($votes) || $votes === []) {
			throw ValidationException::field('answers', 'answer_required');
		}
		$out = [];
		foreach ($votes as $optionId => $state) {
			$optionId = (string)$optionId;
			if (!in_array($optionId, $approvedIds, true)) {
				throw ValidationException::field('answers', 'option_invalid');
			}
			if (!in_array($state, ['yes', 'ifneeded', 'no'], true)) {
				throw ValidationException::field('answers', 'state_invalid');
			}
			$out[$optionId] = $state;
		}
		// Every shown approved option needs a state (US-048: three-state
		// ballot is complete or rejected, never a silent partial vote).
		if (array_diff($approvedIds, array_keys($out)) !== []) {
			throw ValidationException::field('answers', 'vote_incomplete');
		}
		return ['votes' => $out];
	}

	private function ansConsent(array $v): array
	{
		// api-security §4: form-encoded submissions arrive as strings —
		// "1"/"true"/"on" all mean consent; JSON submits arrive as bool.
		$accepted = filter_var($v['accepted'] ?? false,
			FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
		if ($accepted !== true) {
			throw ValidationException::field('answers', 'consent_required');
		}
		return ['accepted' => true];
	}

	// ── aggregators ─────────────────────────────────────────────────

	private function aggChoice(array $answers, array $payload, bool $multi): array
	{
		$counts = [];
		$others = [];
		foreach ($answers as $a) {
			foreach (($a['option_ids'] ?? (isset($a['option_id']) ? [$a['option_id']] : [])) as $id) {
				$counts[$id] = ($counts[$id] ?? 0) + 1;
			}
			if (isset($a['other'])) {
				$others[] = (string)$a['other'];
			}
		}
		$total = count($answers);
		$out = ['counts' => $counts, 'n' => $total];
		foreach ($counts as $id => $c) {
			$out['pct'][$id] = $total > 0 ? round(100 * $c / $total, 1) : 0.0;
		}
		if ($others !== []) {
			$out['others'] = $others;
		}
		if ($multi) {
			$combos = [];
			foreach ($answers as $a) {
				$ids = $a['option_ids'] ?? [];
				if (count($ids) > 1) {
					sort($ids);
					$key = implode('+', $ids);
					$combos[$key] = ($combos[$key] ?? 0) + 1;
				}
			}
			arsort($combos);
			$out['top_combinations'] = array_slice($combos, 0, 5, true);
		}
		return $out;
	}

	private function aggNumeric(array $answers, int $min, int $max): array
	{
		$values = array_values(array_filter(array_map(
			static fn(array $a): ?int => isset($a['value']) ? (int)$a['value'] : null, $answers)));
		$n = count($values);
		if ($n === 0) {
			return ['n' => 0, 'mean' => null, 'median' => null, 'histogram' => []];
		}
		sort($values);
		$hist = array_fill_keys(range($min, $max), 0);
		foreach ($values as $v) {
			$hist[$v] = ($hist[$v] ?? 0) + 1;
		}
		$median = $n % 2 === 1
			? $values[intdiv($n, 2)]
			: ($values[$n / 2 - 1] + $values[$n / 2]) / 2;
		return [
			'n' => $n,
			'mean' => round(array_sum($values) / $n, 2),
			'median' => $median,
			'histogram' => $hist,
		];
	}

	private function aggNps(array $answers): array
	{
		$values = array_values(array_filter(array_map(
			static fn(array $a): ?int => isset($a['value']) ? (int)$a['value'] : null, $answers)));
		$n = count($values);
		if ($n === 0) {
			return ['n' => 0, 'nps' => null, 'histogram' => []];
		}
		$promoters = count(array_filter($values, static fn(int $v): bool => $v >= 9));
		$detractors = count(array_filter($values, static fn(int $v): bool => $v <= 6));
		$hist = array_fill_keys(range(0, 10), 0);
		foreach ($values as $v) {
			$hist[$v]++;
		}
		return [
			'n' => $n,
			'nps' => (int)round(100 * ($promoters - $detractors) / $n),
			'promoters' => $promoters,
			'detractors' => $detractors,
			'passives' => $n - $promoters - $detractors,
			'histogram' => $hist,
		];
	}

	private function aggLikert(array $answers, array $payload): array
	{
		$weights = [];
		foreach ($payload['scale'] as $s) {
			$weights[$s['id']] = (int)$s['weight'];
		}
		$matrix = [];
		foreach ($payload['rows'] as $row) {
			$rowCounts = array_fill_keys(array_column($payload['scale'], 'id'), 0);
			$wSum = 0;
			$wN = 0;
			foreach ($answers as $a) {
				$cell = $a['rows'][$row['id']] ?? null;
				if ($cell !== null && array_key_exists($cell, $rowCounts)) {
					$rowCounts[$cell]++;
					$wSum += $weights[$cell];
					$wN++;
				}
			}
			$matrix[$row['id']] = [
				'counts' => $rowCounts,
				'mean' => $wN > 0 ? round($wSum / $wN, 2) : null,
			];
		}
		return ['n' => count($answers), 'matrix' => $matrix];
	}

	private function aggDate(array $answers): array
	{
		$hist = [];
		foreach ($answers as $a) {
			$d = (string)($a['date'] ?? '');
			if ($d !== '') {
				$day = substr($d, 0, 10);
				$hist[$day] = ($hist[$day] ?? 0) + 1;
			}
		}
		ksort($hist);
		return ['n' => count($answers), 'histogram' => $hist];
	}

	/**
	 * §10.8/US-048 winner math: yes counts 1, if_needed counts ½, no counts 0.
	 * Winner = max score; ties → earliest option wins (deterministic).
	 */
	private function aggSchedule(array $answers, array $payload = []): array
	{
		$scores = [];
		$tally = [];
		foreach ($answers as $a) {
			foreach (($a['votes'] ?? []) as $optionId => $state) {
				$tally[$optionId][$state] = ($tally[$optionId][$state] ?? 0) + 1;
				$scores[$optionId] = ($scores[$optionId] ?? 0.0)
					+ ($state === 'yes' ? 1.0 : ($state === 'ifneeded' ? 0.5 : 0.0));
			}
		}
		// US-048 tie-break: fewest "no", then earliest option position.
		$pos = array_flip(array_map(
			static fn($o): string => (string)(is_array($o) ? ($o['id'] ?? '') : $o),
			$payload['options'] ?? []));
		$winner = null;
		$best = -1.0;
		foreach ($scores as $optionId => $score) {
			$better = $score > $best;
			if ($score === $best && $winner !== null) {
				$noNew = $tally[$optionId]['no'] ?? 0;
				$noOld = $tally[$winner]['no'] ?? 0;
				$better = $noNew < $noOld
					|| ($noNew === $noOld
						&& ($pos[$optionId] ?? PHP_INT_MAX) < ($pos[$winner] ?? PHP_INT_MAX));
			}
			if ($better) {
				$best = $score;
				$winner = $optionId;
			}
		}
		return [
			'n' => count($answers),
			'tally' => $tally,
			'scores' => $scores,
			'winner_option_id' => $winner,
			'winner_score' => $best >= 0 ? $best : null,
		];
	}
}
