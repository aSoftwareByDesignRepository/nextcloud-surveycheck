<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\Service;

use OCA\SurveyCheck\Db\AnswerMapper;
use OCA\SurveyCheck\Db\InvitationMapper;
use OCA\SurveyCheck\Db\ParticipationMapper;
use OCA\SurveyCheck\Db\QuestionMapper;
use OCA\SurveyCheck\Db\ResponseMapper;
use OCA\SurveyCheck\Db\Survey;
use OCA\SurveyCheck\Db\SurveyMapper;
use OCA\SurveyCheck\Db\SvcOptionMapper;
use OCA\SurveyCheck\Exception\ValidationException;

/**
 * Results engine (spec §10.4, MH-07): per-question aggregation, the n≥5
 * floor applied at EVERY layer (page, per-question, export — NN-02), the
 * participation matrix, turnout/quorum view.
 *
 * The floor is structural: aggregateQuestion returns an under_floor
 * marker — never partial data — when n < 5. Exports call the same path,
 * so a sub-5 survey can never leak a count in any artifact.
 */
class ResultsService
{
	public function __construct(
		private readonly ResponseMapper $responses,
		private readonly AnswerMapper $answers,
		private readonly QuestionMapper $questions,
		private readonly ParticipationMapper $participations,
		private readonly InvitationMapper $invitations,
		private readonly SvcOptionMapper $options,
		private readonly QuestionTypeRegistry $types,
		private readonly AclService $acl,
		private readonly SurveyMapper $surveys,
	) {
	}

	/**
	 * May this user see results at all? (visibility ladder §10.4)
	 */
	public function mayView(Survey $survey, string $uid, bool $hasSubmitted = false): bool
	{
		return match ($survey->getResultsVisibility()) {
			'owner' => $this->acl->atLeast($survey, $uid, 'owner'),
			'managers' => $this->acl->atLeast($survey, $uid, 'manager'),
			'participants' => $this->acl->atLeast($survey, $uid, 'viewer') || $hasSubmitted,
			'instance' => true,
			default => $this->acl->atLeast($survey, $uid, 'owner'),
		};
	}

	/**
	 * Full results authorization for a door-passed user: the ACL ladder
	 * OR — for 'participants' visibility — an actual answered/submitted
	 * participation. The submitted probe is an indexed single-row lookup
	 * (svc_part_uid_idx), populated lazily only when the ACL leg cannot
	 * decide — never a full scan, never populated for visibility tiers
	 * that do not need it.
	 */
	public function mayViewResults(Survey $survey, string $uid): bool
	{
		$visibility = $survey->getResultsVisibility();
		if ($visibility === 'participants'
			&& !$this->acl->atLeast($survey, $uid, 'viewer')) {
			return $this->mayView($survey, $uid,
				$this->participations->hasAnsweredForUser((int)$survey->getId(), $uid));
		}
		return $this->mayView($survey, $uid);
	}

	/**
	 * Aggregate one question across current (non-superseded) responses.
	 * n≥5 floor (NN-02): returns under_floor marker below the threshold —
	 * the caller renders "insufficient responses", never partial data.
	 * INTERNAL: the exact sub-floor count in this return value is only for
	 * service-layer floor decisions; public result arrays must null it.
	 *
	 * @return array<string,mixed>
	 */
	public function aggregateQuestion(int $questionId, array $currentResponseIds): array
	{
		$values = $this->questionValues($questionId, $currentResponseIds);
		$n = count($values);
		if ($n < QuestionTypeRegistry::AGGREGATION_FLOOR) {
			return ['under_floor' => true, 'n' => $n];
		}
		return ['under_floor' => false, 'n' => $n, 'values' => array_values($values)];
	}

