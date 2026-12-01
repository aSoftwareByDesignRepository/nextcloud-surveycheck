<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\Service;

use OCA\SurveyCheck\Db\AiJobMapper;
use OCP\TaskProcessing\IManager as ITaskManager;
use OCP\TaskProcessing\Task;
use OCP\TaskProcessing\TaskTypes\TextToText;

/**
 * Drains the svc_aijob queue via the instance's configured TaskProcessing
 * provider. Runs synchronously inside the background job — claims are
 * atomic so two cron ticks cannot double-run a job.
 */
class AiWorker
{
	private const APP_ID = 'surveycheck';

	public static function run(AiJobMapper $jobs, ?ITaskManager $tasks): int
	{
		if ($tasks === null || !$tasks->hasProviders()) {
			return 0;
		}
		$ran = 0;
		foreach ($jobs->listQueued(5) as $job) {
			// Atomic claim — a second worker tick sees the row as running
			// and skips it.
			if ($jobs->claim((int)$job->getId()) !== 1) {
				continue;
			}
			try {
				$payload = json_decode((string)$job->getPayloadJson(), true) ?: [];
				$task = new Task(
					TextToText::ID,
					['input' => self::promptFor((string)$job->getKind(), $payload)],
					self::APP_ID,
					$job->getCreatedBy(),
					'svc-aijob-' . $job->getId());
				$done = $tasks->runTask($task);
				$jobs->finish((int)$job->getId(), 'done',
					(string)json_encode($done->getOutput() ?? [], JSON_THROW_ON_ERROR),
					null,
					new \DateTime('now', new \DateTimeZone('UTC')));
			} catch (\Throwable $e) {
				$jobs->finish((int)$job->getId(), 'failed', null,
					substr($e->getMessage(), 0, 500),
					new \DateTime('now', new \DateTimeZone('UTC')));
			}
			$ran++;
		}
		return $ran;
	}

	/**
	 * Strict payload→prompt mapping — the ONLY data the provider sees is
	 * what the caller put in the allowlisted payload (never whole tables).
	 */
	private static function promptFor(string $kind, array $payload): string
	{
		return match ($kind) {
			'draft_survey' => "Draft a survey as JSON {title, questions:[{type,title,required,payload}]} "
				. "for this brief: " . (string)($payload['prompt'] ?? ''),
			'improve_questions' => "Improve these survey questions for clarity and neutrality; "
				. "return JSON {suggestions:[{index,text}]}: "
				. json_encode($payload['questions'] ?? []),
			'summarize_texts' => "Summarize recurring themes in these free-text answers "
				. "(do not quote individuals): " . json_encode($payload['texts'] ?? []),
			'cluster_suggestions' => "Cluster these suggestions into themes; "
				. "return JSON {clusters:[{label,items}]}: "
				. json_encode($payload['texts'] ?? []),
			'pii_check' => "List any personal data (names, emails, phone numbers, IDs) in this text "
				. "as JSON {findings:[{type,snippet}]}: " . (string)($payload['text'] ?? ''),
			default => (string)($payload['prompt'] ?? ''),
		};
	}
}
