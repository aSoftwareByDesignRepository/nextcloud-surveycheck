<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\Controller;

use OCA\SurveyCheck\Exception\DomainException;
use OCA\SurveyCheck\Exception\ValidationException;
use OCA\SurveyCheck\Service\LicenseService;
use OCA\SurveyCheck\Service\RoleService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * License API (spec §13.2) — status/apply/remove behind the dedicated
 * App-Admin role. The full license key is write-only: responses carry at
 * most a 4-character tail hint, never the key itself. Unauthorized callers
 * get the same NOT_FOUND payload as unknown routes (api-security §1).
 *
 * SurveyCheck deliberately has no companion/mobile app (spec §13.1), so
 * there are no device-seat endpoints here — the seat meter counts
 * author/manager capability holders derived from survey ownership and
 * manager-level ACL grants.
 */
class LicenseController extends Controller
{
	use ApiTrait;

	public function __construct(
		string $appName,
		IRequest $request,
		private readonly IUserSession $userSession,
		private readonly RoleService $roles,
		private readonly LicenseService $license,
	) {
		parent::__construct($appName, $request);
	}

	private function uid(): string
	{
		return $this->userSession->getUser()?->getUID() ?? '';
	}

	private function requireAdmin(): void
	{
		if (!$this->roles->isAppAdmin($this->uid())) {
			throw ValidationException::notFound();
		}
	}

	private function fail(\Throwable $e): DataResponse
	{
		if ($e instanceof ValidationException) {
			return new DataResponse([
				'ok' => false, 'success' => false, 'error' => $e->getErrorCode(),
				'message' => $e->getErrorCode() === 'not_found' ? 'Not found.' : $e->getMessage(),
				'fields' => $e->getFields(),
			], $e->getErrorCode() === 'not_found' ? Http::STATUS_NOT_FOUND : Http::STATUS_BAD_REQUEST);
		}
		if ($e instanceof DomainException) {
			return new DataResponse([
				'ok' => false, 'success' => false, 'error' => $e->errorCode,
				'message' => $e->getMessage(), 'fields' => [],
			], $e->httpStatus);
		}
		throw $e;
	}

	/**
	 * Compose the license-page status payload. Shape is stable for the
	 * shared license page JS: `ok` + `license` (null when no key stored),
	 * `capabilities`, live seat meter and free-tier usage.
	 *
	 * @return array<string,mixed>
	 */
	private function statusPayload(): array
	{
		$status = $this->license->licenseStatus();
		$capabilities = [];
		foreach (LicenseService::PAID_CAPS as $cap) {
			$capabilities[$cap] = $this->license->allows($cap);
		}
		return [
			'ok' => true,
			'success' => true,
			'paid' => $this->license->isPaid(),
			'license' => $status,
			'keyHint' => $status !== null ? $this->license->keyHint() : '',
			'capabilities' => $capabilities,
			'seats' => $this->license->seatUsage(),
			'freeTier' => [
				'linkCap' => LicenseService::FREE_LINK_CAP,
				'externalMonthlyCap' => LicenseService::FREE_EXTERNAL_MONTHLY_CAP,
				'externalUsedThisMonth' => $this->license->externalResponsesThisMonth(),
				'atLinkCap' => $this->license->atLinkCap(),
				'atExternalCap' => $this->license->atExternalCap(),
			],
		];
	}

	#[NoAdminRequired]
	public function status(): DataResponse
	{
		try {
			$this->requireAdmin();
			return new DataResponse($this->statusPayload());
		} catch (\Throwable $e) {
			return $this->fail($e);
		}
	}

	/**
	 * Apply a pasted SVC2 wire key. Validation errors come back as the
	 * codec's stable classifyApplyError codes (invalid_format,
	 * invalid_signature, invalid_payload, no_products, expired) on the
	 * `licenseKey` field — the page renders them inline (api-security §5).
	 */
	#[NoAdminRequired]
	public function apply(): DataResponse
	{
		try {
			$this->requireAdmin();
			$key = $this->strParam('licenseKey');
			if ($key === '') {
				// UI/legacy aliases.
				$key = $this->strParam('license_key');
			}
			if ($key === '') {
				$key = $this->strParam('key');
			}
			if (trim($key) === '') {
				throw ValidationException::field('licenseKey', 'required');
			}
			if (!$this->license->applyLicenseKey($key)) {
				throw ValidationException::field('licenseKey', $this->license->getLastApplyErrorCode() !== ''
					? $this->license->getLastApplyErrorCode() : 'invalid_format');
			}
			return new DataResponse($this->statusPayload());
		} catch (\Throwable $e) {
			return $this->fail($e);
		}
	}

	#[NoAdminRequired]
	public function remove(): DataResponse
	{
		try {
			$this->requireAdmin();
			$this->license->clearLicense();
			return new DataResponse($this->statusPayload());
		} catch (\Throwable $e) {
			return $this->fail($e);
		}
	}
}