	/**
	 * Valid, distinct, in-current-set answers for one question — keyed by
	 * response id so cross-survey merges cannot double-count.
	 *
	 * @return array<int,array>
	 */
	private function questionValues(int $questionId, array $currentResponseIds): array
	{
		$answerRows = $this->answers->listForQuestion($questionId, $currentResponseIds, 10_000);
		$current = array_fill_keys(array_map('intval', $currentResponseIds), true);
		$values = [];
		foreach ($answerRows as $row) {
			$id = (int)$row->getResponseId();
			if (!isset($current[$id]) || isset($values[$id])) {
				continue;
			}
			$v = json_decode((string)$row->getValueJson(), true);
			$data = is_array($v) ? array_diff_key($v, ['v' => true]) : [];
			if ($data !== [] && !array_is_list($data)) {
				$values[$id] = $v;
			}
		}
		return $values;
	}

	/**
	 * US-045 cross-survey aggregates — same-instrument questions matched by
	 * title+type, values merged across runs, floor on the UNION. A survey
	 * with 3 + another with 3 may aggregate (union n=6); each alone may not.
	 *
	 * @param list<Survey> $surveys
	 * @return array{questions:list<array<string,mixed>>}
	 */
	public function crossAggregate(array $surveys): array
	{
		$buckets = [];
		foreach ($surveys as $survey) {
			$ids = $this->currentResponseIds($survey);
			foreach ($this->questions->listForSurvey((int)$survey->getId()) as $q) {
				$type = $q->getType();
				if (!$this->types->isAnswered($type)) {
					continue;
				}
				$key = $q->getTitle() . '|' . $type;
				if (!isset($buckets[$key])) {
					$buckets[$key] = [
						'title' => $q->getTitle(), 'type' => $type,
						'payload' => json_decode((string)$q->getPayloadJson(), true) ?: [],
						'values' => [],
					];
				}
				$buckets[$key]['values'] += $this->questionValues((int)$q->getId(), $ids);
			}
		}
		$questions = [];
		foreach ($buckets as $b) {
			$n = count($b['values']);
			$questions[] = $n < QuestionTypeRegistry::AGGREGATION_FLOOR
				? ['title' => $b['title'], 'type' => $b['type'], 'suppressed' => true,
					'n' => null, 'aggregate' => null]
				: ['title' => $b['title'], 'type' => $b['type'], 'suppressed' => false,
					'n' => $n, 'aggregate' => $this->types->aggregate($b['type'], array_values($b['values']), $b['payload'])];
		}
		return ['questions' => $questions];
	}

	/**
	 * Full results payload for a survey — one entry per answered question.
	 *
	 * @return array{under_floor:bool,n:?int,per_question:array<int,array>,turnout:array<string,mixed>}
	 */
	public function resultsFor(Survey $survey): array
	{
		$currentIds = $this->currentResponseIds($survey);
		$n = count($currentIds);
		[$perQuestion, $questions] = $this->aggregateQuestions($survey, $currentIds);

		return [
			'under_floor' => $n < QuestionTypeRegistry::AGGREGATION_FLOOR,
			'n' => $n < QuestionTypeRegistry::AGGREGATION_FLOOR ? null : $n,
			'per_question' => $perQuestion,
			'questions' => $questions,
			'demographic_questions' => $this->demographicQuestions($survey),
			'turnout' => $this->turnout($survey),
		];
	}

	/** @return list<int> */
	private function currentResponseIds(Survey $survey): array
	{
		return array_map(
			static fn($r): int => (int)$r->getId(),
			$this->responses->listCurrentForSurvey((int)$survey->getId(), 100_000));
	}

	/**
	 * Choice-type questions flagged demographic — the only legal slice axes
	 * (US-046). Options are ballot-visible, so they are safe to expose here.
	 *
	 * @return list<array{id:int,title:string,type:string,options:list<array{id:string,text:string}>}>
	 */
	private function demographicQuestions(Survey $survey): array
	{
		$out = [];
		foreach ($this->questions->listForSurvey((int)$survey->getId()) as $q) {
			if ($q->getDemographic() !== 1
				|| !in_array($q->getType(), self::SLICEABLE_TYPES, true)) {
				continue;
			}
			$payload = json_decode((string)$q->getPayloadJson(), true) ?: [];
			$options = [];
			foreach ($payload['options'] ?? [] as $o) {
				$options[] = ['id' => (string)($o['id'] ?? ''), 'text' => (string)($o['text'] ?? '')];
			}
			if ($options !== []) {
				$out[] = ['id' => (int)$q->getId(), 'title' => $q->getTitle(),
					'type' => $q->getType(), 'options' => $options];
			}
		}
		return $out;
	}

