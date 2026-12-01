#!/usr/bin/env node
/**
 * UI wiring contract for SurveyCheck settings/access release blockers.
 * Run: node tests/js/settings-ui-contract.test.cjs
 */
'use strict';

const fs = require('fs');
const path = require('path');

const root = path.join(__dirname, '..', '..');
const read = (rel) => fs.readFileSync(path.join(root, rel), 'utf8');

let failures = 0;
function assert(condition, message) {
	if (!condition) {
		failures += 1;
		process.stderr.write(`FAIL: ${message}\n`);
	}
}

const pages = read('js/pages.js');
const settings = read('templates/settings.php');
const denied = read('templates/denied.php');
const shellContext = read('templates/parts/app-shell-context.php');

// Help footer wiring: every authenticated shell page must opt into the
// canonical partial before including the synced shell.
[
	'answer.php',
	'editor.php',
	'moderation.php',
	'participation.php',
	'results.php',
	'settings.php',
	'surveys.php',
].forEach((name) => {
	const src = read(`templates/${name}`);
	const contextAt = src.indexOf("include __DIR__ . '/parts/app-shell-context.php';");
	const shellAt = src.indexOf("include __DIR__ . '/common/page-start.php';");
	assert(contextAt >= 0, `${name} includes app-shell-context.php`);
	assert(shellAt > contextAt, `${name} wires footer context before page-start`);
});
assert(shellContext.includes('feedback-nav-footer.php'), 'shell context selects canonical feedback footer partial');

// Settings surfaces are reachable and admin-only rather than dead controls.
assert(settings.includes("include __DIR__ . '/parts/settings/transfer.php';"), 'settings includes transfer partial');
assert(settings.includes("include __DIR__ . '/parts/support-us-section.php';"), 'settings includes support-us partial');
assert(settings.includes('data-svc-settings-locked'), 'non-admin settings gets an honest locked state');
assert(pages.includes("mount.hasAttribute('data-svc-settings-locked')"), 'settings hydration respects locked state');

// Transfer bridge: the synced pack expects these globals and paths.
assert(pages.includes('window.SurveyCheckApi'), 'transfer API bridge exists');
assert(pages.includes('window.SurveyCheckMessaging'), 'transfer messaging bridge exists');
assert(pages.includes("fd.append('file', file)"), 'transfer bridge uploads multipart file');
assert(pages.includes('window.oc_requestToken') && pages.includes('meta[name="requesttoken"]'), 'transfer bridge has a request-token fallback');

// Access door: no raw comma-separated UID/GID inputs; directory picker uses
// kernel combobox+chips backed by the Nextcloud directory autocomplete endpoint.
assert((pages.match(/pickerField\(/g) || []).length >= 4, 'pickerField helper plus three access picker call sites present');
assert(pages.includes("pickerField('access-groups'"), 'allowed groups use picker');
assert(pages.includes("pickerField('access-users'"), 'allowed users use picker');
assert(pages.includes("pickerField('admins'"), 'app admins use picker');
assert(pages.includes('/ocs/v2.php/core/autocomplete/get'), 'access pickers use the Nextcloud directory autocomplete endpoint');
assert(!pages.includes("S.api('/directory/"), 'access pickers do not depend on missing app directory routes');
assert(!pages.includes('uids, comma separated'), 'no comma-separated UID label remains');
assert(!/svc-access-(groups|users)'.*\.split\(','\)/.test(pages), 'access save path does not split raw CSV input');
assert(!/svc-admins'.*\.split\(','\)/.test(pages), 'admin save path does not split raw CSV input');

// Concrete settings UX fixes: feature flags have human copy and mass-revoke
// is a selector over live surfaces, not a numeric-id free-text input.
assert(pages.includes('svc-switch-field__input'), 'feature flags use canonical switch recipe');
assert(pages.includes('Public survey links'), 'feature flags use human labels');
assert(pages.includes('svc-massrevoke-survey') && pages.includes('S.el(\'select\''), 'mass revoke uses a select');
assert(!pages.includes('Survey id (empty = all public links)'), 'mass revoke numeric-id prompt removed');
assert(pages.includes('populateMassRevokeOptions'), 'mass revoke selector is populated from live surfaces');

// Toast contract is kernel order (kind, message), not reversed copies.
assert(!/S\.toast\(t\([^\n]+,\s*'(success|error|warn)'\)/.test(pages), 'no reversed S.toast(message, kind) calls');

// Access denied must not duplicate Nextcloud #content and must expose one
// keyboard-reachable main landmark plus a way back.
assert(!denied.includes('id="content"'), 'denied does not render duplicate #content');
assert(denied.includes('id="app-content"'), 'denied renders app content root');
assert(denied.includes('id="svc-denied-main"'), 'denied has a unique main landmark');
assert(denied.includes('svc-skip-link'), 'denied has skip link');
assert(denied.includes('Back to Nextcloud'), 'denied is not a dead end');

if (failures) {
	process.exitCode = 1;
} else {
	console.log('settings UI contract OK');
}
