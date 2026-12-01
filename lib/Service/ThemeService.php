<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\Service;

use OCA\SurveyCheck\Db\Survey;
use OCA\SurveyCheck\Db\Theme;
use OCA\SurveyCheck\Db\ThemeMapper;
use OCA\SurveyCheck\Exception\DomainException;
use OCA\SurveyCheck\Exception\ValidationException;
use OCP\IURLGenerator;

/**
 * Respondent theming (spec §10.9, MH-27): applies to guest pages, mails,
 * board reports, QR posters — NEVER the in-app chrome (check-shell slate
 * is family law).
 *
 * Resolution chain: survey.theme_id → org default_theme_id → NC-theming
 * inheritance → neutral fallback. Custom themes require the license cap
 * AND pass the WCAG AA contrast gate at SAVE time (NN-21 — a theme that
 * fails contrast is refused, never "warned").
 */
class ThemeService
{
	/** Token set every theme resolves to — all must contrast AA on surface. */
	public const TOKEN_KEYS = [
		'bg', 'surface', 'text', 'muted', 'primary', 'on_primary',
		'border', 'accent', 'danger', 'danger_text', 'radius', 'font',
	];

	/**
	 * ≥6 WCAG-AA pre-validated presets (§10.9): each primary/on_primary and
	 * text/bg pair verified ≥4.5:1 (7:1 where feasible). Values are
	 * deliberate — do not "tune" without re-running the contrast gate.
	 */
	public const PRESETS = [
		'cloud' => [
			'name' => 'Nextcloud Cloud',
			'bg' => '#f5f7fa', 'surface' => '#ffffff', 'text' => '#1f2937',
			'muted' => '#57606a', 'primary' => '#00679e', 'on_primary' => '#ffffff',
			'border' => '#d0d7de', 'accent' => '#00679e', 'danger' => '#cf222e',
			'danger_text' => '#ffffff', 'radius' => '10px', 'font' => 'system',
		],
		'forest' => [
			'name' => 'Forest',
			'bg' => '#f2f6f2', 'surface' => '#ffffff', 'text' => '#1a2e1a',
			'muted' => '#4a5d4a', 'primary' => '#1b5e20', 'on_primary' => '#ffffff',
			'border' => '#cfd8cf', 'accent' => '#1b5e20', 'danger' => '#b71c1c',
			'danger_text' => '#ffffff', 'radius' => '10px', 'font' => 'system',
		],
		'slate' => [
			'name' => 'Slate',
			'bg' => '#f1f5f9', 'surface' => '#ffffff', 'text' => '#0f172a',
			'muted' => '#475569', 'primary' => '#334155', 'on_primary' => '#ffffff',
			'border' => '#cbd5e1', 'accent' => '#334155', 'danger' => '#b91c1c',
			'danger_text' => '#ffffff', 'radius' => '8px', 'font' => 'system',
		],
		'sun' => [
			'name' => 'Sun',
			'bg' => '#fffbf0', 'surface' => '#ffffff', 'text' => '#292524',
			'muted' => '#57534e', 'primary' => '#92400e', 'on_primary' => '#ffffff',
			'border' => '#e7e0cf', 'accent' => '#92400e', 'danger' => '#b91c1c',
			'danger_text' => '#ffffff', 'radius' => '12px', 'font' => 'system',
		],
		'night' => [
			'name' => 'Night (high-contrast dark)',
			'bg' => '#0b1220', 'surface' => '#131c30', 'text' => '#f4f7fb',
			'muted' => '#b8c4d6', 'primary' => '#7ab3ff', 'on_primary' => '#0b1220',
			'border' => '#2a3a57', 'accent' => '#7ab3ff', 'danger' => '#ff8a8a',
			'danger_text' => '#0b1220', 'radius' => '10px', 'font' => 'system',
		],
		'paper' => [
			'name' => 'Paper (print-first)',
			'bg' => '#ffffff', 'surface' => '#ffffff', 'text' => '#111111',
			'muted' => '#444444', 'primary' => '#1a1a1a', 'on_primary' => '#ffffff',
			'border' => '#999999', 'accent' => '#1a1a1a', 'danger' => '#8b0000',
			'danger_text' => '#ffffff', 'radius' => '2px', 'font' => 'serif',
		],
		'berry' => [
			'name' => 'Berry',
			'bg' => '#faf5f8', 'surface' => '#ffffff', 'text' => '#2b1a26',
			'muted' => '#635060', 'primary' => '#8e1065', 'on_primary' => '#ffffff',
			'border' => '#e3cfdd', 'accent' => '#8e1065', 'danger' => '#b91c1c',
			'danger_text' => '#ffffff', 'radius' => '14px', 'font' => 'system',
		],
	];

