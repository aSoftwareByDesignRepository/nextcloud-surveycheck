<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\Tests\Unit\Support;

use OCA\SurveyCheck\Support\SettingsSectionCatalog;
use PHPUnit\Framework\TestCase;

/**
 * SETTINGS-PAGES-STANDARD §2: catalog ↔ route requirement ↔ template
 * dispatcher ↔ chip/nav source must stay one list (drift = dead links).
 */
final class SettingsSectionCatalogTest extends TestCase
{
	public function testRouteRequirementIsDerivedFromTheCatalog(): void
	{
		$routes = require __DIR__ . '/../../../appinfo/routes.php';
		$settings = null;
		foreach ($routes['routes'] as $route) {
			if (($route['name'] ?? '') === 'page#settings') {
				$settings = $route;
				break;
			}
		}
		self::assertNotNull($settings, 'page#settings route exists');
		self::assertSame('/settings/{section}', $settings['url']);
		self::assertSame(
			SettingsSectionCatalog::routeRequirement(),
			$settings['requirements']['section'] ?? null,
			'route allowlist must be the catalog, not a hand-kept copy');
	}

	public function testEverySectionHasALiteralPartialThatExists(): void
	{
		$dir = __DIR__ . '/../../../templates/parts/settings/';
		foreach (SettingsSectionCatalog::slugs() as $slug) {
			$partial = SettingsSectionCatalog::partialFor($slug);
			self::assertFileExists($dir . $partial . '.php', "partial for $slug");
		}
	}

	public function testUnknownSectionIsRejectedAndNeverBecomesAPath(): void
	{
		self::assertFalse(SettingsSectionCatalog::isAllowed('../../etc/passwd'));
		self::assertFalse(SettingsSectionCatalog::isAllowed('bogus'));
		// fail closed to the default partial, never to request text
		self::assertSame(
			SettingsSectionCatalog::partialFor(SettingsSectionCatalog::defaultSection()),
			SettingsSectionCatalog::partialFor('../../etc/passwd'));
	}

	public function testDefaultIsTheFirstSectionAndAllowed(): void
	{
		self::assertSame('access', SettingsSectionCatalog::defaultSection());
		self::assertTrue(SettingsSectionCatalog::isAllowed(SettingsSectionCatalog::defaultSection()));
	}
}
