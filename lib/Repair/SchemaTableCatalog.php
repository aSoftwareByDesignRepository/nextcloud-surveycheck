<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud DB-Standards (auto-generated)
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Tables that must exist after surveycheck's current migrations ran —
 * every table ever created minus those intentionally dropped by later
 * migrations. Schema-repair (Ensure*Schema) and schema-readiness probes
 * use EXPECTED_TABLES; uninstall drop lists use UninstallDropTables::TABLES
 * (which deliberately keeps dropped legacy tables for complete cleanup).
 *
 * Regenerate via:
 *     php scripts/check-nextcloud-db-standards.php sync-uninstall --app=surveycheck
 */
namespace OCA\SurveyCheck\Repair;

final class SchemaTableCatalog
{
	/** @var list<string> */
	public const EXPECTED_TABLES = [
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

	/** @var list<string> tables dropped intentionally by later migrations */
	public const DROPPED_LEGACY_TABLES = [

	];
}
