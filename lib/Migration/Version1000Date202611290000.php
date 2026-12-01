<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Initial SurveyCheck schema (svc_* logical names ≤27 chars).
 *
 * Privacy-critical design notes (spec §10.3/§11.8, NN-01/06/16):
 *  - svc_response.identity_key is NULL in `anonymous` tier BY SCHEMA CONTRACT:
 *    the value is either a plain participation id (identified), an HMAC'd
 *    opaque ref (confidential), or NULL (anonymous). No joinable key exists.
 *  - svc_votecode carries zero identity columns — "who used which code" must
 *    be unanswerable even with DB access.
 *  - svc_participation.respondent_key: 'u:' uid (internal assignments —
 *    disclosed "knows THAT you answered"), 'i:' invitation id, 'c:' votecode
 *    id, 'o:' per-open-link row (each open submission its own key).
 *  - svc_optout stores HMAC(email) only — suppression without a PII list.
 */
class Version1000Date202611290000 extends SimpleMigrationStep
{
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper
	{
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		// ── Instrument ─────────────────────────────────────────────────
		if (!$schema->hasTable('svc_survey')) {
			$t = $schema->createTable('svc_survey');
			$t->addColumn('id', 'bigint', ['autoincrement' => true, 'notnull' => true]);
			$t->addColumn('owner_uid', 'string', ['notnull' => true, 'length' => 64]);
			$t->addColumn('title', 'string', ['notnull' => true, 'length' => 255]);
			$t->addColumn('description', 'text', ['notnull' => false]);
			$t->addColumn('status', 'string', ['notnull' => true, 'length' => 16, 'default' => 'draft']);
			$t->addColumn('tier', 'string', ['notnull' => true, 'length' => 16, 'default' => 'identified']);
			$t->addColumn('results_visibility', 'string', ['notnull' => true, 'length' => 16, 'default' => 'owner']);
			$t->addColumn('allow_change', 'integer', ['notnull' => true, 'default' => 0]);
			$t->addColumn('one_response', 'integer', ['notnull' => true, 'default' => 1]);
			$t->addColumn('opens_at', 'datetime', ['notnull' => false]);
			$t->addColumn('closes_at', 'datetime', ['notnull' => false]);
			// Actual lifecycle close instant. closes_at is only the advertised
			// deadline; manual/quorum closes can happen earlier.
			$t->addColumn('closed_at', 'datetime', ['notnull' => false]);
			$t->addColumn('scheduled_send_at', 'datetime', ['notnull' => false]);
			$t->addColumn('quorum_count', 'integer', ['notnull' => false]);
			$t->addColumn('quorum_pct', 'integer', ['notnull' => false]);
			$t->addColumn('theme_id', 'bigint', ['notnull' => false]);
			$t->addColumn('parent_survey_id', 'bigint', ['notnull' => false]);
			$t->addColumn('thank_you_text', 'text', ['notnull' => false]);
			$t->addColumn('redirect_url', 'string', ['notnull' => false, 'length' => 500]);
			$t->addColumn('send_copy', 'integer', ['notnull' => true, 'default' => 0]);
			$t->addColumn('ai_allowed', 'integer', ['notnull' => true, 'default' => 0]);
			$t->addColumn('ai_ack_uid', 'string', ['notnull' => false, 'length' => 64]);
			$t->addColumn('ai_ack_at', 'datetime', ['notnull' => false]);
			$t->addColumn('template_key', 'string', ['notnull' => false, 'length' => 48]);
			$t->addColumn('response_count', 'integer', ['notnull' => true, 'default' => 0]);
			$t->addColumn('first_response_at', 'datetime', ['notnull' => false]);
			$t->addColumn('settings_json', 'text', ['notnull' => false]);
			$t->addColumn('revision', 'bigint', ['notnull' => true, 'default' => 0]);
			$t->addColumn('created_at', 'datetime', ['notnull' => true]);
			$t->addColumn('updated_at', 'datetime', ['notnull' => true]);
			$t->setPrimaryKey(['id'], 'svc_survey_pk');
			$t->addIndex(['owner_uid', 'status'], 'svc_survey_own_idx');
			$t->addIndex(['status'], 'svc_survey_status_idx');
			$t->addIndex(['parent_survey_id'], 'svc_survey_parent_idx');
			$t->addIndex(['scheduled_send_at'], 'svc_survey_sched_idx');
		}

		if (!$schema->hasTable('svc_question')) {
			$t = $schema->createTable('svc_question');
			$t->addColumn('id', 'bigint', ['autoincrement' => true, 'notnull' => true]);
			$t->addColumn('survey_id', 'bigint', ['notnull' => true]);
			$t->addColumn('ord', 'integer', ['notnull' => true, 'default' => 0]);
			$t->addColumn('section', 'integer', ['notnull' => true, 'default' => 0]);
			$t->addColumn('section_title', 'string', ['notnull' => false, 'length' => 255]);
			$t->addColumn('type', 'string', ['notnull' => true, 'length' => 24]);
			$t->addColumn('title', 'string', ['notnull' => true, 'length' => 500]);
			$t->addColumn('help_text', 'string', ['notnull' => false, 'length' => 1000]);
			$t->addColumn('required', 'integer', ['notnull' => true, 'default' => 0]);
			$t->addColumn('demographic', 'integer', ['notnull' => true, 'default' => 0]);
			$t->addColumn('payload_json', 'text', ['notnull' => false]);
			$t->setPrimaryKey(['id'], 'svc_question_pk');
			$t->addIndex(['survey_id', 'ord'], 'svc_question_sv_idx');
		}

		// ── Delivery: the spine ────────────────────────────────────────
		if (!$schema->hasTable('svc_assignment')) {
			$t = $schema->createTable('svc_assignment');
			$t->addColumn('id', 'bigint', ['autoincrement' => true, 'notnull' => true]);
			$t->addColumn('survey_id', 'bigint', ['notnull' => true]);
			$t->addColumn('target_type', 'string', ['notnull' => true, 'length' => 8]);
			$t->addColumn('target_id', 'string', ['notnull' => true, 'length' => 64]);
			$t->addColumn('due_at', 'datetime', ['notnull' => false]);
			$t->addColumn('wave', 'string', ['notnull' => true, 'length' => 8, 'default' => 'full']);
			$t->addColumn('created_by', 'string', ['notnull' => true, 'length' => 64]);
			$t->addColumn('created_at', 'datetime', ['notnull' => true]);
			$t->setPrimaryKey(['id'], 'svc_assign_pk');
			$t->addUniqueIndex(['survey_id', 'target_type', 'target_id'], 'svc_assign_tgt_uq');
			$t->addIndex(['survey_id'], 'svc_assign_sv_idx');
		}

		if (!$schema->hasTable('svc_participation')) {
			$t = $schema->createTable('svc_participation');
			$t->addColumn('id', 'bigint', ['autoincrement' => true, 'notnull' => true]);
			$t->addColumn('survey_id', 'bigint', ['notnull' => true]);
			$t->addColumn('ref_type', 'string', ['notnull' => true, 'length' => 12]);
			$t->addColumn('ref_id', 'bigint', ['notnull' => false]);
			$t->addColumn('respondent_uid', 'string', ['notnull' => false, 'length' => 64]);
			// respondent_key: 'u:'+uid | 'i:'+invitationId | 'c:'+votecodeId | 'o:'+openRow
			$t->addColumn('respondent_key', 'string', ['notnull' => true, 'length' => 128]);
			$t->addColumn('status', 'string', ['notnull' => true, 'length' => 12, 'default' => 'pending']);
			$t->addColumn('wave', 'string', ['notnull' => true, 'length' => 8, 'default' => 'full']);
			$t->addColumn('invited_at', 'datetime', ['notnull' => false]);
			$t->addColumn('answered_at', 'datetime', ['notnull' => false]);
			$t->addColumn('declined_at', 'datetime', ['notnull' => false]);
			$t->addColumn('reminded_count', 'integer', ['notnull' => true, 'default' => 0]);
			$t->addColumn('last_reminded_at', 'datetime', ['notnull' => false]);
			$t->addColumn('source', 'string', ['notnull' => true, 'length' => 8, 'default' => 'web']);
			$t->addColumn('created_at', 'datetime', ['notnull' => true]);
			$t->setPrimaryKey(['id'], 'svc_part_pk');
			$t->addIndex(['survey_id', 'status'], 'svc_part_svst_idx');
			$t->addIndex(['survey_id', 'respondent_uid'], 'svc_part_uid_idx');
			$t->addIndex(['respondent_uid', 'status'], 'svc_part_my_idx');
			$t->addUniqueIndex(['survey_id', 'respondent_key'], 'svc_part_key_uq');
			// One ballot per person (§11.6): a second 'answered' transition for the
			// same respondent_key is impossible — the dedupe key + CAS do it.
		}

		if (!$schema->hasTable('svc_invitation')) {
			$t = $schema->createTable('svc_invitation');
			$t->addColumn('id', 'bigint', ['autoincrement' => true, 'notnull' => true]);
			$t->addColumn('survey_id', 'bigint', ['notnull' => true]);
			$t->addColumn('email', 'string', ['notnull' => true, 'length' => 255]);
			$t->addColumn('email_norm', 'string', ['notnull' => true, 'length' => 255]);
			$t->addColumn('display_name', 'string', ['notnull' => false, 'length' => 255]);
			$t->addColumn('org_unit', 'string', ['notnull' => false, 'length' => 128]);
			$t->addColumn('token_hash', 'string', ['notnull' => true, 'length' => 64]);
			$t->addColumn('status', 'string', ['notnull' => true, 'length' => 12, 'default' => 'pending']);
			$t->addColumn('wave', 'string', ['notnull' => true, 'length' => 8, 'default' => 'full']);
			$t->addColumn('send_after', 'datetime', ['notnull' => false]);
			$t->addColumn('sent_at', 'datetime', ['notnull' => false]);
			$t->addColumn('answered_at', 'datetime', ['notnull' => false]);
			$t->addColumn('reminded_count', 'integer', ['notnull' => true, 'default' => 0]);
			$t->addColumn('last_reminded_at', 'datetime', ['notnull' => false]);
			$t->addColumn('created_by', 'string', ['notnull' => true, 'length' => 64]);
			$t->addColumn('created_at', 'datetime', ['notnull' => true]);
			$t->setPrimaryKey(['id'], 'svc_invite_pk');
			$t->addUniqueIndex(['token_hash'], 'svc_invite_tok_uq');
			$t->addUniqueIndex(['survey_id', 'email_norm'], 'svc_invite_em_uq');
			$t->addIndex(['survey_id', 'status'], 'svc_invite_st_idx');
			$t->addIndex(['send_after'], 'svc_invite_sched_idx');
		}

		if (!$schema->hasTable('svc_response')) {
			$t = $schema->createTable('svc_response');
			$t->addColumn('id', 'bigint', ['autoincrement' => true, 'notnull' => true]);
			$t->addColumn('survey_id', 'bigint', ['notnull' => true]);
			// identity_key: plain participation id (identified) | 'h:'+hmac
			// (confidential) | NULL — always NULL in anonymous tier (NN-01, P3).
			$t->addColumn('identity_key', 'string', ['notnull' => false, 'length' => 128]);
			// amend_hmac: HMAC over the respondent's *credential* (code/invitation
			// token hash) — an identity-free pseudonymous handle used ONLY to
			// supersede a prior ballot under allow_change. It contains no uid,
			// no e-mail, nothing reversible: P3 holds, the join is to a random
			// credential, not to a person.
			$t->addColumn('amend_hmac', 'string', ['notnull' => false, 'length' => 64]);
			$t->addColumn('source', 'string', ['notnull' => true, 'length' => 8, 'default' => 'web']);
			$t->addColumn('superseded_by', 'bigint', ['notnull' => false]);
			$t->addColumn('superseded_at', 'datetime', ['notnull' => false]);
			$t->addColumn('submitted_at', 'datetime', ['notnull' => false]);
			$t->setPrimaryKey(['id'], 'svc_response_pk');
			$t->addIndex(['survey_id', 'submitted_at'], 'svc_resp_sv_idx');
			// NO index on identity_key: anonymous rows are NULL anyway, and an
			// index would be a readable join path on confidential rows.
		}

		if (!$schema->hasTable('svc_answer')) {
			$t = $schema->createTable('svc_answer');
			$t->addColumn('id', 'bigint', ['autoincrement' => true, 'notnull' => true]);
			$t->addColumn('response_id', 'bigint', ['notnull' => true]);
			$t->addColumn('question_id', 'bigint', ['notnull' => true]);
			$t->addColumn('value_json', 'text', ['notnull' => true]);
			$t->setPrimaryKey(['id'], 'svc_answer_pk');
			$t->addIndex(['response_id'], 'svc_answer_resp_idx');
			$t->addIndex(['question_id'], 'svc_answer_q_idx');
		}

		if (!$schema->hasTable('svc_draft')) {
			$t = $schema->createTable('svc_draft');
			$t->addColumn('id', 'bigint', ['autoincrement' => true, 'notnull' => true]);
			$t->addColumn('survey_id', 'bigint', ['notnull' => true]);
			$t->addColumn('respondent_key', 'string', ['notnull' => true, 'length' => 128]);
			$t->addColumn('answers_json', 'text', ['notnull' => true]);
			$t->addColumn('updated_at', 'datetime', ['notnull' => true]);
			$t->setPrimaryKey(['id'], 'svc_draft_pk');
			$t->addUniqueIndex(['survey_id', 'respondent_key'], 'svc_draft_key_uq');
		}

		if (!$schema->hasTable('svc_sharelink')) {
			$t = $schema->createTable('svc_sharelink');
			$t->addColumn('id', 'bigint', ['autoincrement' => true, 'notnull' => true]);
			$t->addColumn('survey_id', 'bigint', ['notnull' => true]);
			$t->addColumn('token_hash', 'string', ['notnull' => true, 'length' => 64]);
			$t->addColumn('purpose', 'string', ['notnull' => true, 'length' => 8, 'default' => 'submit']);
			$t->addColumn('allowed_domains', 'text', ['notnull' => false]);
			$t->addColumn('kiosk', 'integer', ['notnull' => true, 'default' => 0]);
			$t->addColumn('label', 'string', ['notnull' => false, 'length' => 128]);
			$t->addColumn('expires_at', 'datetime', ['notnull' => false]);
			$t->addColumn('revoked_at', 'datetime', ['notnull' => false]);
			$t->addColumn('created_by', 'string', ['notnull' => true, 'length' => 64]);
			$t->addColumn('created_at', 'datetime', ['notnull' => true]);
			$t->setPrimaryKey(['id'], 'svc_share_pk');
			$t->addUniqueIndex(['token_hash'], 'svc_share_tok_uq');
			$t->addIndex(['survey_id'], 'svc_share_sv_idx');
		}

		if (!$schema->hasTable('svc_optout')) {
			$t = $schema->createTable('svc_optout');
			$t->addColumn('id', 'bigint', ['autoincrement' => true, 'notnull' => true]);
			// HMAC(email_norm, instance secret) — suppression without a PII list.
			$t->addColumn('email_hash', 'string', ['notnull' => true, 'length' => 64]);
			$t->addColumn('scope', 'string', ['notnull' => true, 'length' => 8, 'default' => 'instance']);
			$t->addColumn('survey_id', 'bigint', ['notnull' => false]);
			$t->addColumn('source', 'string', ['notnull' => true, 'length' => 16, 'default' => 'unsubscribe']);
			$t->addColumn('created_at', 'datetime', ['notnull' => true]);
			$t->setPrimaryKey(['id'], 'svc_optout_pk');
			$t->addUniqueIndex(['email_hash', 'scope', 'survey_id'], 'svc_optout_uq');
		}

		if (!$schema->hasTable('svc_outcome')) {
			$t = $schema->createTable('svc_outcome');
			$t->addColumn('id', 'bigint', ['autoincrement' => true, 'notnull' => true]);
			$t->addColumn('survey_id', 'bigint', ['notnull' => true]);
			$t->addColumn('body', 'text', ['notnull' => true]);
			$t->addColumn('summary_json', 'text', ['notnull' => false]);
			$t->addColumn('published_by', 'string', ['notnull' => true, 'length' => 64]);
			$t->addColumn('published_at', 'datetime', ['notnull' => true]);
			$t->setPrimaryKey(['id'], 'svc_outcome_pk');
			$t->addIndex(['survey_id', 'published_at'], 'svc_outcome_sv_idx');
		}

		// ── Suggestion polls ───────────────────────────────────────────
		if (!$schema->hasTable('svc_option')) {
			$t = $schema->createTable('svc_option');
			$t->addColumn('id', 'bigint', ['autoincrement' => true, 'notnull' => true]);
			$t->addColumn('question_id', 'bigint', ['notnull' => true]);
			$t->addColumn('source', 'string', ['notnull' => true, 'length' => 10, 'default' => 'seed']);
			$t->addColumn('text', 'string', ['notnull' => false, 'length' => 255]);
			$t->addColumn('date_value', 'datetime', ['notnull' => false]);
			// NULL always in anonymous tier (NN-13) — who suggested what is
			// unanswerable by schema for anonymous polls.
			$t->addColumn('proposed_by_part', 'bigint', ['notnull' => false]);
			$t->addColumn('status', 'string', ['notnull' => true, 'length' => 10, 'default' => 'approved']);
			$t->addColumn('merged_into_option_id', 'bigint', ['notnull' => false]);
			$t->addColumn('pinned', 'integer', ['notnull' => true, 'default' => 0]);
			$t->addColumn('ord', 'integer', ['notnull' => true, 'default' => 0]);
			$t->addColumn('created_at', 'datetime', ['notnull' => true]);
			$t->addColumn('updated_at', 'datetime', ['notnull' => true]);
			$t->setPrimaryKey(['id'], 'svc_option_pk');
			$t->addIndex(['question_id', 'status'], 'svc_option_q_idx');
		}

		if (!$schema->hasTable('svc_survey_acl')) {
			$t = $schema->createTable('svc_survey_acl');
			$t->addColumn('id', 'bigint', ['autoincrement' => true, 'notnull' => true]);
			$t->addColumn('survey_id', 'bigint', ['notnull' => true]);
			$t->addColumn('grantee_type', 'string', ['notnull' => true, 'length' => 8]);
			$t->addColumn('grantee_id', 'string', ['notnull' => true, 'length' => 64]);
			$t->addColumn('level', 'string', ['notnull' => true, 'length' => 10]);
			$t->addColumn('granted_by', 'string', ['notnull' => true, 'length' => 64]);
			$t->addColumn('granted_at', 'datetime', ['notnull' => true]);
			$t->setPrimaryKey(['id'], 'svc_acl_pk');
			$t->addUniqueIndex(['survey_id', 'grantee_type', 'grantee_id'], 'svc_acl_uq');
			$t->addIndex(['grantee_type', 'grantee_id'], 'svc_acl_g_idx');
		}

		if (!$schema->hasTable('svc_votecode')) {
			$t = $schema->createTable('svc_votecode');
			$t->addColumn('id', 'bigint', ['autoincrement' => true, 'notnull' => true]);
			$t->addColumn('survey_id', 'bigint', ['notnull' => true]);
			$t->addColumn('code_hash', 'string', ['notnull' => true, 'length' => 64]);
			$t->addColumn('batch_id', 'string', ['notnull' => true, 'length' => 26]);
			$t->addColumn('status', 'string', ['notnull' => true, 'length' => 8, 'default' => 'unused']);
			$t->addColumn('created_at', 'datetime', ['notnull' => true]);
			$t->addColumn('used_at', 'datetime', ['notnull' => false]);
			// NN-16: zero identity columns BY SCHEMA — "who used which code" is
			// unanswerable even with DB access.
			$t->setPrimaryKey(['id'], 'svc_votecode_pk');
			$t->addUniqueIndex(['code_hash'], 'svc_votecode_h_uq');
			$t->addIndex(['survey_id', 'status'], 'svc_votecode_sv_idx');
			$t->addIndex(['survey_id', 'batch_id'], 'svc_votecode_b_idx');
		}

		// ── Themes, embeds, triggers ───────────────────────────────────
		if (!$schema->hasTable('svc_theme')) {
			$t = $schema->createTable('svc_theme');
			$t->addColumn('id', 'bigint', ['autoincrement' => true, 'notnull' => true]);
			$t->addColumn('scope', 'string', ['notnull' => true, 'length' => 8, 'default' => 'org']);
			$t->addColumn('name', 'string', ['notnull' => true, 'length' => 128]);
			$t->addColumn('tokens_json', 'text', ['notnull' => true]);
			$t->addColumn('created_by', 'string', ['notnull' => true, 'length' => 64]);
			$t->addColumn('created_at', 'datetime', ['notnull' => true]);
			$t->addColumn('updated_at', 'datetime', ['notnull' => true]);
			$t->setPrimaryKey(['id'], 'svc_theme_pk');
		}

		if (!$schema->hasTable('svc_trigger')) {
			$t = $schema->createTable('svc_trigger');
			$t->addColumn('id', 'bigint', ['autoincrement' => true, 'notnull' => true]);
			$t->addColumn('survey_id', 'bigint', ['notnull' => true]);
			$t->addColumn('source_app', 'string', ['notnull' => true, 'length' => 32]);
			$t->addColumn('source_event', 'string', ['notnull' => true, 'length' => 48]);
			$t->addColumn('resolver', 'string', ['notnull' => true, 'length' => 48]);
			$t->addColumn('config_json', 'text', ['notnull' => true]);
			$t->addColumn('status', 'string', ['notnull' => true, 'length' => 10, 'default' => 'active']);
			$t->addColumn('last_fired_at', 'datetime', ['notnull' => false]);
			$t->addColumn('created_by', 'string', ['notnull' => true, 'length' => 64]);
			$t->addColumn('created_at', 'datetime', ['notnull' => true]);
			$t->setPrimaryKey(['id'], 'svc_trigger_pk');
			$t->addIndex(['source_app', 'source_event'], 'svc_trigger_src_idx');
		}

		if (!$schema->hasTable('svc_trigevent')) {
			$t = $schema->createTable('svc_trigevent');
			$t->addColumn('id', 'bigint', ['autoincrement' => true, 'notnull' => true]);
			$t->addColumn('trigger_id', 'bigint', ['notnull' => true]);
			$t->addColumn('event_id', 'string', ['notnull' => true, 'length' => 128]);
			$t->addColumn('invitees', 'integer', ['notnull' => true, 'default' => 0]);
			$t->addColumn('truncated', 'integer', ['notnull' => true, 'default' => 0]);
			$t->addColumn('fire_after', 'datetime', ['notnull' => false]);
			$t->addColumn('fired_at', 'datetime', ['notnull' => false]);
			$t->setPrimaryKey(['id'], 'svc_trigevent_pk');
			$t->addUniqueIndex(['trigger_id', 'event_id'], 'svc_trigevent_uq');
			$t->addIndex(['fire_after'], 'svc_trigevent_due_idx');
		}

		if (!$schema->hasTable('svc_aijob')) {
			$t = $schema->createTable('svc_aijob');
			$t->addColumn('id', 'bigint', ['autoincrement' => true, 'notnull' => true]);
			$t->addColumn('survey_id', 'bigint', ['notnull' => false]);
			$t->addColumn('kind', 'string', ['notnull' => true, 'length' => 16]);
			$t->addColumn('status', 'string', ['notnull' => true, 'length' => 12, 'default' => 'queued']);
			$t->addColumn('payload_json', 'text', ['notnull' => true]);
			$t->addColumn('result_json', 'text', ['notnull' => false]);
			$t->addColumn('error', 'string', ['notnull' => false, 'length' => 255]);
			$t->addColumn('created_by', 'string', ['notnull' => true, 'length' => 64]);
			$t->addColumn('created_at', 'datetime', ['notnull' => true]);
			$t->addColumn('finished_at', 'datetime', ['notnull' => false]);
			$t->setPrimaryKey(['id'], 'svc_aijob_pk');
			$t->addIndex(['status'], 'svc_aijob_st_idx');
		}

		// ── Mail pipeline: durable outbox + send ledger ────────────────
		if (!$schema->hasTable('svc_outbox')) {
			$t = $schema->createTable('svc_outbox');
			$t->addColumn('id', 'bigint', ['autoincrement' => true, 'notnull' => true]);
			$t->addColumn('kind', 'string', ['notnull' => true, 'length' => 24]);
			$t->addColumn('survey_id', 'bigint', ['notnull' => false]);
			$t->addColumn('participation_id', 'bigint', ['notnull' => false]);
			$t->addColumn('invitation_id', 'bigint', ['notnull' => false]);
			$t->addColumn('to_email', 'string', ['notnull' => false, 'length' => 255]);
			$t->addColumn('to_uid', 'string', ['notnull' => false, 'length' => 64]);
			$t->addColumn('payload_json', 'text', ['notnull' => true]);
			$t->addColumn('status', 'string', ['notnull' => true, 'length' => 10, 'default' => 'pending']);
			$t->addColumn('attempts', 'integer', ['notnull' => true, 'default' => 0]);
			$t->addColumn('send_after', 'datetime', ['notnull' => false]);
			$t->addColumn('sent_at', 'datetime', ['notnull' => false]);
			$t->addColumn('last_error', 'string', ['notnull' => false, 'length' => 255]);
			// dedupe_key: e.g. 'inv:ID', 'rem:part:ID:2', 'outcome:ID:part:ID'
			$t->addColumn('dedupe_key', 'string', ['notnull' => false, 'length' => 128]);
			$t->addColumn('created_at', 'datetime', ['notnull' => true]);
			$t->setPrimaryKey(['id'], 'svc_outbox_pk');
			$t->addUniqueIndex(['dedupe_key'], 'svc_outbox_dk_uq');
			$t->addIndex(['status', 'send_after'], 'svc_outbox_due_idx');
		}

		if (!$schema->hasTable('svc_alert_rule')) {
			$t = $schema->createTable('svc_alert_rule');
			$t->addColumn('id', 'bigint', ['autoincrement' => true, 'notnull' => true]);
			$t->addColumn('survey_id', 'bigint', ['notnull' => true]);
			$t->addColumn('kind', 'string', ['notnull' => true, 'length' => 24]);
			$t->addColumn('threshold_num', 'integer', ['notnull' => false]);
			$t->addColumn('days_left', 'integer', ['notnull' => false]);
			$t->addColumn('channel', 'string', ['notnull' => true, 'length' => 16, 'default' => 'activity']);
			$t->addColumn('last_fired_key', 'string', ['notnull' => false, 'length' => 64]);
			$t->addColumn('active', 'integer', ['notnull' => true, 'default' => 1]);
			$t->addColumn('created_by', 'string', ['notnull' => true, 'length' => 64]);
			$t->addColumn('created_at', 'datetime', ['notnull' => true]);
			$t->setPrimaryKey(['id'], 'svc_alert_pk');
			$t->addIndex(['survey_id', 'active'], 'svc_alert_sv_idx');
		}

		// ── Audience panels (licensed CSV cohorts) ─────────────────────
		if (!$schema->hasTable('svc_panel')) {
			$t = $schema->createTable('svc_panel');
			$t->addColumn('id', 'bigint', ['autoincrement' => true, 'notnull' => true]);
			$t->addColumn('name', 'string', ['notnull' => true, 'length' => 128]);
			$t->addColumn('created_by', 'string', ['notnull' => true, 'length' => 64]);
			$t->addColumn('created_at', 'datetime', ['notnull' => true]);
			$t->setPrimaryKey(['id'], 'svc_panel_pk');
		}

		if (!$schema->hasTable('svc_panel_member')) {
			$t = $schema->createTable('svc_panel_member');
			$t->addColumn('id', 'bigint', ['autoincrement' => true, 'notnull' => true]);
			$t->addColumn('panel_id', 'bigint', ['notnull' => true]);
			$t->addColumn('email_norm', 'string', ['notnull' => false, 'length' => 255]);
			$t->addColumn('display_name', 'string', ['notnull' => false, 'length' => 255]);
			$t->addColumn('uid', 'string', ['notnull' => false, 'length' => 64]);
			$t->setPrimaryKey(['id'], 'svc_panelmem_pk');
			$t->addIndex(['panel_id'], 'svc_panelmem_p_idx');
		}

		// ── Integrity machinery ────────────────────────────────────────
		if (!$schema->hasTable('svc_audit')) {
			$t = $schema->createTable('svc_audit');
			$t->addColumn('id', 'bigint', ['autoincrement' => true, 'notnull' => true]);
			$t->addColumn('seq', 'bigint', ['notnull' => true]);
			$t->addColumn('prev_hash', 'string', ['notnull' => true, 'length' => 64]);
			$t->addColumn('hash', 'string', ['notnull' => true, 'length' => 64]);
			$t->addColumn('event_type', 'string', ['notnull' => true, 'length' => 48]);
			$t->addColumn('actor_uid', 'string', ['notnull' => false, 'length' => 64]);
			$t->addColumn('survey_id', 'bigint', ['notnull' => false]);
			$t->addColumn('payload_json', 'text', ['notnull' => false]);
			$t->addColumn('created_at', 'datetime', ['notnull' => true]);
			$t->setPrimaryKey(['id'], 'svc_audit_pk');
			$t->addUniqueIndex(['seq'], 'svc_audit_seq_uq');
			$t->addIndex(['survey_id', 'created_at'], 'svc_audit_sv_idx');
			$t->addIndex(['event_type'], 'svc_audit_type_idx');
		}

		if (!$schema->hasTable('svc_idem')) {
			$t = $schema->createTable('svc_idem');
			$t->addColumn('id', 'bigint', ['autoincrement' => true, 'notnull' => true]);
			$t->addColumn('ikey', 'string', ['notnull' => true, 'length' => 128]);
			$t->addColumn('scope', 'string', ['notnull' => true, 'length' => 24]);
			$t->addColumn('ref_id', 'bigint', ['notnull' => false]);
			$t->addColumn('created_at', 'datetime', ['notnull' => true]);
			$t->setPrimaryKey(['id'], 'svc_idem_pk');
			$t->addUniqueIndex(['ikey'], 'svc_idem_key_uq');
			$t->addIndex(['created_at'], 'svc_idem_created_idx');
		}

		if (!$schema->hasTable('svc_rate')) {
			$t = $schema->createTable('svc_rate');
			$t->addColumn('id', 'bigint', ['autoincrement' => true, 'notnull' => true]);
			$t->addColumn('bucket_hash', 'string', ['notnull' => true, 'length' => 64]);
			$t->addColumn('kind', 'string', ['notnull' => true, 'length' => 24]);
			$t->addColumn('hits', 'integer', ['notnull' => true, 'default' => 0]);
			$t->addColumn('expires_at', 'datetime', ['notnull' => true]);
			$t->setPrimaryKey(['id'], 'svc_rate_pk');
			$t->addUniqueIndex(['bucket_hash', 'kind'], 'svc_rate_bk_uq');
			$t->addIndex(['expires_at'], 'svc_rate_exp_idx');
		}

		if (!$schema->hasTable('svc_formtoken')) {
			$t = $schema->createTable('svc_formtoken');
			$t->addColumn('id', 'bigint', ['autoincrement' => true, 'notnull' => true]);
			$t->addColumn('token', 'string', ['notnull' => true, 'length' => 64]);
			$t->addColumn('bucket_hash', 'string', ['notnull' => true, 'length' => 64]);
			$t->addColumn('kind', 'string', ['notnull' => true, 'length' => 16, 'default' => 'submit']);
			// Binds the token to a link/invitation/code hash — a form token from
			// one ballot must never validate a POST on another.
			$t->addColumn('ref_hash', 'string', ['notnull' => false, 'length' => 64]);
			$t->addColumn('issued_at', 'datetime', ['notnull' => true]);
			$t->addColumn('min_submit_at', 'datetime', ['notnull' => true]);
			$t->addColumn('used', 'integer', ['notnull' => true, 'default' => 0]);
			$t->setPrimaryKey(['id'], 'svc_ftok_pk');
			$t->addUniqueIndex(['token'], 'svc_ftok_tok_uq');
			$t->addIndex(['issued_at'], 'svc_ftok_issued_idx');
		}

		return $schema;
	}
}
