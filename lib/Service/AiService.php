<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\Service;

use OCA\SurveyCheck\Db\AiJob;
use OCA\SurveyCheck\Db\AiJobMapper;
use OCA\SurveyCheck\Db\ResponseMapper;
use OCA\SurveyCheck\Db\Survey;
use OCA\SurveyCheck\Exception\DomainException;
use OCP\TaskProcessing\IManager as ITaskManager;
use OCP\TaskProcessing\Task;

/**
 * AI assist (spec §12.5): license + role double-gate on every call,
 * anonymous-tier default-off (explicit per-survey ai_allowed + ack
 * required), aggregate-only payloads, n≥5 floor for summarize/cluster —
 * an AI call can never read sub-5 data or raw respondent text it isn't
 * allowed to see.
 *
 * Unlicensed callers get 403 license_required — stable code, never a
 * fake-success (wire contract §12.5).
 */
class AiService
{
	public const KIND_DRAFT = 'draft_survey';
	public const KIND_IMPROVE = 'improve_questions';
	public const KIND_SUMMARIZE = 'summarize_texts';
	public const KIND_CLUSTER = 'cluster_suggestions';
	public const KIND_PII = 'pii_check';

	private const MIN_N = 5;

	/** Spec §12.5 budgets — per-user 50 AI jobs/day, instance-wide 500/day. */
	public const USER_DAILY_BUDGET = 50;
	public const INSTANCE_DAILY_BUDGET = 500;

	public function __construct(
		private readonly AiJobMapper $jobs,
		private readonly LicenseService $license,
		private readonly ConfigService $config,
		private readonly RoleService $roles,
		private readonly ResultsService $results,
		private readonly ResponseMapper $responses,
		private readonly AuditService $audit,
		private readonly ?ITaskManager $taskManager = null,
	) {
	}

	/**
	 * The gate every AI entry point runs FIRST — license, instance toggle,
	 * role, and for survey-bound calls the per-survey ai_allowed flag with
	 * its ack trail.
	 *
	 * @throws DomainException license_required|ai_disabled|forbidden
	 */
	public function assertAllowed(string $uid, ?Survey $survey = null): void
	{
		if (!$this->config->getBool('ai_enabled')) {
			throw new DomainException('ai_disabled', 'AI assist is disabled on this instance.', 403);
		}
		if (!$this->license->allows(LicenseService::CAP_AI)) {
			throw new DomainException('license_required', 'AI assist requires a SurveyCheck license.', 403);
		}
		if ($this->taskManager === null || !$this->taskManager->hasProviders()) {
			throw new DomainException('ai_disabled', 'No AI provider is configured on this instance.', 403);
		}
		if (!$this->roles->canAuthor($uid)) {
			throw new DomainException('forbidden', 'Not allowed.', 403);
		}
		if ($survey !== null && $survey->getAiAllowed() !== 1) {
			throw new DomainException(
				'ai_not_allowed',
				'AI assist is off for this survey — the owner must enable it explicitly (anonymous tier stays off by default).',
				403);
		}
	}

	/**
	 * Draft a survey from a prompt (payload = the prompt only).
	 */
	public function draftSurvey(string $uid, string $prompt): int
	{
		$this->assertAllowed($uid);
		return $this->enqueue(self::KIND_DRAFT, $uid, null, ['prompt' => mb_substr($prompt, 0, 4000)]);
	}

	/**
	 * Improve question wording — payload is the question text allowlist,
	 * never respondent data.
	 */
	public function improve(string $uid, array $questionTexts): int
	{
		$this->assertAllowed($uid);
		$clean = array_map(static fn($t): string => mb_substr((string)$t, 0, 1000), array_slice($questionTexts, 0, 50));
		return $this->enqueue(self::KIND_IMPROVE, $uid, null, ['questions' => $clean]);
	}

	/**
	 * Summarize free-text answers — aggregate-only + n≥5 floor: below the
	 * floor the call refuses (the AI never sees sub-5 verbatim text).
	 */
	public function summarize(string $uid, Survey $survey, int $questionId): int
	{
		$this->assertAllowed($uid, $survey);
		$agg = $this->results->aggregateQuestion($questionId, $this->currentIds($survey));
		if (($agg['n'] ?? 0) < self::MIN_N) {
			throw new DomainException('ai_floor', 'Too few responses to summarize (n<5).', 422);
		}
		$texts = array_slice($agg['values'] ?? [], 0, 200);
		return $this->enqueue(self::KIND_SUMMARIZE, $uid, (int)$survey->getId(), [
			'question_id' => $questionId,
			'texts' => array_map(static fn($v): string => (string)($v['text'] ?? ''), $texts),
		]);
	}