	public function __construct(
		private readonly ThemeMapper $themes,
		private readonly ConfigService $config,
		private readonly LicenseService $license,
		private readonly IURLGenerator $url,
		private readonly AuditService $audit,
	) {
	}

	/**
	 * Resolve the effective token set for a survey.
	 *
	 * @return array{source:string,tokens:array<string,string>}
	 */
	public function resolve(?Survey $survey): array
	{
		if ($survey !== null && $survey->getThemeId() !== null) {
			$theme = $this->themes->find($survey->getThemeId());
			if ($theme !== null) {
				return $this->fromRow($theme, 'survey');
			}
		}
		$defaultId = $this->config->get('default_theme_id');
		if ($defaultId !== '' && ctype_digit($defaultId)) {
			$theme = $this->themes->find((int)$defaultId);
			if ($theme !== null) {
				return $this->fromRow($theme, 'org_default');
			}
		}
		// NC-theming inheritance: primary color from instance theming.
		$primary = $this->ncPrimaryColor();
		if ($primary !== null) {
			$base = self::PRESETS['cloud'];
			$base['primary'] = $primary;
			$base['accent'] = $primary;
			// Inheritance may not contrast — run the same gate; fall back to
			// the preset primary when the instance color fails AA.
			if ($this->contrastRatio($base['primary'], $base['on_primary']) < 4.5) {
				$base['on_primary'] = $this->bestOnColor($base['primary']);
			}
			if ($this->contrastRatio($base['primary'], $base['on_primary']) < 4.5) {
				$base['primary'] = self::PRESETS['cloud']['primary'];
				$base['accent'] = self::PRESETS['cloud']['accent'];
				$base['on_primary'] = self::PRESETS['cloud']['on_primary'];
			}
			return ['source' => 'nc_theming', 'tokens' => $base];
		}
		return ['source' => 'preset:cloud', 'tokens' => self::PRESETS['cloud']];
	}

	private function fromRow(Theme $theme, string $source): array
	{
		$tokens = json_decode((string)$theme->getTokensJson(), true);
		if (!is_array($tokens)) {
			return ['source' => 'preset:cloud', 'tokens' => self::PRESETS['cloud']];
		}
		return ['source' => $source . ':' . $theme->getId(), 'tokens' => $tokens];
	}

	/**
	 * Save (create/update) a custom theme — license-gated AND contrast-gated
	 * (NN-21): every required pair must pass WCAG 2.1 AA (≥4.5:1 text,
	 * ≥3:1 large/UI). Failure is a refusal, never a warning.
	 *
	 * @param array<string,string> $tokens
	 * @throws DomainException license_required|contrast_gate
	 */
	public function save(?int $id, string $name, array $tokens, string $actorUid): Theme
	{
		if (!$this->license->allows(LicenseService::CAP_CUSTOM_THEMES)
			|| !$this->config->getBool('custom_themes')) {
			throw new DomainException('license_required', 'Custom themes require a SurveyCheck license.', 403);
		}
		$name = trim($name);
		if ($name === '' || mb_strlen($name) > 128) {
			throw ValidationException::field('name', 'name_invalid');
		}
		$clean = $this->validateTokens($tokens); // throws on contrast fail

		$theme = $id !== null ? $this->themes->find($id) : new Theme();
		if ($theme === null) {
			throw ValidationException::notFound();
		}
		$theme->setScope('org');
		$theme->setName($name);
		$theme->setTokensJson((string)json_encode($clean, JSON_THROW_ON_ERROR));
		$theme->setCreatedBy($actorUid);
		$now = new \DateTime('now', new \DateTimeZone('UTC'));
		if ($id === null) {
			$theme->setCreatedAt($now);
		}
		$theme->setUpdatedAt($now);
		$theme = $id === null ? $this->themes->insert($theme) : $this->themes->update($theme);
		$this->audit->record('theme.save', $actorUid, null, ['kind' => $name]);
		return $theme;
	}

