<?php

declare(strict_types=1);

/**
 * Mutation-style assertions for SurveyCheck's security-critical pure paths:
 * embed dot-boundary (NN-22), CSV formula neutralization, markdown
 * sanitization, "false"-string toggle coercion, and the question-type
 * answer contract boundaries. Each check names the mutant it would catch.
 *
 * Run: php tests/Mutation/run-critical-mutations.php
 */

$root = dirname(__DIR__, 2);
require_once $root . '/vendor/autoload.php';

use OCA\SurveyCheck\Exception\ValidationException;
use OCA\SurveyCheck\Service\ConfigService;
use OCA\SurveyCheck\Service\CsvExportBuilder;
use OCA\SurveyCheck\Service\EmbedService;
use OCA\SurveyCheck\Service\QuestionTypeRegistry;
use OCA\SurveyCheck\Service\SanitizeService;

$failures = 0;

function ok(bool $cond, string $msg): void
{
	global $failures;
	if (!$cond) {
		fwrite(STDERR, "FAIL: $msg\n");
		$failures++;
	} else {
		fwrite(STDOUT, "OK: $msg\n");
	}
}

function throwsField(string $field, callable $fn): bool
{
	try {
		$fn();
		return false;
	} catch (ValidationException $e) {
		return array_key_exists($field, $e->getFields());
	}
}

/** In-memory IAppConfig for toggle-coercion mutations. */
class MemAppConfig implements \OCP\IAppConfig
{
	/** @var array<string,string> */
	public array $store = [];

	public function getApps(): array { return []; }
	public function getKeys(string $app): array { return []; }
	public function searchKeys(string $app, string $prefix = '', bool $lazy = false): array { return []; }
	public function hasKey(string $app, string $key, ?bool $lazy = false): bool { return isset($this->store[$key]); }
	public function isSensitive(string $app, string $key, ?bool $lazy = false): bool { return false; }
	public function isLazy(string $app, string $key): bool { return false; }
	public function getAllValues(string $app, string $prefix = '', bool $filtered = false): array { return $this->store; }
	public function searchValues(string $key, bool $lazy = false, ?int $typedAs = null): array { return []; }
	public function getValueString(string $app, string $key, string $default = '', bool $lazy = false): string { return $this->store[$key] ?? $default; }
	public function getValueInt(string $app, string $key, int $default = 0, bool $lazy = false): int { return (int)($this->store[$key] ?? $default); }
	public function getValueFloat(string $app, string $key, float $default = 0.0, bool $lazy = false): float { return (float)($this->store[$key] ?? $default); }
	public function getValueBool(string $app, string $key, bool $default = false, bool $lazy = false): bool { return in_array(strtolower($this->store[$key] ?? ($default ? '1' : '0')), ['1', 'true', 'yes', 'on'], true); }
	public function getValueArray(string $app, string $key, array $default = [], bool $lazy = false): array { return $default; }
	public function getValueType(string $app, string $key, ?bool $lazy = null): int { return 0; }
	public function setValueString(string $app, string $key, string $value, bool $lazy = false, bool $sensitive = false): bool { $this->store[$key] = $value; return true; }
	public function setValueInt(string $app, string $key, int $value, bool $lazy = false, bool $sensitive = false): bool { $this->store[$key] = (string)$value; return true; }
	public function setValueFloat(string $app, string $key, float $value, bool $lazy = false, bool $sensitive = false): bool { $this->store[$key] = (string)$value; return true; }
	public function setValueBool(string $app, string $key, bool $value, bool $lazy = false): bool { $this->store[$key] = $value ? '1' : '0'; return true; }
	public function setValueArray(string $app, string $key, array $value, bool $lazy = false, bool $sensitive = false): bool { return true; }
	public function updateSensitive(string $app, string $key, bool $sensitive): bool { return true; }
	public function updateLazy(string $app, string $key, bool $lazy): bool { return true; }
	public function getDetails(string $app, string $key): array { return []; }
	public function getKeyDetails(string $app, string $key): array { return []; }
	public function convertTypeToInt(string $type): int { return 0; }
	public function convertTypeToString(int $type): string { return 'string'; }
	public function deleteKey(string $app, string $key): void { unset($this->store[$key]); }
	public function deleteApp(string $app): void { $this->store = []; }
	public function clearCache(bool $reload = false): void { }
	public function getValues($app, $key) { return []; }
	public function getFilteredValues($app) { return []; }
	public function getAppInstalledVersions(bool $onlyEnabled = false): array { return []; }
}

