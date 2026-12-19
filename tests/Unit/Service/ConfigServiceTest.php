<?php
declare(strict_types=1);

namespace OCA\SurveyCheck\Tests\Unit\Service;

use OCA\SurveyCheck\Exception\ValidationException;
use OCA\SurveyCheck\Service\ConfigService;
use OCP\IAppConfig;
use PHPUnit\Framework\TestCase;

final class ConfigServiceTest extends TestCase
{
	private function service(array $stored = []): ConfigService
	{
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueString')->willReturnCallback(
			static fn (string $app, string $key, string $default = ''): string =>
				$stored[$key] ?? $default);
		return new ConfigService($appConfig);
	}

	public function testUnsetToggleFallsBackToShippedDefault(): void
	{
		$svc = $this->service();
		self::assertTrue($svc->getBool('public_links'));
		self::assertFalse($svc->getBool('custom_themes'));
	}

	public function testStringFalseCoercesToFalseNotTrue(): void
	{
		// form-encoded "false" must never be truthy — the classic family bug.
		$svc = $this->service(['public_links' => 'false']);
		self::assertFalse($svc->getBool('public_links'));
		$svc = $this->service(['public_links' => '0']);
		self::assertFalse($svc->getBool('public_links'));
	}

	public function testStringTrueCoercesToTrue(): void
	{
		foreach (['1', 'true', 'yes', 'on'] as $v) {
			self::assertTrue($this->service(['custom_themes' => $v])->getBool('custom_themes'), "value $v");
		}
	}

	public function testValueStoredWithAnotherTypeDoesNotTakeTheInstanceDown(): void
	{
		// occ config:app:set --type=boolean stores a bool. Every page then read
		// it as string and the login page itself returned 500.
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueString')->willThrowException(
			new \OCP\Exceptions\AppConfigTypeConflictException());
		$appConfig->method('getValueBool')->willReturn(true);
		$svc = new ConfigService($appConfig);
		self::assertSame('1', $svc->get('custom_themes'));
		self::assertTrue($svc->getBool('custom_themes'));
	}

	public function testReminderOffsetsParsesOnlyPositiveIntegers(): void
	{
		$svc = $this->service(['reminder_offsets' => '3, abc, 7, 0, -2, 14']);
		self::assertSame([3, 7, 14], $svc->reminderOffsets());
	}

	public function testReminderOffsetsFallsBackToDefaultWhenEmpty(): void
	{
		$svc = $this->service(['reminder_offsets' => 'abc,,']);
		self::assertSame([3, 7], $svc->reminderOffsets());
	}

	public function testReminderOffsetsDedupe(): void
	{
		$svc = $this->service(['reminder_offsets' => '3,3,7']);
		self::assertSame([3, 7], $svc->reminderOffsets());
	}

	public function testSaveFlagsRejectsUnknownKeys(): void
	{
		$this->expectException(ValidationException::class);
		$this->service()->saveFlags(['nonexistent_flag' => true], 'admin');
	}

	public function testGetAllNeverExposesArbitraryKeys(): void
	{
		// getAll backs the settings export — it must be a fixed key universe,
		// not whatever happens to be stored.
		$all = $this->service()->getAll();
		$expected = array_merge(
			array_keys(ConfigService::DEFAULTS),
			array_keys(ConfigService::TOGGLES));
		foreach (array_keys($all) as $key) {
			self::assertContains($key, $expected);
		}
	}
}
