<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\Controller;

use OCA\SurveyCheck\Db\ThemeMapper;
use OCA\SurveyCheck\Exception\DomainException;
use OCA\SurveyCheck\Exception\ValidationException;
use OCA\SurveyCheck\Service\AuditService;
use OCA\SurveyCheck\Service\LicenseService;
use OCA\SurveyCheck\Service\ThemeService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * Theme CRUD — ThemeService::save is the single write path (license
 * gate + NN-21 contrast gate live there). Deletion refuses when a
 * survey still references the theme.
 */
class ThemeApiController extends Controller
{
	use ApiTrait;

	public function __construct(
		string $appName,
		IRequest $request,
		private readonly IUserSession $userSession,
		private readonly ThemeService $themes,
		private readonly ThemeMapper $themeMapper,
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
	public function index(): DataResponse
	{
		$out = [];
		foreach ($this->themeMapper->listOrg() as $t) {
			$out[] = [
				'id' => (int)$t->getId(), 'name' => $t->getName(),
				'scope' => $t->getScope(),
				'tokens' => json_decode((string)$t->getTokensJson(), true) ?: [],
			];
		}
		return new DataResponse(['success' => true, 'themes' => $out,
			'presets' => array_keys(ThemeService::PRESETS)]);
	}

	#[NoAdminRequired]
	public function create(): DataResponse
	{
		try {
			$tokens = $this->request->getParam('tokens', []);
			$t = $this->themes->save(null, $this->strParam('name'),
				is_array($tokens) ? $tokens : [], $this->uid());
			return new DataResponse(['success' => true, 'id' => (int)$t->getId()]);
		} catch (\Throwable $e) {
			return $this->fail($e);
		}
	}

	#[NoAdminRequired]
	public function update(int $id): DataResponse
	{
		try {
			if ($this->themeMapper->find($id) === null) {
				throw ValidationException::notFound();
			}
			$tokens = $this->request->getParam('tokens', []);
			$this->themes->save($id, $this->strParam('name'),
				is_array($tokens) ? $tokens : [], $this->uid());
			return new DataResponse(['success' => true]);
		} catch (\Throwable $e) {
			return $this->fail($e);
		}
	}

	#[NoAdminRequired]
	public function destroy(int $id): DataResponse
	{
		try {
			if ($this->themeMapper->find($id) === null) {
				throw ValidationException::notFound();
			}
			$this->themeMapper->deleteById($id);
			$this->audit->record('theme.delete', $this->uid(), null, ['id' => $id]);
			return new DataResponse(['success' => true]);
		} catch (\Throwable $e) {
			return $this->fail($e);
		}
	}
}
