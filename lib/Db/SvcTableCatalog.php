<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\Db;

final class SvcTableCatalog
{
	/**
	 * Every table this app has ever created (uninstall DROP IF EXISTS target list).
	 * Kept in sync by the DB-standards linter (sync-uninstall).
	 *
	 * @var list<string>
	 */
	public const TABLES = [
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

	/**
	 * Tables intentionally dropped by later migrations (excluded from presence check).
	 *
	 * @var list<string>
	 */
	public const DROPPED_LEGACY_TABLES = [
	];

	/**
	 * @return list<string>
	 */
	public static function requiredTables(): array
	{
		$dropped = array_fill_keys(self::DROPPED_LEGACY_TABLES, true);
		$out = [];
		foreach (self::TABLES as $table) {
			if (!isset($dropped[$table])) {
				$out[] = $table;
			}
		}
		return $out;
	}
}
