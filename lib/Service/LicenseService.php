<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\Service;

use OCA\SurveyCheck\Codec\Svc2ProductWireCodec;
use OCA\SurveyCheck\Db\ParticipationMapper;
use OCA\SurveyCheck\Db\ShareLinkMapper;
use OCA\SurveyCheck\Db\SurveyAclMapper;
use OCA\SurveyCheck\Db\SurveyMapper;
use OCP\IGroupManager;
use OCP\IUserManager;

/**
 * SVC2 license gate (spec §13.2).
 *
 * Free tier remains intact: internal surveys/assignments/reminders,
 * suggestion polls and moderation, voting codes, basic results and CSV/ODS
 * export stay ungated. Paid capabilities are checked at action boundaries,
 * never as UI hints. Unknown capability keys fail closed.
 */
class LicenseService
{
	public const FREE_LINK_CAP = 1;
	public const FREE_EXTERNAL_MONTHLY_CAP = 100;

	/** Paid-only capability keys. */
	public const CAP_EXTERNAL_INVITES = 'external_invites';
	public const CAP_UNLIMITED_LINKS = 'unlimited_links';
	public const CAP_CUSTOM_THEMES = 'custom_themes';
	public const CAP_AI = 'ai';
	public const CAP_REPORTS = 'reports';
	public const CAP_TRIGGERS = 'triggers';
	public const CAP_EMBEDS = 'embeds';
	public const CAP_SCHEDULED_SENDOUT = 'scheduled_sendout';
	public const CAP_PILOT_SENDOUT = 'pilot_sendout';
	public const CAP_COLLABORATION = 'collaboration';
	public const CAP_QR_POSTERS = 'qr_posters';
	public const CAP_PANELS = 'panels';

	public const PAID_CAPS = [
		self::CAP_EXTERNAL_INVITES,
		self::CAP_UNLIMITED_LINKS,
		self::CAP_CUSTOM_THEMES,
		self::CAP_AI,
		self::CAP_REPORTS,
		self::CAP_TRIGGERS,
		self::CAP_EMBEDS,
		self::CAP_SCHEDULED_SENDOUT,
		self::CAP_PILOT_SENDOUT,
		self::CAP_COLLABORATION,
		self::CAP_QR_POSTERS,
		self::CAP_PANELS,
	];

	private string $lastApplyError = '';
	private bool $decodedLoaded = false;
	/** @var array{payload: array<string,mixed>, payloadBytes: string, payloadB64: string, signatureB64: string}|null */
	private ?array $decodedCache = null;

	public function __construct(
		private readonly ConfigService $config,
		private readonly ShareLinkMapper $linkMapper,
		private readonly ParticipationMapper $participationMapper,
		private readonly Svc2ProductWireCodec $codec,
		private readonly SurveyMapper $surveyMapper,
		private readonly SurveyAclMapper $aclMapper,
		private readonly IUserManager $userManager,
		private readonly IGroupManager $groupManager,
		private readonly CircleService $circles,
	) {
	}

	public function getLastApplyErrorCode(): string
	{
		return $this->lastApplyError;
	}

	/**
	 * Validate and persist a pasted wire key. The full key is stored as a
	 * sensitive app value; the legacy split signature slot is deliberately
	 * cleared because SVC2 is a self-contained signed wire format.
	 */
	public function applyLicenseKey(string $wireKey): bool
	{
		$this->lastApplyError = '';
		$wireKey = Svc2ProductWireCodec::normalizeWireKey($wireKey);
		$error = $this->codec->classifyApplyError($wireKey);
		if ($error !== '') {
			$this->lastApplyError = $error;
			return false;
		}
		$this->config->setSensitive('license_key', $wireKey);
		$this->config->set('license_signature', '');
		$this->invalidateCache();
		return true;
	}

	public function clearLicense(): void
	{
		$this->config->delete('license_key');
		$this->config->delete('license_signature');
		$this->invalidateCache();
	}

	public function isPaid(): bool
	{
		$decoded = $this->decodedLicense();
		return $decoded !== null && $this->isDateValid($decoded['payload']);
	}

	/** Capability gate: the ACTION-side check (spec §13.2). */
	public function allows(string $capability): bool
	{
		if (!in_array($capability, self::PAID_CAPS, true)) {
			return false;
		}
		return $this->isPaid();
	}

	/** Licensed author/manager seats; zero when no valid license is active. */
	public function seatLimit(): int
	{
		if (!$this->isPaid()) {
			return 0;
		}
		$decoded = $this->decodedLicense();
		return max(0, (int)($decoded['payload']['authorManagerSeats'] ?? 0));
	}

	/**
	 * License-page status shape. Returns null when no key is stored.
	 *
	 * @return array<string,mixed>|null
	 */
	public function licenseStatus(): ?array
	{
		$wire = trim($this->config->get('license_key'));
		if ($wire === '') {
			return null;
		}
		$decoded = $this->decodedLicense();
		if ($decoded === null) {
			return [
				'active' => false,
				'cryptographicallyValid' => false,
				'dateValid' => true,
				'validUntil' => '',
				'customerId' => '',
			];
		}
		$payload = $decoded['payload'];
		$dateValid = $this->isDateValid($payload);
		return [
			'active' => $dateValid,
			'cryptographicallyValid' => true,
			'dateValid' => $dateValid,
			'validUntil' => (string)($payload['validUntil'] ?? ''),
			'customerId' => (string)($payload['customerId'] ?? ''),
			'seats' => (int)($payload['authorManagerSeats'] ?? 0),
			// `tier` is optional in the SVC2 payload (edu/standard SKUs) —
			// a missing key must never raise an undefined-key error.
			'tier' => (string)($payload['tier'] ?? ''),
		];
	}

