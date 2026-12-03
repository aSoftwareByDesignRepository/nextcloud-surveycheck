<?php

declare(strict_types=1);

namespace OCA\SurveyCheck\Tests\Unit\Service;

use OCA\SurveyCheck\Db\Theme;
use OCA\SurveyCheck\Db\ThemeMapper;
use OCA\SurveyCheck\Service\AuditService;
use OCA\SurveyCheck\Service\ConfigService;
use OCA\SurveyCheck\Service\LicenseService;
use OCA\SurveyCheck\Service\ThemeService;
use OCP\IURLGenerator;
use PHPUnit\Framework\TestCase;

class ThemeServiceTest extends TestCase
{
	public function testContrastRatioClassicPairs(): void
	{
		$svc = new \ReflectionClass(ThemeService::class);
		$m = $svc->getMethod('contrastRatio');
		$svc2 = $svc->newInstanceWithoutConstructor();
		$black = $m->invoke($svc2, '#000000', '#ffffff');
		$this->assertEqualsWithDelta(21.0, $black, 0.1);
		$same = $m->invoke($svc2, '#abcdef', '#abcdef');
		$this->assertEqualsWithDelta(1.0, $same, 0.01);
	}

	public function testAaThresholds(): void
	{
		$svc = (new \ReflectionClass(ThemeService::class))->newInstanceWithoutConstructor();
		$this->assertTrue($svc->contrastRatio('#000000', '#ffffff') >= 4.5);
		$this->assertFalse($svc->contrastRatio('#888888', '#aaaaaa') >= 4.5);
	}

	public function testCustomThemeSaveIsRefusedBeforePersistenceWithoutLicenseOrToggle(): void
	{
		foreach ([[false, true], [true, false]] as [$licensed, $enabled]) {
			$themes = $this->createMock(ThemeMapper::class);
			$themes->expects(self::never())->method('insert');
			$config = $this->createMock(ConfigService::class);
			$config->method('getBool')->with('custom_themes')->willReturn($enabled);
			$license = $this->createMock(LicenseService::class);
			$license->method('allows')->with(LicenseService::CAP_CUSTOM_THEMES)->willReturn($licensed);
			try {
				$this->service($themes, $config, $license)->save(null, 'Brand', ThemeService::PRESETS['cloud'], 'owner');
				self::fail('Custom themes must fail closed without both license and toggle.');
			} catch (\OCA\SurveyCheck\Exception\DomainException $error) {
				self::assertSame('license_required', $error->errorCode);
			}
		}
	}

	public function testContrastFailureNamesEveryFailingPairAndNeverPersists(): void
	{
		$tokens = ThemeService::PRESETS['cloud'];
		$tokens['text'] = '#ffffff';
		$tokens['surface'] = '#ffffff';
		$tokens['bg'] = '#ffffff';
		$themes = $this->createMock(ThemeMapper::class);
		$themes->expects(self::never())->method('insert');
		$config = $this->createMock(ConfigService::class);
		$config->method('getBool')->willReturn(true);
		$license = $this->createMock(LicenseService::class);
		$license->method('allows')->willReturn(true);
		try {
			$this->service($themes, $config, $license)->save(null, 'Brand', $tokens, 'owner');
			self::fail('Low-contrast respondent themes must be refused.');
		} catch (\OCA\SurveyCheck\Exception\ValidationException $error) {
			self::assertSame('contrast_gate', $error->getMessage());
			self::assertArrayHasKey('text_on_bg', $error->getFields());
			self::assertArrayHasKey('text_on_surface', $error->getFields());
		}
	}

	public function testLicensedThemeSaveNormalizesTokensBeforeInsert(): void
	{
		$tokens = ThemeService::PRESETS['forest'];
		$tokens['primary'] = '#1B5E20';
		$tokens['font'] = 'unexpected-font';
		$themes = $this->createMock(ThemeMapper::class);
		$themes->expects(self::once())->method('insert')->willReturnCallback(static function (Theme $theme): Theme {
			$stored = json_decode($theme->getTokensJson(), true);
			self::assertSame('#1b5e20', $stored['primary']);
			self::assertSame('system', $stored['font']);
			$theme->setId(9);
			return $theme;
		});
		$config = $this->createMock(ConfigService::class);
		$config->method('getBool')->willReturn(true);
		$license = $this->createMock(LicenseService::class);
		$license->method('allows')->willReturn(true);
		$theme = $this->service($themes, $config, $license)->save(null, 'Brand', $tokens, 'owner');
		self::assertSame(9, $theme->getId());
	}

	private function service(ThemeMapper $themes, ConfigService $config, LicenseService $license): ThemeService
	{
		return new ThemeService($themes, $config, $license,
			$this->createMock(IURLGenerator::class), $this->createMock(AuditService::class));
	}

	public function testPresetsAllPassAa(): void
	{
		$svc = (new \ReflectionClass(ThemeService::class))->newInstanceWithoutConstructor();
		foreach (ThemeService::PRESETS as $name => $tokens) {
			$ratio = $svc->contrastRatio($tokens['text'], $tokens['surface']);
			$this->assertGreaterThanOrEqual(4.5, $ratio, "preset {$name} text↔surface");
			$ratio = $svc->contrastRatio($tokens['on_primary'], $tokens['primary']);
			$this->assertGreaterThanOrEqual(4.5, $ratio, "preset {$name} on_primary↔primary");
		}
	}
}
