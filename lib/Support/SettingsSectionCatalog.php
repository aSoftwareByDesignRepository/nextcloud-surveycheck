<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\Support;

/**
 * Settings section catalog (SETTINGS-PAGES-STANDARD §2): the single source of
 * truth for slugs. The route requirement, the sidebar sub-list, the in-page
 * chip bar and the template dispatcher all derive from this list.
 *
 * Values are English source labels; renderers translate them with IL10N.
 */
final class SettingsSectionCatalog
{
	/** Ordered map slug → short nav/H1 label. The first entry is the default. */
	public const SECTIONS = [
		'access' => 'Access',
		'features' => 'Features',
		'retention' => 'Data retention',
		'admins' => 'App admins',
		'license' => 'License',
		'themes' => 'Themes',
		'surfaces' => 'Public surfaces',
		'privacy' => 'Privacy',
		'transfer' => 'Transfer',
		'support' => 'Support',
	];

	/** @return list<string> */
	public static function slugs(): array
	{
		return array_keys(self::SECTIONS);
	}

	/** Pipe-joined allowlist for the `{section}` route requirement. */
	public static function routeRequirement(): string
	{
		return implode('|', self::slugs());
	}

	public static function defaultSection(): string
	{
		return self::slugs()[0];
	}

	public static function isAllowed(string $slug): bool
	{
		return isset(self::SECTIONS[$slug]);
	}

	/** Literal slug → template partial map (never built from request text). */
	public static function partialFor(string $slug): string
	{
		$map = [
			'access' => 'access',
			'features' => 'features',
			'retention' => 'retention',
			'admins' => 'admins',
			'license' => 'license',
			'themes' => 'themes',
			'surfaces' => 'surfaces',
			'privacy' => 'privacy',
			'transfer' => 'transfer',
			'support' => 'support',
		];
		return $map[$slug] ?? $map[self::defaultSection()];
	}
}
