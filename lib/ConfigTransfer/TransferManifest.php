<?php

declare(strict_types=1);

/**
 * SurveyCheck transfer manifest — every appconfig key and every svc_* table
 * classified exactly once (gate: scripts/check-config-transfer-manifest.py).
 *
 * Config lives in appconfig behind ConfigService (validated writes) — keys
 * are class 'plain' and route through the engine's appconfig writer.
 *
 * Data NEVER crosses instances: ballots, participations, voting codes,
 * invitations, options-with-votes, drafts, outbox, idempotency, rate
 * buckets, form tokens — all are respondent data or operational state,
 * dead-or-worse on a target instance. Themes are the only transferable
 * catalog; surveys move as 'business' ONLY with their questions so a
 * test→prod transfer can carry a questionnaire shell (no respondents).
 */

namespace OCA\SurveyCheck\ConfigTransfer;

final class TransferManifest extends AbstractTransferManifest
{
	private const SCHEMA_VERSION = 1;

	public function schemaVersion(): int
	{
		return self::SCHEMA_VERSION;
	}

	/** @return array<string,array> */
	public function keys(): array
	{
		return self::normaliseKeys([
			// ── access door ──
			'access_mode' => ['class' => 'plain', 'security' => true, 'section' => 'access'],
			'access_groups' => ['class' => 'plain', 'security' => true,
				'refs' => ['kind' => 'gid_list_json'], 'section' => 'access'],
			'access_users' => ['class' => 'plain', 'security' => true,
				'refs' => ['kind' => 'uid_list_json'], 'section' => 'access'],

			// ── instance toggles (spec §3.3) ──
			'public_links' => ['class' => 'plain', 'security' => true, 'section' => 'surfaces'],
			'identified_mode' => ['class' => 'plain', 'security' => true, 'section' => 'surfaces'],
			'external_invites' => ['class' => 'plain', 'security' => true, 'section' => 'surfaces'],
			'guest_page_branding' => ['class' => 'plain', 'section' => 'surfaces'],
			'embeds' => ['class' => 'plain', 'security' => true, 'section' => 'surfaces'],
			'ai_enabled' => ['class' => 'plain', 'security' => true, 'section' => 'ai'],
			'custom_themes' => ['class' => 'plain', 'security' => true, 'section' => 'appearance'],
			'nojs_enabled' => ['class' => 'plain', 'security' => true, 'section' => 'access'],

			// ── org + retention ──
			'org_name' => ['class' => 'plain', 'section' => 'appearance'],
			'default_theme_id' => ['class' => 'plain', 'section' => 'appearance'],
			'retention_months' => ['class' => 'plain', 'security' => true, 'section' => 'retention'],
			'reminder_max' => ['class' => 'plain', 'section' => 'retention'],
			'reminder_offsets' => ['class' => 'plain', 'section' => 'retention'],

			// ── free-tier caps (spec §12) ──
			'invite_cap_free' => ['class' => 'plain', 'section' => 'license'],
			'link_cap_free' => ['class' => 'plain', 'section' => 'license'],

			// ── license material — instance-bound, never exported ──
			'license_key' => 'env',
			'license_signature' => 'env',

			// ── internal bookkeeping — never transferred ──
			'uninstall_repair_pass' => 'internal',
			'upgrade_backup_last_snapshot_id' => 'internal',
			'upgrade_backup_max_snapshots' => 'internal',
			'transfer_receipts' => 'internal',
			'transfer_last_import_at' => 'internal',
			'transfer_job_state' => 'internal',
		]);
	}

	/** @return array<string,array> */
	public function tables(): array
	{
		return self::normaliseTables([
			// ══ transferable: questionnaire shells + theme catalog ══
			'svc_survey' => ['class' => 'business', 'strategy' => 'upsert-natural-key',
				'natural_key' => ['title', 'owner_uid'], 'uid_ref' => ['owner_uid']],
			'svc_question' => ['class' => 'business', 'strategy' => 'upsert-natural-key',
				'natural_key' => ['survey_id', 'ord'], 'depends_on' => ['svc_survey'],
				'fk' => ['survey_id' => 'svc_survey']],
			'svc_theme' => ['class' => 'catalog', 'strategy' => 'upsert-natural-key',
				'natural_key' => ['name', 'scope'], 'uid_ref' => ['created_by']],
			'svc_alert_rule' => ['class' => 'business', 'strategy' => 'upsert-natural-key',
				'natural_key' => ['kind', 'rule_json'], 'uid_ref' => ['created_by']],
			'svc_trigger' => ['class' => 'business', 'strategy' => 'upsert-natural-key',
				'natural_key' => ['survey_id', 'source_app', 'source_event'], 'depends_on' => ['svc_survey'],
				'fk' => ['survey_id' => 'svc_survey']],
			'svc_panel' => ['class' => 'catalog', 'strategy' => 'upsert-natural-key',
				'natural_key' => ['name']],
			'svc_panel_member' => ['class' => 'business', 'strategy' => 'upsert-natural-key',
				'natural_key' => ['panel_id', 'email_norm'], 'depends_on' => ['svc_panel'],
				'fk' => ['panel_id' => 'svc_panel'], 'uid_ref_nullable' => ['user_uid']],
			'svc_survey_acl' => ['class' => 'business', 'strategy' => 'upsert-natural-key',
				'natural_key' => ['survey_id', 'grantee_type', 'grantee_id'], 'depends_on' => ['svc_survey'],
				'fk' => ['survey_id' => 'svc_survey'], 'uid_ref' => ['granted_by']],

			// ══ NEVER TRANSFER — respondent data / operational state ══
			// Ballots and their answers: production data, and anonymous-tier
			// rows are meaningless without the participation context.
			'svc_response' => ['class' => 'internal'],
			'svc_answer' => ['class' => 'internal'],
			// Identity + delivery spine (tokens hashed instance-bound).
			'svc_participation' => ['class' => 'internal'],
			'svc_assignment' => ['class' => 'internal'],
			'svc_invitation' => ['class' => 'internal'],
			'svc_sharelink' => ['class' => 'internal'],
			'svc_votecode' => ['class' => 'internal'],
			// Suggestion pool carries votes/attribution — not portable shells.
			'svc_option' => ['class' => 'internal'],
			'svc_draft' => ['class' => 'internal'],
			'svc_optout' => ['class' => 'internal'],
			'svc_outcome' => ['class' => 'internal'],
			// Mail + trigger + AI operational state.
			'svc_outbox' => ['class' => 'internal'],
			'svc_trigevent' => ['class' => 'internal'],
			'svc_aijob' => ['class' => 'internal'],
			// Idempotency / rate / form-token plumbing.
			'svc_idem' => ['class' => 'internal'],
			'svc_rate' => ['class' => 'internal'],
			'svc_formtoken' => ['class' => 'internal'],

			// ══ hash-chained audit journal — a log, never transferred ══
			'svc_audit' => ['class' => 'log'],
		]);
	}
}
