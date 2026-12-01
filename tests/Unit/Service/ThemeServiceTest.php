<?php

declare(strict_types=1);

namespace OCA\SurveyCheck\Tests\Unit\Service;

use OCA\SurveyCheck\Service\ThemeService;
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