	/**
	 * WCAG 2.1 AA contrast gate (NN-21). Returns the normalized token map.
	 *
	 * Required pairs (all ≥4.5:1):
	 *   text↔bg, text↔surface, muted↔surface (≥3:1 allowed for muted only),
	 *   on_primary↔primary, danger_text↔danger, primary↔surface (≥3:1 UI)
	 *
	 * @throws ValidationException fields = failing pairs
	 */
	public function validateTokens(array $tokens): array
	{
		$clean = [];
		foreach (self::TOKEN_KEYS as $key) {
			$v = $tokens[$key] ?? self::PRESETS['cloud'][$key];
			if (in_array($key, ['radius', 'font'], true)) {
				$clean[$key] = $key === 'radius'
					? (preg_match('/^\d{1,2}px$/', (string)$v) ? (string)$v : '10px')
					: (in_array($v, ['system', 'serif', 'mono'], true) ? $v : 'system');
				continue;
			}
			if (!is_string($v) || preg_match('/^#[0-9a-fA-F]{6}$/', $v) !== 1) {
				throw ValidationException::field($key, 'color_invalid');
			}
			$clean[$key] = strtolower($v);
		}
		$failures = [];
		$pairs = [
			['text', 'bg', 4.5], ['text', 'surface', 4.5],
			['muted', 'surface', 3.0], ['on_primary', 'primary', 4.5],
			['danger_text', 'danger', 4.5], ['primary', 'surface', 3.0],
		];
		foreach ($pairs as [$fg, $bg, $min]) {
			if ($this->contrastRatio($clean[$fg], $clean[$bg]) < $min) {
				$failures[$fg . '_on_' . $bg] = 'contrast_below_' . str_replace('.', '_', (string)$min);
			}
		}
		if ($failures !== []) {
			throw new ValidationException('contrast_gate', 'contrast_gate', $failures);
		}
		return $clean;
	}

	/** WCAG relative-luminance contrast ratio (§10.9 normative math). */
	public function contrastRatio(string $fg, string $bg): float
	{
		$l1 = $this->relativeLuminance($fg);
		$l2 = $this->relativeLuminance($bg);
		$hi = max($l1, $l2);
		$lo = min($l1, $l2);
		return ($hi + 0.05) / ($lo + 0.05);
	}

	private function relativeLuminance(string $hex): float
	{
		$r = hexdec(substr($hex, 1, 2)) / 255;
		$g = hexdec(substr($hex, 3, 2)) / 255;
		$b = hexdec(substr($hex, 5, 2)) / 255;
		$lin = static fn(float $c): float => $c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
		return 0.2126 * $lin($r) + 0.7152 * $lin($g) + 0.0722 * $lin($b);
	}

	private function bestOnColor(string $bg): string
	{
		return $this->contrastRatio('#ffffff', $bg) >= $this->contrastRatio('#000000', $bg)
			? '#ffffff' : '#000000';
	}

	private function ncPrimaryColor(): ?string
	{
		// Use the public theming facade rather than reading the theming app's
		// private appconfig namespace — that key is not SurveyCheck config and
		// must never enter the app's transfer manifest.
		try {
			$v = \OCP\Server::get(\OCP\Defaults::class)->getColorPrimary();
		} catch (\Throwable) {
			return null;
		}
		return preg_match('/^#[0-9a-fA-F]{6}$/', $v) === 1 ? strtolower($v) : null;
	}

	/**
	 * @return array<string,array<string,string>> preset key → tokens
	 */
	public function presets(): array
	{
		return self::PRESETS;
	}
}
