<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\Controller;

use OCA\SurveyCheck\Exception\DomainException;
use OCA\SurveyCheck\Exception\ValidationException;
use OCA\SurveyCheck\Service\AiService;
use OCA\SurveyCheck\Service\SurveyService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * AI assist — every route enqueues a job and returns its id (async;
 * AiJobWorker processes the queue). assertAllowed() is the single
 * gate: admin flag + license + per-survey consent + per-user/instance
 * daily caps.
 */
class AiApiController extends Controller
{
	use ApiTrait;

	public function __construct(
		string $appName,
		IRequest $request,
		private readonly IUserSession $userSession,
		private readonly AiService $ai,
		private readonly SurveyService $surveys,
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
	public function draftSurvey(): DataResponse
	{
		try {
			$this->ai->assertAllowed($this->uid());
			$prompt = $this->strParam('brief');
			if ($prompt === '') {
				throw ValidationException::field('brief', 'required');
			}
			return new DataResponse(['success' => true,
				'job_id' => $this->ai->draftSurvey($this->uid(), $prompt)]);
		} catch (\Throwable $e) {
			return $this->fail($e);
		}
	}

	#[NoAdminRequired]
	public function improve(): DataResponse
	{
		try {
			$this->ai->assertAllowed($this->uid());
			$texts = $this->request->getParam('question_texts', []);
			if (!is_array($texts) || $texts === []) {
				throw ValidationException::field('question_texts', 'required');
			}
			return new DataResponse(['success' => true,
				'job_id' => $this->ai->improve($this->uid(),
					array_values(array_map('strval', $texts)))]);
		} catch (\Throwable $e) {
			return $this->fail($e);
		}
	}

	#[NoAdminRequired]
	public function summarize(int $id): DataResponse
	{
		return $this->surveyJob($id, 'summarize');
	}

	#[NoAdminRequired]
	public function cluster(int $id): DataResponse
	{
		return $this->surveyJob($id, 'cluster');
	}

	private function surveyJob(int $id, string $kind): DataResponse
	{
		try {
			$s = $this->surveys->findForUser($id, $this->uid(), 'analyst');
			$this->ai->assertAllowed($this->uid(), $s);
			$questionId = $this->intParam('question_id');
			if ($questionId === null) {
				throw ValidationException::field('question_id', 'required');
			}
			$jobId = $kind === 'summarize'
				? $this->ai->summarize($this->uid(), $s, $questionId)
				: $this->ai->cluster($this->uid(), $s, $questionId);
			return new DataResponse(['success' => true, 'job_id' => $jobId]);
		} catch (\Throwable $e) {
			return $this->fail($e);
		}
	}

	#[NoAdminRequired]
	public function piiCheck(): DataResponse
	{
		try {
			$this->ai->assertAllowed($this->uid());
			$text = $this->strParam('text');
			if ($text === '') {
				throw ValidationException::field('text', 'required');
			}
			return new DataResponse(['success' => true,
				'job_id' => $this->ai->piiCheck($this->uid(), $text)]);
		} catch (\Throwable $e) {
			return $this->fail($e);
		}
	}

	#[NoAdminRequired]
	public function job(int $jobId): DataResponse
	{
		try {
			return new DataResponse(['success' => true,
				'job' => $this->ai->status($jobId, $this->uid())]);
		} catch (\Throwable $e) {
			return $this->fail($e);
		}
	}
}