	private const SLICEABLE_TYPES = ['single', 'multi', 'suggest_choice'];

	/**
	 * US-047 suggestion pool summary — per-option votes, seed/suggested
	 * source, moderation state, and the suggested→pending→approved→removed
	 * funnel. The suggester uid is exposed only on the identified tier.
	 *
	 * @return array{questions:list<array<string,mixed>>}
	 */
	public function poolSummary(Survey $survey): array
	{
		$currentIds = $this->currentResponseIds($survey);
		$identified = $survey->getTier() === 'identified';
		$questions = [];
		foreach ($this->questions->listForSurvey((int)$survey->getId()) as $q) {
			$type = $q->getType();
			if (!in_array($type, ['suggest_choice', 'suggest_schedule'], true)) {
				continue;
			}
			$qid = (int)$q->getId();
			$votes = [];
			$answerers = [];
			foreach ($this->answers->listForQuestion($qid, $currentIds, 100_000) as $row) {
				$v = json_decode((string)$row->getValueJson(), true);
				if (!is_array($v)) {
					continue;
				}
				$answerers[(int)$row->getResponseId()] = true;
				if ($type === 'suggest_choice') {
					foreach (array_map('strval', $v['option_ids'] ?? []) as $oid) {
						$votes[$oid] = ($votes[$oid] ?? 0) + 1;
					}
				} else {
					foreach (($v['votes'] ?? []) as $oid => $state) {
						if ($state === 'yes') {
							$votes[(string)$oid] = ($votes[(string)$oid] ?? 0) + 1;
						}
					}
				}
			}
			$votesSuppressed = count($answerers) < QuestionTypeRegistry::AGGREGATION_FLOOR;
			$options = [];
			$funnel = ['suggested' => 0, 'pending' => 0, 'approved' => 0, 'removed' => 0, 'merged' => 0];
			foreach ($this->options->listForQuestion($qid) as $o) {
				$status = (string)$o->getStatus();
				$funnel['suggested']++;
				if (isset($funnel[$status])) {
					$funnel[$status]++;
				}
				$entry = [
					'id' => (int)$o->getId(),
					'text' => $o->getText(),
					'date_value' => $o->getDateValue()?->format('Y-m-d'),
					'source' => $o->getSource(),
					'status' => $status,
					'pinned' => $o->getPinned() === 1,
					'votes' => $votesSuppressed ? null : ($votes[(string)$o->getId()] ?? 0),
				];
				if ($identified && $o->getProposedByPart() !== null) {
					$p = $this->participations->find($o->getProposedByPart());
					$entry['suggester'] = $p?->getRespondentUid();
				}
				$options[] = $entry;
			}
			$questions[] = ['id' => $qid, 'title' => $q->getTitle(), 'type' => $type,
				'votes_suppressed' => $votesSuppressed, 'funnel' => $funnel, 'options' => $options];
		}
		return ['questions' => $questions];
	}

	/**
	 * US-046 demographic slice — one axis only, never combinational; the n≥5
	 * floor re-applies to the slice. The slice question itself is excluded
	 * (its distribution is implied by the filter).
	 *
	 * @return array<string,mixed>
	 */
	public function slicedResultsFor(Survey $survey, int $sliceQuestionId, string $sliceOptionId): array
	{
		$axis = null;
		foreach ($this->demographicQuestions($survey) as $d) {
			if ($d['id'] === $sliceQuestionId) { $axis = $d; break; }
		}
		if ($axis === null) {
			throw ValidationException::field('slice_q', 'slice_question_invalid');
		}
		$currentIds = $this->currentResponseIds($survey);
		$current = array_fill_keys($currentIds, true);
		$subset = [];
		foreach ($this->answers->listForQuestion($sliceQuestionId, $currentIds, 100_000) as $row) {
			$rid = (int)$row->getResponseId();
			if (!isset($current[$rid]) || isset($subset[$rid])) {
				continue;
			}
			$v = json_decode((string)$row->getValueJson(), true);
			if (!is_array($v)) {
				continue;
			}
			$ids = array_map('strval',
				$v['option_ids'] ?? (isset($v['option_id']) ? [$v['option_id']] : []));
			if (in_array($sliceOptionId, $ids, true)) {
				$subset[$rid] = true;
			}
		}
		$subsetIds = array_keys($subset);
		[$perQuestion, $questions] = $this->aggregateQuestions(
			$survey, $subsetIds, $sliceQuestionId);
		$n = count($subsetIds);
		return [
			'under_floor' => $n < QuestionTypeRegistry::AGGREGATION_FLOOR,
			'n' => $n < QuestionTypeRegistry::AGGREGATION_FLOOR ? null : $n,
			'per_question' => $perQuestion,
			'questions' => $questions,
			'slice' => ['question_id' => $sliceQuestionId, 'option_id' => $sliceOptionId,
				'question_title' => $axis['title']],
		];
	}