	/** Cluster suggestions/free texts (NH-13) — same floor. */
	public function cluster(string $uid, Survey $survey, int $questionId): int
	{
		$this->assertAllowed($uid, $survey);
		$agg = $this->results->aggregateQuestion($questionId, $this->currentIds($survey));
		if (($agg['n'] ?? 0) < self::MIN_N) {
			throw new DomainException('ai_floor', 'Too few responses to cluster (n<5).', 422);
		}
		return $this->enqueue(self::KIND_CLUSTER, $uid, (int)$survey->getId(), [
			'question_id' => $questionId,
			'texts' => array_map(static fn($v): string => (string)($v['text'] ?? $v['other'] ?? ''), $agg['values'] ?? []),
		]);
	}

	/** PII check on authored content before publish. */
	public function piiCheck(string $uid, string $text): int
	{
		$this->assertAllowed($uid);
		return $this->enqueue(self::KIND_PII, $uid, null, ['text' => mb_substr($text, 0, 8000)]);
	}

	/**
	 * Spec §12.5 budget gate: current UTC day counters, checked immediately
	 * before the insert so the read-then-write window is as small as the
	 * schema allows (no counter table / unique constraint without a
	 * migration — concurrent bursts within that window may overshoot the
	 * cap marginally, never silently bypass it).
	 *
	 * @throws DomainException ai_budget_user|ai_budget_instance (429 + Retry-After to next UTC midnight)
	 */
	private function assertBudget(string $uid, \DateTime $now): void
	{
		$dayStart = (clone $now)->setTime(0, 0, 0);
		$retryAfter = $this->secondsUntilNextUtcDay($now);
		if ($this->jobs->countTodayByUser($uid, $dayStart) >= self::USER_DAILY_BUDGET) {
			throw new DomainException(
				'ai_budget_user',
				'Daily AI budget reached (' . self::USER_DAILY_BUDGET . ' jobs/day) — resets at midnight UTC.',
				429,
				$retryAfter);
		}
		if ($this->jobs->countToday($dayStart) >= self::INSTANCE_DAILY_BUDGET) {
			throw new DomainException(
				'ai_budget_instance',
				'The instance AI budget for today is exhausted — resets at midnight UTC.',
				429,
				$retryAfter);
		}
	}

	private function secondsUntilNextUtcDay(\DateTime $now): int
	{
		$midnight = (clone $now)->setTime(0, 0, 0)->modify('+1 day');
		return max(1, $midnight->getTimestamp() - $now->getTimestamp());
	}

	private function enqueue(string $kind, string $uid, ?int $surveyId, array $payload): int
	{
		$now = new \DateTime('now', new \DateTimeZone('UTC'));
		$this->assertBudget($uid, $now);
		$job = new AiJob();
		$job->setKind($kind);
		$job->setSurveyId($surveyId);
		$job->setPayloadJson((string)json_encode($payload, JSON_THROW_ON_ERROR));
		$job->setStatus('queued');
		$job->setCreatedBy($uid);
		$job->setCreatedAt($now);
		$job = $this->jobs->insert($job);
		$this->audit->record('ai.enqueue', $uid, $surveyId, ['kind' => $kind]);
		return (int)$job->getId();
	}

	/** @return list<int> current (non-superseded) response ids */
	private function currentIds(Survey $survey): array
	{
		return array_map(
			static fn($r): int => (int)$r->getId(),
			$this->responses->listCurrentForSurvey((int)$survey->getId(), 100_000));
	}

	/**
	 * Job status for the UI poller — ownership checked by job.created_by.
	 *
	 * @return array{status:string,result:?array,error:?string}
	 */
	public function status(int $jobId, string $uid): array
	{
		$job = $this->jobs->find($jobId);
		if ($job === null || $job->getCreatedBy() !== $uid) {
			throw \OCA\SurveyCheck\Exception\ValidationException::notFound();
		}
		return [
			'status' => $job->getStatus(),
			'result' => $job->getResultJson() !== null
				? (json_decode((string)$job->getResultJson(), true) ?: null) : null,
			'error' => $job->getError(),
		];
	}

	/**
	 * Worker entry — processes the queue (called by AiJob background job).
	 */
	public function processQueue(): int
	{
		return \OCA\SurveyCheck\Service\AiWorker::run($this->jobs, $this->taskManager);
	}
}
