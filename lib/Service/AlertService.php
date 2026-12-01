<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\Service;

use OCA\SurveyCheck\Db\AlertRule;
use OCA\SurveyCheck\Db\AlertRuleMapper;
use OCA\SurveyCheck\Db\Survey;
use OCA\SurveyCheck\Db\SvcOptionMapper;

/**
 * Owner alert rules (NH-17): threshold rules evaluated hourly —
 * response_rate (below N% with days_left window), moderation_queue
 * (pending suggestions ≥ N). `last_fired_key` = dedupe/day key so a
 * rule can only nag once per day, never hourly.
 */
class AlertService
{
	public function __construct(
		private readonly AlertRuleMapper $rules,
		private readonly ResultsService $results,
		private readonly SvcOptionMapper $options,
		private readonly OutboxService $outbox,
		private readonly AuditService $audit,
	) {
	}

	public function evaluate(AlertRule $rule, ?Survey $survey): void
	{
		if ($survey === null || $rule->getActive() !== 1) {
			return;
		}
		$today = gmdate('Ymd');
		if ($rule->getLastFiredKey() === $today) {
			return; // daily dedupe — one nag per day max
		}
		$threshold = (float)($rule->getThresholdNum() ?? 0);
		$fire = false;
		$detail = '';

		if ($rule->getKind() === 'response_rate') {
			$t = $this->results->turnout($survey);
			$pct = (float)($t['participation_pct'] ?? 0);
			$fire = $t['assigned'] > 0 && $pct < $threshold;
			$detail = 'participation ' . $pct . '% below ' . $threshold . '%';
		} elseif ($rule->getKind() === 'moderation_queue') {
			$pending = count($this->options->listPendingForSurvey((int)$survey->getId()));
			$fire = $pending >= $threshold && $threshold > 0;
			$detail = $pending . ' suggestions awaiting moderation';
		}
		if (!$fire) {
			return;
		}
		$this->outbox->enqueue(OutboxService::KIND_NOTIFY, '', [
			'survey_id' => (int)$survey->getId(),
			'to_uid' => $survey->getOwnerUid(),
			'subject' => 'Alert: ' . $survey->getTitle(),
			'body' => 'Alert rule fired — ' . $detail,
		], 'alert:' . $rule->getId() . ':' . $today);
		$rule->setLastFiredKey($today);
		$this->rules->update($rule);
		$this->audit->record('alert.fire', 'system', (int)$survey->getId(),
			['rule' => $rule->getKind(), 'threshold' => (string)$threshold]);
	}
}