	/**
	 * @return array{0:array<int,array>,1:list<array>}
	 */
	private function aggregateQuestions(Survey $survey, array $currentIds, ?int $skipQuestionId = null): array
	{
		$perQuestion = [];
		$questions = [];
		foreach ($this->questions->listForSurvey((int)$survey->getId()) as $q) {
			$type = $q->getType();
			if (!$this->types->isAnswered($type) || (int)$q->getId() === $skipQuestionId) {
				continue;
			}
			$agg = $this->aggregateQuestion((int)$q->getId(), $currentIds);
			if ($agg['under_floor']) {
				$perQuestion[(int)$q->getId()] = ['under_floor' => true, 'n' => null, 'type' => $type];
				$questions[] = ['id' => (int)$q->getId(), 'title' => $q->getTitle(),
					'type' => $type, 'suppressed' => true, 'aggregate' => null];
				continue;
			}
			$payload = json_decode((string)$q->getPayloadJson(), true) ?: [];
			$aggregate = $this->types->aggregate($type, $agg['values'], $payload);
			$perQuestion[(int)$q->getId()] = array_merge(
				['under_floor' => false, 'type' => $type], $aggregate);
			$questions[] = ['id' => (int)$q->getId(), 'title' => $q->getTitle(),
				'type' => $type, 'suppressed' => false, 'aggregate' => $aggregate,
				'option_labels' => $this->optionLabels($q, $payload)];
		}
		return [$perQuestion, $questions];
	}

	/**
	 * Ballot-visible labels for aggregate keys. Static choice types carry
	 * labels in the payload; dynamic suggestion pools carry them in svc_option.
	 * They are not response data, so exposing them does not weaken the n≥5 floor.
	 *
	 * @return array<string,string>
	 */
	private function optionLabels(\OCA\SurveyCheck\Db\Question $question, array $payload): array
	{
		$labels = [];
		foreach (($payload['options'] ?? []) as $option) {
			if (is_array($option) && isset($option['id'], $option['text'])) {
				$labels[(string)$option['id']] = (string)$option['text'];
			}
		}
		if (in_array($question->getType(), ['suggest_choice', 'suggest_schedule'], true)) {
			foreach ($this->options->listForQuestion((int)$question->getId()) as $option) {
				$label = $option->getDateValue()?->format('Y-m-d') ?? (string)$option->getText();
				if ($option->getDateValue() !== null && (string)$option->getText() !== '') {
					$label .= ' — ' . (string)$option->getText();
				}
				$labels[(string)$option->getId()] = $label;
			}
		}
		return $labels;
	}