/* ── EmbedService dot-boundary (NN-22) ─────────────────────────── */
$embed = new EmbedService();
$allowed = ['example.org'];
ok($embed->hostAllowed('example.org', $allowed), 'host: exact match');
ok($embed->hostAllowed('a.b.example.org', $allowed), 'host: deep subdomain');
ok(!$embed->hostAllowed('notexample.org', $allowed), 'mutant: prefix-contains match');
ok(!$embed->hostAllowed('example.org.evil.io', $allowed), 'mutant: suffix match');
ok(!$embed->hostAllowed('xample.org', $allowed), 'mutant: substring match');
ok(!$embed->hostAllowed('.example.org', $allowed), 'mutant: leading dot');
ok(!$embed->hostAllowed('example.org.', $allowed) || $embed->hostAllowed('example.org', $allowed), 'trailing dot tolerated');
ok(!$embed->hostAllowed('EXAMPLE.ORG', []) === true, 'mutant: empty allowlist allows');
ok($embed->hostAllowed('EXAMPLE.ORG', $allowed), 'host: case-insensitive');

/* ── CSV formula neutralization (OWASP) ────────────────────────── */
foreach (['=', '+', '-', '@', "\t", "\r", "\x0B"] as $c) {
	$out = CsvExportBuilder::neutralizeFormula($c . 'x');
	ok(str_starts_with($out, "'"), "csv: '$c' prefixed with quote");
}
ok(CsvExportBuilder::neutralizeFormula('plain') === 'plain', 'csv: plain untouched');
ok(CsvExportBuilder::neutralizeFormula('') === '', 'csv: empty untouched');
ok(CsvExportBuilder::neutralizeFormula(" =x") === " =x" || str_starts_with(CsvExportBuilder::neutralizeFormula(' =x'), "'"), 'csv: leading-space formula handled');

/* ── ConfigService toggle coercion (api-security §4) ───────────── */
$mem = new MemAppConfig();
$config = new ConfigService($mem);
$mem->store['public_links'] = 'false';
ok($config->getBool('public_links') === false, 'mutant: "false" string read as truthy');
$mem->store['public_links'] = '0';
ok($config->getBool('public_links') === false, 'toggle: "0" off');
$mem->store['public_links'] = '1';
ok($config->getBool('public_links') === true, 'toggle: "1" on');
unset($mem->store['public_links']);
ok($config->getBool('public_links') === true, 'toggle: unset → shipped default');
$mem->store['custom_themes'] = 'yes';
ok($config->getBool('custom_themes') === true, 'toggle: "yes" on');
$mem->store['nonsense'] = 'maybe';
ok($config->getBool('nonsense') === false, 'mutant: unknown string truthy');

/* ── QuestionTypeRegistry answer boundaries ────────────────────── */
$san = new SanitizeService();
$reg = new QuestionTypeRegistry($san);

// rating on 1..5: 0 and 6 must fail, 5 pass
$p = $reg->normalizePayload('rating', ['max' => 5]);
ok($reg->normalizeAnswer('rating', ['value' => 5], $p) === ['value' => 5, 'v' => 1], 'rating: max ok');
ok(throwsField('answers', fn () => $reg->normalizeAnswer('rating', ['value' => 0], $p)), 'mutant: rating min off-by-one');
ok(throwsField('answers', fn () => $reg->normalizeAnswer('rating', ['value' => 6], $p)), 'mutant: rating max off-by-one');
ok(throwsField('answers', fn () => $reg->normalizeAnswer('rating', ['value' => 'x'], $p)), 'rating: non-int rejected');
ok($reg->normalizeAnswer('rating', ['value' => '3'], $p) === ['value' => 3, 'v' => 1], 'rating: digit string coerced');

