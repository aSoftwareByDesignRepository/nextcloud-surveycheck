<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Route table (spec §10.6). Guest surfaces are token-scoped, not
 * session-scoped; every ID-bearing route collapses to uniform-404.
 */

return [
	'routes' => [
		// ── In-app pages (NC session) ─────────────────────────────────
		['name' => 'page#index', 'url' => '/', 'verb' => 'GET'],
		['name' => 'page#surveys', 'url' => '/surveys', 'verb' => 'GET'],
		['name' => 'page#editor', 'url' => '/surveys/{id}/edit', 'verb' => 'GET',
			'requirements' => ['id' => '\d+']],
		['name' => 'page#results', 'url' => '/surveys/{id}/results', 'verb' => 'GET',
			'requirements' => ['id' => '\d+']],
		['name' => 'page#participation', 'url' => '/surveys/{id}/participation', 'verb' => 'GET',
			'requirements' => ['id' => '\d+']],
		['name' => 'page#moderation', 'url' => '/surveys/{id}/moderation', 'verb' => 'GET',
			'requirements' => ['id' => '\d+']],
		['name' => 'page#settings', 'url' => '/settings', 'verb' => 'GET'],
		['name' => 'page#answer', 'url' => '/answer/{participationId}', 'verb' => 'GET',
			'requirements' => ['participationId' => '\d+']],

		// ── Survey API (NC session, access-door + role checked) ───────
		['name' => 'survey_api#index', 'url' => '/api/surveys', 'verb' => 'GET'],
		['name' => 'survey_api#templates', 'url' => '/api/templates', 'verb' => 'GET'],
		['name' => 'survey_api#create', 'url' => '/api/surveys', 'verb' => 'POST'],
		['name' => 'survey_api#show', 'url' => '/api/surveys/{id}', 'verb' => 'GET',
			'requirements' => ['id' => '\d+']],
		['name' => 'survey_api#update', 'url' => '/api/surveys/{id}', 'verb' => 'PUT',
			'requirements' => ['id' => '\d+']],
		['name' => 'survey_api#destroy', 'url' => '/api/surveys/{id}', 'verb' => 'DELETE',
			'requirements' => ['id' => '\d+']],
		['name' => 'survey_api#publish', 'url' => '/api/surveys/{id}/publish', 'verb' => 'POST',
			'requirements' => ['id' => '\d+']],
		['name' => 'survey_api#close', 'url' => '/api/surveys/{id}/close', 'verb' => 'POST',
			'requirements' => ['id' => '\d+']],
		['name' => 'survey_api#reopen', 'url' => '/api/surveys/{id}/reopen', 'verb' => 'POST',
			'requirements' => ['id' => '\d+']],
		['name' => 'survey_api#archive', 'url' => '/api/surveys/{id}/archive', 'verb' => 'POST',
			'requirements' => ['id' => '\d+']],
		['name' => 'survey_api#duplicate', 'url' => '/api/surveys/{id}/duplicate', 'verb' => 'POST',
			'requirements' => ['id' => '\d+']],
		['name' => 'survey_api#saveQuestions', 'url' => '/api/surveys/{id}/questions', 'verb' => 'PUT',
			'requirements' => ['id' => '\d+']],
		['name' => 'survey_api#shareLinks', 'url' => '/api/surveys/{id}/sharelinks', 'verb' => 'GET',
			'requirements' => ['id' => '\d+']],
		['name' => 'survey_api#createShareLink', 'url' => '/api/surveys/{id}/sharelinks', 'verb' => 'POST',
			'requirements' => ['id' => '\d+']],
		['name' => 'survey_api#revokeShareLink', 'url' => '/api/surveys/{id}/sharelinks/{linkId}', 'verb' => 'DELETE',
			'requirements' => ['id' => '\d+', 'linkId' => '\d+']],
		['name' => 'survey_api#shareLinkQr', 'url' => '/api/surveys/{id}/sharelinks/{linkId}/qr', 'verb' => 'POST',
			'requirements' => ['id' => '\d+', 'linkId' => '\d+']],
		['name' => 'survey_api#createAssignments', 'url' => '/api/surveys/{id}/assignments', 'verb' => 'POST',
			'requirements' => ['id' => '\d+']],
		['name' => 'survey_api#createInvitations', 'url' => '/api/surveys/{id}/invitations', 'verb' => 'POST',
			'requirements' => ['id' => '\d+']],
		['name' => 'survey_api#listInvitations', 'url' => '/api/surveys/{id}/invitations', 'verb' => 'GET',
			'requirements' => ['id' => '\d+']],
		['name' => 'survey_api#mintVoteCodes', 'url' => '/api/surveys/{id}/votecodes', 'verb' => 'POST',
			'requirements' => ['id' => '\d+']],
		['name' => 'survey_api#revokeVoteCodeBatch', 'url' => '/api/surveys/{id}/votecodes/{batchId}', 'verb' => 'DELETE',
			'requirements' => ['id' => '\d+', 'batchId' => '[a-z0-9]+']],
		['name' => 'survey_api#participation', 'url' => '/api/surveys/{id}/participation', 'verb' => 'GET',
			'requirements' => ['id' => '\d+']],
		['name' => 'survey_api#results', 'url' => '/api/surveys/{id}/results', 'verb' => 'GET',
			'requirements' => ['id' => '\d+']],
		['name' => 'survey_api#aggregate', 'url' => '/api/aggregate', 'verb' => 'GET'],
		['name' => 'survey_api#pool', 'url' => '/api/surveys/{id}/pool', 'verb' => 'GET',
			'requirements' => ['id' => '\d+']],
		['name' => 'survey_api#export', 'url' => '/api/surveys/{id}/export/{format}', 'verb' => 'GET',
			'requirements' => ['id' => '\d+', 'format' => 'csv|ods|pdf|qr']],
		['name' => 'survey_api#saveAcl', 'url' => '/api/surveys/{id}/acl', 'verb' => 'PUT',
			'requirements' => ['id' => '\d+']],
		['name' => 'survey_api#listAcl', 'url' => '/api/surveys/{id}/acl', 'verb' => 'GET',
			'requirements' => ['id' => '\d+']],
		['name' => 'survey_api#publishOutcome', 'url' => '/api/surveys/{id}/outcome', 'verb' => 'POST',
			'requirements' => ['id' => '\d+']],
		['name' => 'alert_api#index', 'url' => '/api/surveys/{id}/alerts', 'verb' => 'GET',
			'requirements' => ['id' => '\d+']],
		['name' => 'alert_api#save', 'url' => '/api/surveys/{id}/alerts', 'verb' => 'POST',
			'requirements' => ['id' => '\d+']],
		['name' => 'alert_api#destroy', 'url' => '/api/surveys/{id}/alerts/{ruleId}', 'verb' => 'DELETE',
			'requirements' => ['id' => '\d+', 'ruleId' => '\d+']],

		// ── Reminders + preview + suggestion ownership ────────────────
		['name' => 'reminder_api#send', 'url' => '/api/surveys/{id}/reminders', 'verb' => 'POST',
			'requirements' => ['id' => '\d+']],
		['name' => 'preview_api#show', 'url' => '/api/surveys/{id}/preview', 'verb' => 'GET',
			'requirements' => ['id' => '\d+']],
		['name' => 'option_api#update', 'url' => '/api/surveys/{id}/options/{optionId}', 'verb' => 'PUT',
			'requirements' => ['id' => '\d+', 'optionId' => '\d+']],
		['name' => 'option_api#withdraw', 'url' => '/api/surveys/{id}/options/{optionId}/withdraw', 'verb' => 'POST',
			'requirements' => ['id' => '\d+', 'optionId' => '\d+']],

		['name' => 'my_api#index', 'url' => '/api/my', 'verb' => 'GET'],

		// ── In-app answering (internal respondents) ───────────────────
		['name' => 'answer_api#show', 'url' => '/api/answer/{participationId}', 'verb' => 'GET',
			'requirements' => ['participationId' => '\d+']],
		['name' => 'answer_api#saveDraft', 'url' => '/api/answer/{participationId}/draft', 'verb' => 'PUT',
			'requirements' => ['participationId' => '\d+']],
		['name' => 'answer_api#suggest', 'url' => '/api/answer/{participationId}/suggest', 'verb' => 'POST',
			'requirements' => ['participationId' => '\d+']],
		['name' => 'answer_api#submit', 'url' => '/api/answer/{participationId}/submit', 'verb' => 'POST',
			'requirements' => ['participationId' => '\d+']],
		['name' => 'answer_api#decline', 'url' => '/api/answer/{participationId}/decline', 'verb' => 'POST',
			'requirements' => ['participationId' => '\d+']],

		// ── Moderation API ────────────────────────────────────────────
		['name' => 'moderation_api#queue', 'url' => '/api/surveys/{id}/moderation', 'verb' => 'GET',
			'requirements' => ['id' => '\d+']],
		['name' => 'moderation_api#act', 'url' => '/api/surveys/{id}/moderation/{optionId}', 'verb' => 'POST',
			'requirements' => ['id' => '\d+', 'optionId' => '\d+']],

		// ── Admin API ─────────────────────────────────────────────────
		['name' => 'admin_api#getSettings', 'url' => '/api/admin/settings', 'verb' => 'GET'],
		['name' => 'admin_api#saveSettings', 'url' => '/api/admin/settings', 'verb' => 'POST'],
		['name' => 'admin_api#surfaces', 'url' => '/api/admin/surfaces', 'verb' => 'GET'],
		['name' => 'admin_api#massRevoke', 'url' => '/api/admin/surfaces/revoke', 'verb' => 'POST'],
		['name' => 'admin_api#erasure', 'url' => '/api/admin/erasure', 'verb' => 'POST'],
		['name' => 'admin_api#panels', 'url' => '/api/admin/panels', 'verb' => 'GET'],
		['name' => 'admin_api#savePanel', 'url' => '/api/admin/panels', 'verb' => 'POST'],
		['name' => 'admin_api#listOptouts', 'url' => '/api/admin/optouts', 'verb' => 'GET'],
		['name' => 'admin_api#addOptout', 'url' => '/api/admin/optouts', 'verb' => 'POST'],
		['name' => 'admin_api#removeOptout', 'url' => '/api/admin/optouts/{id}', 'verb' => 'DELETE',
			'requirements' => ['id' => '\d+']],
		['name' => 'admin_api#audit', 'url' => '/api/admin/audit', 'verb' => 'GET'],

		// ── License (SVC2, spec §13.2 — admin-only, key is write-only) ──
		['name' => 'license#status', 'url' => '/api/license', 'verb' => 'GET'],
		['name' => 'license#apply', 'url' => '/api/license', 'verb' => 'POST'],
		['name' => 'license#remove', 'url' => '/api/license/clear', 'verb' => 'POST'],
		['name' => 'license#remove', 'url' => '/api/license', 'verb' => 'DELETE'],

		// ── Themes ────────────────────────────────────────────────────
		['name' => 'theme_api#index', 'url' => '/api/themes', 'verb' => 'GET'],
		['name' => 'theme_api#create', 'url' => '/api/themes', 'verb' => 'POST'],
		['name' => 'theme_api#update', 'url' => '/api/themes/{id}', 'verb' => 'PUT',
			'requirements' => ['id' => '\d+']],
		['name' => 'theme_api#destroy', 'url' => '/api/themes/{id}', 'verb' => 'DELETE',
			'requirements' => ['id' => '\d+']],

		// ── AI (license+role gated) ───────────────────────────────────
		['name' => 'ai_api#draftSurvey', 'url' => '/api/ai/draft-survey', 'verb' => 'POST'],
		['name' => 'ai_api#improve', 'url' => '/api/ai/improve', 'verb' => 'POST'],
		['name' => 'ai_api#summarize', 'url' => '/api/surveys/{id}/ai/summarize', 'verb' => 'POST',
			'requirements' => ['id' => '\d+']],
		['name' => 'ai_api#cluster', 'url' => '/api/surveys/{id}/ai/cluster', 'verb' => 'POST',
			'requirements' => ['id' => '\d+']],
		['name' => 'ai_api#piiCheck', 'url' => '/api/ai/pii-check', 'verb' => 'POST'],
		['name' => 'ai_api#job', 'url' => '/api/ai/jobs/{jobId}', 'verb' => 'GET',
			'requirements' => ['jobId' => '\d+']],

		// ── Triggers ──────────────────────────────────────────────────
		['name' => 'trigger_api#index', 'url' => '/api/triggers', 'verb' => 'GET'],
		['name' => 'trigger_api#create', 'url' => '/api/triggers', 'verb' => 'POST'],
		['name' => 'trigger_api#destroy', 'url' => '/api/triggers/{id}', 'verb' => 'DELETE',
			'requirements' => ['id' => '\d+']],
		['name' => 'trigger_api#dryRun', 'url' => '/api/triggers/dry-run', 'verb' => 'POST'],

		// ── Guest surfaces (token-scoped, NO session) ─────────────────
		['name' => 'public#showLink', 'url' => '/s/{token}', 'verb' => 'GET',
			'requirements' => ['token' => '[A-Za-z0-9_-]{20,64}']],
		['name' => 'public#submitLink', 'url' => '/s/{token}/submit', 'verb' => 'POST',
			'requirements' => ['token' => '[A-Za-z0-9_-]{20,64}']],
		['name' => 'public#showInvitation', 'url' => '/i/{token}', 'verb' => 'GET',
			'requirements' => ['token' => '[A-Za-z0-9_-]{20,64}']],
		['name' => 'public#submitInvitation', 'url' => '/i/{token}/submit', 'verb' => 'POST',
			'requirements' => ['token' => '[A-Za-z0-9_-]{20,64}']],
		['name' => 'public#codeEntry', 'url' => '/c/{token}', 'verb' => 'GET',
			'requirements' => ['token' => '[A-Za-z0-9_-]{20,64}']],
		['name' => 'public#codeSubmit', 'url' => '/c/{token}', 'verb' => 'POST',
			'requirements' => ['token' => '[A-Za-z0-9_-]{20,64}']],
		['name' => 'public#suggest', 'url' => '/s/{token}/suggest', 'verb' => 'POST',
			'requirements' => ['token' => '[A-Za-z0-9_-]{20,64}']],
		['name' => 'public#suggestInvitation', 'url' => '/i/{token}/suggest', 'verb' => 'POST',
			'requirements' => ['token' => '[A-Za-z0-9_-]{20,64}']],
		['name' => 'public#voteOneTap', 'url' => '/v/{token}/{optionId}', 'verb' => 'GET',
			'requirements' => ['token' => '[A-Za-z0-9_-]{20,64}', 'optionId' => '[A-Za-z0-9_-]{1,128}']],
		['name' => 'public#unsubscribe', 'url' => '/u/{token}', 'verb' => 'GET',
			'requirements' => ['token' => '[A-Za-z0-9_-]{20,64}']],
		['name' => 'public#embedJs', 'url' => '/embed.js', 'verb' => 'GET'],

		// ── Config & data transfer (test → production) ──────────────
		['name' => 'transfer_api#status', 'url' => '/api/admin/transfer/status', 'verb' => 'GET'],
		['name' => 'transfer_api#export', 'url' => '/api/admin/transfer/export', 'verb' => 'POST'],
		['name' => 'transfer_api#preview', 'url' => '/api/admin/transfer/preview', 'verb' => 'POST'],
		['name' => 'transfer_api#apply', 'url' => '/api/admin/transfer/apply', 'verb' => 'POST'],
		['name' => 'transfer_api#reconcile', 'url' => '/api/admin/transfer/reconcile', 'verb' => 'POST'],
	],
];
