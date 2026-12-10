<?php

declare(strict_types=1);

/**
 * Tables and app-data paths included in pre-update upgrade backups.
 *
 * SPDX-FileCopyrightText: 2026 Nextcloud DB-Standards (auto-generated)
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Regenerate via:
 *     php scripts/sync-upgrade-backup.php --app=surveycheck
 */
namespace OCA\SurveyCheck\Service;

final class UpgradeBackupCatalog
{
	public const APP_ID = 'surveycheck';

	public const FORMAT_VERSION = 1;

	public const APPDATA_ROOT = 'upgrade-backups';

	/** @var list<string> App-data folder names (under appdata_<instance>/surveycheck/) to include in snapshots. */
	public const APPDATA_FOLDERS = [

	];

	public const CONFIG_MAX_SNAPSHOTS = 'upgrade_backup_max_snapshots';

	public const CONFIG_LAST_SNAPSHOT_ID = 'upgrade_backup_last_snapshot_id';

	public const DEFAULT_MAX_SNAPSHOTS = 5;

	public const MAX_SNAPSHOTS_LIMIT = 20;

	/** @var list<string> */
	public const BACKUP_TABLES = [
		'svc_aijob',
		'svc_alert_rule',
		'svc_answer',
		'svc_assignment',
		'svc_audit',
		'svc_draft',
		'svc_formtoken',
		'svc_idem',
		'svc_invitation',
		'svc_option',
		'svc_optout',
		'svc_outbox',
		'svc_outcome',
		'svc_panel',
		'svc_panel_member',
		'svc_participation',
		'svc_question',
		'svc_rate',
		'svc_response',
		'svc_sharelink',
		'svc_survey',
		'svc_survey_acl',
		'svc_theme',
		'svc_trigevent',
		'svc_trigger',
		'svc_votecode',
	];

	/** @var list<string> */
	public const RESTORE_TABLE_ORDER = [
		'svc_theme',
		'svc_panel',
		'svc_survey',
		'svc_question',
		'svc_assignment',
		'svc_invitation',
		'svc_sharelink',
		'svc_votecode',
		'svc_participation',
		'svc_response',
		'svc_answer',
		'svc_option',
		'svc_draft',
		'svc_optout',
		'svc_outcome',
		'svc_survey_acl',
		'svc_trigger',
		'svc_trigevent',
		'svc_aijob',
		'svc_outbox',
		'svc_alert_rule',
		'svc_panel_member',
		'svc_audit',
		'svc_idem',
		'svc_rate',
		'svc_formtoken',
	];

	public static function isBackupTable(string $table): bool
	{
		return in_array($table, self::BACKUP_TABLES, true);
	}

	public static function clampMaxSnapshots(int $requested): int
	{
		return max(1, min(self::MAX_SNAPSHOTS_LIMIT, $requested));
	}

	/**
	 * @return list<string>
	 */
	public static function existingBackupTables(callable $tableExists): array
	{
		$existing = [];
		foreach (self::BACKUP_TABLES as $table) {
			if ($tableExists($table)) {
				$existing[] = $table;
			}
		}

		return $existing;
	}

	/**
	 * @param list<string> $presentTables
	 * @return list<string>
	 */
	public static function sortedRestoreTables(array $presentTables): array
	{
		$present = array_fill_keys($presentTables, true);
		$ordered = [];
		foreach (self::RESTORE_TABLE_ORDER as $table) {
			if (isset($present[$table])) {
				$ordered[] = $table;
			}
		}

		foreach ($presentTables as $table) {
			if (!in_array($table, $ordered, true)) {
				$ordered[] = $table;
			}
		}

		return $ordered;
	}
}