	/**
	 * Never the full key: a short non-reversible hint so admins can tell
	 * two keys apart in support conversations (spec §13.2 license page).
	 */
	public function keyHint(): string
	{
		$wire = trim($this->config->get('license_key'));
		if ($wire === '') {
			return '';
		}
		return '…' . substr($wire, -4);
	}

	/**
	 * Distinct uids holding an author/manager seat right now (spec §13.2:
	 * "a seat = a distinct user holding an author/manager capability
	 * grant"). Counted seats:
	 *
	 *  - every survey owner (owning a survey IS the author capability)
	 *  - direct user grants at ACL level `manager`
	 *  - group grants at ACL level `manager`, expanded live — members
	 *    leaving the group stop counting immediately
	 *
	 * Deliberately NOT counted: respondents, viewer/analyst/moderator
	 * grantees, guests, deleted users and dissolved groups (they cannot
	 * exercise anything). App admins are not auto-counted: their
	 * break-glass owner-equivalence is administrative, not an author
	 * grant — an admin who actually owns a survey or holds a manager
	 * grant is counted through those rows.
	 *
	 * @param int|null $aclOverrideSurveyId when set, the stored ACL rows of
	 *        this survey are replaced by $aclOverrideGrants — lets the ACL
	 *        write path evaluate the prospective seat set BEFORE writing.
	 * @param list<array{type:string,id:string,level:string}>|null $aclOverrideGrants
	 * @return list<string> sorted distinct uids
	 */
	public function seatHolders(?int $aclOverrideSurveyId = null, ?array $aclOverrideGrants = null): array
	{
		$holders = [];
		foreach ($this->surveyMapper->listOwnerUids() as $uid) {
			if ($this->userManager->userExists($uid)) {
				$holders[$uid] = true;
			}
		}
		$grants = [];
		foreach ($this->aclMapper->listManagerGrants() as $row) {
			if ($aclOverrideSurveyId !== null && (int)$row->getSurveyId() === $aclOverrideSurveyId) {
				continue;
			}
			$grants[] = [
				'type' => $row->getGranteeType(),
				'id' => $row->getGranteeId(),
			];
		}
		if ($aclOverrideSurveyId !== null && $aclOverrideGrants !== null) {
			foreach ($aclOverrideGrants as $g) {
				if ((string)($g['level'] ?? '') !== 'manager') {
					continue;
				}
				$grants[] = [
					'type' => (string)($g['type'] ?? ''),
					'id' => (string)($g['id'] ?? ''),
				];
			}
		}
		foreach ($grants as $g) {
			if ($g['type'] === 'user') {
				if ($g['id'] !== '' && $this->userManager->userExists($g['id'])) {
					$holders[$g['id']] = true;
				}
			} elseif ($g['type'] === 'group') {
				$group = $this->groupManager->get($g['id']);
				if ($group !== null) {
					foreach ($group->getUsers() as $user) {
						$holders[$user->getUID()] = true;
					}
				}
			} elseif ($g['type'] === 'circle') {
				// Live circle expansion (§3.2d/§13.2): a seat appears when the
				// user joins and disappears when they leave; unresolved circles
				// fail inert rather than inventing seats.
				foreach ($this->circles->localUserIdsInCircle($g['id']) ?? [] as $uid) {
					$holders[$uid] = true;
				}
			}
		}
		$out = array_keys($holders);
		sort($out);
		return $out;
	}

	/**
	 * Live N/M meter for the license page (spec §13.2).
	 *
	 * @return array{used:int,limit:int,holders:list<string>,atCap:bool}
	 */
	public function seatUsage(): array
	{
		$holders = $this->seatHolders();
		$limit = $this->seatLimit();
		return [
			'used' => count($holders),
			'limit' => $limit,
			'holders' => $holders,
			'atCap' => count($holders) >= $limit,
		];
	}

	/** @return array<string,mixed>|null */
	public function payload(): ?array
	{
		return $this->decodedLicense()['payload'] ?? null;
	}

	public function atLinkCap(): bool
	{
		if ($this->isPaid()) {
			return false;
		}
		return $this->linkMapper->countLive() >= self::FREE_LINK_CAP;
	}

	public function externalResponsesThisMonth(): int
	{
		return $this->participationMapper->countExternalThisMonth();
	}

	public function atExternalCap(): bool
	{
		if ($this->isPaid()) {
			return false;
		}
		return $this->externalResponsesThisMonth() >= self::FREE_EXTERNAL_MONTHLY_CAP;
	}

	/**
	 * @return array{payload: array<string,mixed>, payloadBytes: string, payloadB64: string, signatureB64: string}|null
	 */
	private function decodedLicense(): ?array
	{
		if ($this->decodedLoaded) {
			return $this->decodedCache;
		}
		$this->decodedLoaded = true;
		$this->decodedCache = null;
		$wire = trim($this->config->get('license_key'));
		if ($wire === '') {
			return null;
		}
		$this->decodedCache = $this->codec->parseAndVerify($wire);
		return $this->decodedCache;
	}

	/** @param array<string,mixed> $payload */
	private function isDateValid(array $payload): bool
	{
		$validUntil = (string)($payload['validUntil'] ?? '');
		return $validUntil !== ''
			&& Svc2ProductWireCodec::isValidOn($validUntil, (new \DateTimeImmutable('today'))->format('Y-m-d'));
	}

	private function invalidateCache(): void
	{
		$this->decodedLoaded = false;
		$this->decodedCache = null;
	}
}
