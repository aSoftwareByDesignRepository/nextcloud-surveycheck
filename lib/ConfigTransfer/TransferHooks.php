<?php

declare(strict_types=1);

/**
 * SurveyCheck wiring for the shared transfer engine.
 *
 *  - requireTransferAdmin gates on RoleService::isAppAdmin (uniform-404
 *    collapse happens in the controller).
 *  - validateValue/normalizeValue run the SAME rules the settings write
 *    path applies — an import grants no bypass.
 *  - createSafetySnapshot delegates to UpgradeBackupService (pre-replace
 *    snapshot, FS-2).
 */

namespace OCA\SurveyCheck\ConfigTransfer;

use OCA\SurveyCheck\Exception\DomainException;
use OCA\SurveyCheck\Service\AuditService;
use OCA\SurveyCheck\Service\ConfigService;
use OCA\SurveyCheck\Service\RoleService;
use OCA\SurveyCheck\Service\UpgradeBackupService;
use Psr\Log\LoggerInterface;

final class TransferHooks implements ConfigTransferHooks
{
	private const INT_KEYS = [
		'retention_months', 'reminder_max', 'invite_cap_free', 'link_cap_free',
	];

	private const BOOL_KEYS = [
		'public_links', 'identified_mode', 'external_invites', 'guest_page_branding',
		'embeds', 'ai_enabled', 'custom_themes', 'nojs_enabled',
	];

	public function __construct(
		private readonly ConfigService $config,
		private readonly RoleService $roles,
		private readonly UpgradeBackupService $backups,
		private readonly AuditService $audit,
		private readonly LoggerInterface $logger,
	) {
	}

	public function requireTransferAdmin(string $uid): void
	{
		if ($uid === '' || !$this->roles->isAppAdmin($uid)) {
			throw new DomainException('not_found', 'Not found.', 404);
		}
	}

	public function validateValue(string $key, string $value): ?string
	{
		try {
			$this->normalize($key, $value);
			return null;
		} catch (\InvalidArgumentException $e) {
			return $e->getMessage() !== '' ? $e->getMessage() : 'INVALID_VALUE';
		} catch (\Throwable) {
			return 'INVALID_VALUE';
		}
	}

	public function normalizeValue(string $key, string $value): string
	{
		try {
			return $this->normalize($key, $value);
		} catch (\Throwable) {
			return $value; // validateValue already rejected bad input
		}
	}

	/**
	 * Same rules as the settings write path — what lands in appconfig is
	 * byte-identical to what the admin API would have stored.
	 */
	private function normalize(string $key, string $value): string
	{
		return match (true) {
			in_array($key, self::BOOL_KEYS, true) => in_array($value, ['0', '1'], true)
				? $value
				: throw new \InvalidArgumentException('INVALID_BOOL'),
			in_array($key, self::INT_KEYS, true) => preg_match('/^\d+$/', $value) === 1
				? $value
				: throw new \InvalidArgumentException('INVALID_INT'),
			$key === 'access_mode' => in_array($value, ['open', 'restricted'], true)
				? $value
				: throw new \InvalidArgumentException('INVALID_ACCESS_MODE'),
			$key === 'reminder_offsets' => preg_match('/^\d+(,\d+)*$/', $value) === 1
				? $value
				: throw new \InvalidArgumentException('INVALID_OFFSETS'),
			default => $value,
		};
	}

	public function validateMirrored(array $keyValues): ?string
	{
		foreach ($keyValues as $k => $v) {
			$err = $this->validateValue((string)$k, (string)$v);
			if ($err !== null) {
				return $err;
			}
		}
		return null;
	}

	public function writeMirrored(array $keyValues): void
	{
		foreach ($keyValues as $k => $v) {
			$this->config->set((string)$k, $this->normalizeValue((string)$k, (string)$v));
		}
	}

	public function securityRelevantKeys(): array
	{
		return ['access_mode', 'access_groups', 'access_users', 'public_links',
			'identified_mode', 'external_invites', 'embeds', 'ai_enabled',
			'custom_themes', 'nojs_enabled', 'retention_months'];
	}

	public function createSafetySnapshot(string $reason): ?string
	{
		if (!$this->backups->hasDataToBackup()) {
			return null;
		}
		$result = $this->backups->createSnapshot('transfer-' . $reason);
		return (string)($result['id'] ?? '');
	}

	public function settingsSectionForKey(string $key): ?string
	{
		return $this->manifestSection($key);
	}

	public function auditEvent(string $action, string $actor, array $details): void
	{
		$this->audit->record('transfer.' . $action, $actor, null, [
			'key' => (string)($details['key'] ?? ''),
			'count' => (int)($details['count'] ?? 0),
			'direction' => (string)($details['direction'] ?? ''),
		]);
		$this->logger->info('surveycheck transfer ' . $action, ['details' => $details]);
	}

	private function manifestSection(string $key): ?string
	{
		return match (true) {
			str_starts_with($key, 'access') || $key === 'nojs_enabled' => 'access',
			in_array($key, ['public_links', 'identified_mode', 'external_invites',
				'guest_page_branding', 'embeds'], true) => 'surfaces',
			in_array($key, ['org_name', 'default_theme_id', 'custom_themes'], true) => 'appearance',
			in_array($key, ['retention_months', 'reminder_max', 'reminder_offsets'], true) => 'retention',
			str_ends_with($key, '_free') => 'license',
			$key === 'ai_enabled' => 'ai',
			default => null,
		};
	}
}