	/**
	 * US-044 trend view — aggregates of prior runs of the same instrument
	 * (duplicates carry parent_survey_id). Matched by question title+type:
	 * each run has its own question ids. The n≥5 floor applies per run.
	 *
	 * @return array{root:int, runs:list<array<string,mixed>>}
	 */
	public function trendFor(Survey $survey): array
	{
		$root = $survey->getParentSurveyId() ?? (int)$survey->getId();
		$runs = [];
		foreach ($this->surveys->listRuns($root, (int)$survey->getId()) as $run) {
			$res = $this->resultsFor($run);
			$rows = [];
			foreach ($res['questions'] as $q) {
				$rows[$q['title'] . '|' . $q['type']] = $q['suppressed']
					? ['suppressed' => true]
					: ['suppressed' => false, 'aggregate' => $q['aggregate']];
			}
			$runs[] = [
				'survey_id' => (int)$run->getId(),
				'title' => $run->getTitle(),
				'created_at' => $run->getCreatedAt()->format(\DateTimeInterface::ATOM),
				'status' => $run->getStatus(),
				'n' => $res['n'],
				'rows' => $rows,
			];
		}
		return ['root' => $root, 'runs' => $runs];
	}

	/**
	 * Turnout & quorum view (MH-22): participation %, quorum met, winner
	 * declared — the "Abstimmung" semantics internal votes need.
	 *
	 * @return array<string,mixed>
	 */
	public function turnout(Survey $survey): array
	{
		$counts = $this->participations->statusCounts((int)$survey->getId());
		$total = array_sum($counts);
		$answered = $counts['answered'] ?? 0;
		$declined = $counts['declined'] ?? 0;
		$out = [
			'assigned' => $total,
			'answered' => $answered,
			'declined' => $declined,
			'pending' => $total - $answered - $declined,
			'participation_pct' => $total > 0 ? round(100 * $answered / $total, 1) : null,
			'quorum_met' => null,
		];
		if ($survey->getQuorumCount() !== null) {
			$out['quorum_met'] = $answered >= $survey->getQuorumCount();
			$out['quorum_count'] = $survey->getQuorumCount();
		}
		if ($survey->getQuorumPct() !== null) {
			$out['quorum_met'] = $total > 0 && (100 * $answered / $total) >= $survey->getQuorumPct();
			$out['quorum_pct'] = $survey->getQuorumPct();
		}
		return $out;
	}

	/**
	 * Participation matrix (manager tool — per-person answered status).
	 * BQ-8: always shows THAT someone answered, never WHAT.
	 *
	 * @return list<array<string,mixed>>
	 */
	public function participationMatrix(Survey $survey): array
	{
		$participations = $this->participations->listForSurvey((int)$survey->getId());
		$invitationIds = [];
		foreach ($participations as $p) {
			if ($p->getRefType() === 'invite' && $p->getRefId() !== null) {
				$invitationIds[] = (int)$p->getRefId();
			}
		}
		$invitationById = [];
		foreach ($this->invitations->listForIds($invitationIds) as $inv) {
			$invitationById[(int)$inv->getId()] = $inv;
		}

		$rows = [];
		foreach ($participations as $p) {
			if ($survey->getTier() === 'anonymous' && $p->getRefType() === 'invite') {
				// External invited respondents are transport-tracked so mail can be
				// delivered, but a per-row answer state would re-identify the ballot
				// against the owner-supplied mailing list. Anonymous matrices expose
				// aggregate turnout plus internal/open/code rows only (NN-01/BQ-8).
				continue;
			}
			$row = [
				'id' => (int)$p->getId(),
				'channel' => $p->getRefType(),
				'uid' => $p->getRespondentUid(), // null on invite/open/code rows (NN-06)
				'status' => $p->getStatus(),
				'wave' => $p->getWave(),
				'invited_at' => $p->getInvitedAt()?->format('c'),
				'answered_at' => $p->getAnsweredAt()?->format('c'),
				'reminded_count' => $p->getRemindedCount(),
				'email' => null,
				'invitation_id' => null,
				'delivery_status' => null,
			];
			if ($p->getRefType() === 'invite' && $p->getRefId() !== null) {
				$inv = $invitationById[(int)$p->getRefId()] ?? null;
				$row['invitation_id'] = (int)$p->getRefId();
				$row['delivery_status'] = $inv?->getStatus();
				// Tier honesty: identified/confidential managers may see the
				// delivery mailbox because invitation delivery is tier-bound;
				// anonymous carries channel/status only and never an address.
				if ($inv !== null && $survey->getTier() !== 'anonymous') {
					$row['email'] = $inv->getEmail();
				}
			}
			$rows[] = $row;
		}
		return $rows;
	}
}
