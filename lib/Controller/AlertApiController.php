<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\Controller;

use OCA\SurveyCheck\Db\AlertRule;
use OCA\SurveyCheck\Db\AlertRuleMapper;
use OCA\SurveyCheck\Exception\DomainException;
use OCA\SurveyCheck\Exception\ValidationException;
use OCA\SurveyCheck\Service\AuditService;
use OCA\SurveyCheck\Service\SurveyService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * Owner alert-rule CRUD (US-063). Rules are manager-level survey settings;
 * evaluation stays in AlertService — this controller only validates and
 * persists configuration.
 */
class AlertApiController extends Controller
{
	use ApiTrait;

	private const KINDS = ['response_rate', 'moderation_queue'];

	public function __construct(
		string $appName,
		IRequest $request,
		private readonly IUserSession $userSession,
		private readonly SurveyService $surveys,
		private readonly AlertRuleMapper $rules,
		private readonly AuditService $audit,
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
			return new DataResponse(['success' => false, 'error' => $e->getErrorCode(),
				'message' => $e->getErrorCode() === 'not_found' ? 'Not found.' : $e->getMessage(),
				'fields' => $e->getFields()],
				$e->getErrorCode() === 'not_found' ? Http::STATUS_NOT_FOUND : Http::STATUS_BAD_REQUEST);
		}
		if ($e instanceof DomainException) {
			return new DataResponse(['success' => false, 'error' => $e->errorCode,
				'message' => $e->getMessage(), 'fields' => []], $e->httpStatus);
		}
		throw $e;
	}

	#[NoAdminRequired]
	public function index(int $id): DataResponse
	{
		try {
			$s = $this->surveys->findForUser($id, $this->uid(), 'manager');
			$out = [];
			foreach ($this->rules->listForSurvey((int)$s->getId()) as $rule) {
				$out[] = $this->serialize($rule);
			}
			return new DataResponse(['success' => true, 'rules' => $out]);
		} catch (\Throwable $e) {
			return $this->fail($e);
		}
	}

	#[NoAdminRequired]
	public function save(int $id): DataResponse
	{
		try {
			$s = $this->surveys->findForUser($id, $this->uid(), 'manager');
			$ruleId = $this->intParam('rule_id');
			$rule = null;
			if ($ruleId !== null) {
				$rule = $this->rules->find($ruleId);
				if ($rule === null || $rule->getSurveyId() !== (int)$s->getId()) {
					throw ValidationException::notFound();
				}
			} else {
				$rule = new AlertRule();
				$rule->setSurveyId((int)$s->getId());
				$rule->setCreatedBy($this->uid());
				$rule->setCreatedAt(new \DateTime('now', new \DateTimeZone('UTC')));
			}

			$kind = $this->strParam('kind');
			if (!in_array($kind, self::KINDS, true)) {
				throw ValidationException::field('kind', 'kind_invalid');
			}
			$threshold = $this->intParam('threshold');
			// response_rate is a percent (1–100); moderation_queue is a queue
			// LENGTH — capping it at 100 would make larger backlogs
			// unconfigurable (semantics verified against AlertService).
			$maxThreshold = $kind === 'response_rate' ? 100 : 100000;
			if ($threshold === null || $threshold < 1 || $threshold > $maxThreshold) {
				throw ValidationException::field('threshold', 'threshold_invalid');
			}
			$daysLeft = $this->intParam('days_left');
			if ($kind === 'response_rate' && ($daysLeft === null || $daysLeft < 1 || $daysLeft > 60)) {
				throw ValidationException::field('days_left', 'days_left_invalid');
			}
			if ($kind === 'moderation_queue') {
				$daysLeft = null;
			}

			$rule->setKind($kind);
			$rule->setThresholdNum($threshold);
			$rule->setDaysLeft($daysLeft);
			$rule->setChannel('mail');
			$rule->setActive($this->boolParam('active', true) ? 1 : 0);
			$rule = $ruleId === null ? $this->rules->insert($rule) : $this->rules->update($rule);
			$this->audit->record($ruleId === null ? 'alert_rule.create' : 'alert_rule.update',
				$this->uid(), (int)$s->getId(), ['kind' => $kind]);
			return new DataResponse(['success' => true, 'rule' => $this->serialize($rule)]);
		} catch (\Throwable $e) {
			return $this->fail($e);
		}
	}

	#[NoAdminRequired]
	public function destroy(int $id, int $ruleId): DataResponse
	{
		try {
			$s = $this->surveys->findForUser($id, $this->uid(), 'manager');
			$rule = $this->rules->find($ruleId);
			if ($rule === null || $rule->getSurveyId() !== (int)$s->getId()) {
				throw ValidationException::notFound();
			}
			$this->rules->deleteById($ruleId);
			$this->audit->record('alert_rule.delete', $this->uid(), (int)$s->getId(), []);
			return new DataResponse(['success' => true]);
		} catch (\Throwable $e) {
			return $this->fail($e);
		}
	}

	/** @return array<string,mixed> */
	private function serialize(AlertRule $rule): array
	{
		return [
			'id' => (int)$rule->getId(),
			'kind' => $rule->getKind(),
			'threshold' => $rule->getThresholdNum(),
			'days_left' => $rule->getDaysLeft(),
			'channel' => $rule->getChannel(),
			'active' => $rule->getActive() === 1,
			'last_fired_key' => $rule->getLastFiredKey(),
		];
	}
}