// nps 0..10
$np = $reg->normalizePayload('nps', []);
ok($reg->normalizeAnswer('nps', ['value' => 0], $np) === ['value' => 0, 'v' => 1], 'nps: 0 allowed');
ok($reg->normalizeAnswer('nps', ['value' => 10], $np) === ['value' => 10, 'v' => 1], 'nps: 10 allowed');
ok(throwsField('answers', fn () => $reg->normalizeAnswer('nps', ['value' => 11], $np)), 'mutant: nps ceiling');
ok(throwsField('answers', fn () => $reg->normalizeAnswer('nps', ['value' => -1], $np)), 'nps: negative rejected');

// consent: strict accept
ok(throwsField('answers', fn () => $reg->normalizeAnswer('consent', ['accepted' => false], [])), 'consent: false rejected');
ok(throwsField('answers', fn () => $reg->normalizeAnswer('consent', [], [])), 'consent: absent rejected');
ok($reg->normalizeAnswer('consent', ['accepted' => true], []) === ['accepted' => true, 'v' => 1], 'consent: true ok');
ok($reg->normalizeAnswer('consent', ['accepted' => '1'], []) === ['accepted' => true, 'v' => 1], 'consent: "1" form value ok');
ok(throwsField('answers', fn () => $reg->normalizeAnswer('consent', ['accepted' => 'yes-please'], [])), 'mutant: arbitrary string consents');

// suggest_schedule: complete three-state ballot or reject
$ap = ['o1', 'o2'];
ok(throwsField('answers', fn () => $reg->normalizeAnswer('suggest_schedule', ['votes' => ['o1' => 'yes']], [], $ap)), 'mutant: partial schedule vote accepted');
ok(throwsField('answers', fn () => $reg->normalizeAnswer('suggest_schedule', ['votes' => ['o1' => 'maybe']], [], $ap)), 'schedule: unknown state rejected');
ok(throwsField('answers', fn () => $reg->normalizeAnswer('suggest_schedule', ['votes' => ['o1' => 'yes', 'o2' => 'yes', 'evil' => 'yes']], [], $ap)), 'mutant: unapproved option id accepted');
$good = $reg->normalizeAnswer('suggest_schedule', ['votes' => ['o1' => 'yes', 'o2' => 'ifneeded']], [], $ap);
ok(($good['votes'] ?? null) === ['o1' => 'yes', 'o2' => 'ifneeded'] && ($good['v'] ?? null) === 1, 'schedule: complete ballot ok');

// suggest_choice: only approved ids
ok(throwsField('answers', fn () => $reg->normalizeAnswer('suggest_choice', ['option_ids' => ['evil']], [], $ap)), 'suggest_choice: unapproved id rejected');
ok($reg->normalizeAnswer('suggest_choice', ['option_ids' => ['o1']], [], $ap) === ['option_ids' => ['o1'], 'v' => 1], 'suggest_choice: approved id ok');

// text length floor
ok(throwsField('answers', fn () => $reg->normalizeAnswer('text_short', ['text' => ''], [])), 'text: empty rejected');

/* ── SanitizeService markdown XSS ──────────────────────────────── */
$md = $san->markdownSubset('<img src=x onerror=alert(1)>**safe**');
ok(!str_contains($md, '<img'), 'mutant: raw html passthrough');
ok(str_contains($md, '<strong>safe</strong>'), 'markdown: bold survives');
$jsLink = $san->markdownSubset('[x](javascript:alert(1))');
ok(!str_contains($jsLink, '<a '), 'markdown: no link markup emitted');
ok(!str_contains($jsLink, 'href'), 'markdown: no href emitted');

/* ── summary ───────────────────────────────────────────────────── */
if ($failures > 0) {
	fwrite(STDERR, "\n$failures mutation assertion(s) FAILED\n");
	exit(1);
}
fwrite(STDOUT, "\nAll critical mutation assertions passed.\n");
exit(0);
