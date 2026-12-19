<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\Service;

use OCP\Exceptions\AppConfigTypeConflictException;
use OCP\IAppConfig;

/**
 * Instance toggles (spec §3.3). Read fresh per request — a flipped toggle
 * takes effect on the next call, not the next login.
 */
class ConfigService
{
	public const TOGGLES = [
		'public_links' => true,
		'identified_mode' => true,
		'external_invites' => true,
		'guest_page_branding' => true,
		'embeds' => true,
		'ai_enabled' => true,
		'custom_themes' => false,
		'nojs_enabled' => true,
	];

	/** Default retention horizon in months (0 = keep forever). */
	public const DEFAULTS = [
		'retention_months' => '0',
		'reminder_max' => '3',
		'reminder_offsets' => '3,7',
		'org_name' => '',
		'access_mode' => 'open',
		'access_groups' => '',
		'access_users' => '',
		'license_key' => '',
		'license_signature' => '',
		'default_theme_id' => '',
		'invite_cap_free' => '100',
		'link_cap_free' => '1',
	];

	public function __construct(
		private readonly IAppConfig $appConfig,
	) {
	}

	public function get(string $key): string
	{
		$default = self::DEFAULTS[$key] ?? '';
		try {
			return $this->appConfig->getValueString('surveycheck', $key, $default);
		} catch (AppConfigTypeConflictException) {
			// A value written with another type (occ config:app:set
			// --type=boolean, or a sibling tool) must never take the whole
			// instance down: Capabilities loads this on every page, login
			// included. Read it back as whatever type it actually is.
			foreach (['bool', 'int', 'float', 'array'] as $type) {
				try {
					return match ($type) {
						'bool' => $this->appConfig->getValueBool('surveycheck', $key) ? '1' : '0',
						'int' => (string)$this->appConfig->getValueInt('surveycheck', $key),
						'float' => (string)$this->appConfig->getValueFloat('surveycheck', $key),
						'array' => implode(',', $this->appConfig->getValueArray('surveycheck', $key)),
					};
				} catch (AppConfigTypeConflictException) {
					continue;
				}
			}
			return $default;
		}
	}

	public function set(string $key, string $value): void
	{
		$this->appConfig->setValueString('surveycheck', $key, $value);
	}

	public function setSensitive(string $key, string $value): void
	{
		$this->appConfig->setValueString('surveycheck', $key, $value, false, true);
	}

	public function delete(string $key): void
	{
		$this->appConfig->deleteKey('surveycheck', $key);
	}

	public function getBool(string $key): bool
	{
		$v = $this->get($key);
		if (array_key_exists($key, self::TOGGLES)) {
			// Unset key = shipped default; stored values are form-encoded
			// "1"/"0"/"true"/"false" — coerce, never truthiness on "false".
			if ($v === '') {
				return self::TOGGLES[$key];
			}
			return in_array(strtolower($v), ['1', 'true', 'yes', 'on'], true);
		}
		return in_array(strtolower($v), ['1', 'true', 'yes', 'on'], true);
	}

	public function setBool(string $key, bool $value): void
	{
		$this->set($key, $value ? '1' : '0');
	}

	public function getInt(string $key): int
	{
		return (int)$this->get($key);
	}

	/** @return array<string,string> */
	public function getAll(): array
	{
		$out = self::DEFAULTS;
		foreach (self::TOGGLES as $k => $default) {
			$out[$k] = $this->getBool($k) ? '1' : '0';
		}
		return $out;
	}

	/** @return list<string> reminder offsets in days before due_at */
	public function reminderOffsets(): array
	{
		$out = [];
		foreach (explode(',', $this->get('reminder_offsets')) as $part) {
			$part = trim($part);
			if (ctype_digit($part) && (int)$part > 0) {
				$out[] = (int)$part;
			}
		}
		return $out === [] ? [3, 7] : array_values(array_unique($out));
	}

	/**
	 * Admin flags view — the TOGGLES allowlist only (secrets like
	 * license keys never leave through this API).
	 *
	 * @return array<string,bool>
	 */
	public function exportPublicFlags(): array
	{
		$out = [];
		foreach (array_keys(self::TOGGLES) as $key) {
			$out[$key] = $this->getBool($key);
		}
		return $out;
	}

	/**
	 * Save admin flags — unknown keys are rejected, not silently
	 * dropped (fail-closed; a typo must surface).
	 *
	 * @param array<string,mixed> $flags
	 * @throws \OCA\SurveyCheck\Exception\ValidationException
	 */
	public function saveFlags(array $flags, string $actorUid): void
	{
		foreach ($flags as $key => $value) {
			if (!array_key_exists((string)$key, self::TOGGLES)) {
				throw \OCA\SurveyCheck\Exception\ValidationException::field('flags', 'flag_unknown');
			}
			// api-security §4: form-encoded "false" is a string.
			$bool = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
			if ($bool === null) {
				throw \OCA\SurveyCheck\Exception\ValidationException::field('flags', 'flag_invalid');
			}
			$this->setBool((string)$key, $bool);
		}
	}
}
