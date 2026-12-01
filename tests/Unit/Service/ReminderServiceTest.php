<?php

declare(strict_types=1);

namespace OCA\SurveyCheck\Tests\Unit\Service;

use OCA\SurveyCheck\Db\AssignmentMapper;
use OCA\SurveyCheck\Db\InvitationMapper;
use OCA\SurveyCheck\Db\ParticipationMapper;
use OCA\SurveyCheck\Db\SurveyMapper;
use OCA\SurveyCheck\Service\AuditService;
use OCA\SurveyCheck\Service\ConfigService;
use OCA\SurveyCheck\Service\OutboxService;
use OCA\SurveyCheck\Service\ReminderService;
use PHPUnit\Framework\TestCase;

final class ReminderServiceTest extends TestCase
{
	private function service(array $offsets, int $max): ReminderService
	{
		$config = $this->createMock(ConfigService::class);
		$config->method('reminderOffsets')->willReturn($offsets);
		$config->method('getInt')->with('reminder_max')->willReturn($max);
		return new ReminderService($config, $this->createMock(SurveyMapper::class),
			$this->createMock(AssignmentMapper::class), $this->createMock(ParticipationMapper::class),
			$this->createMock(InvitationMapper::class), $this->createMock(OutboxService::class),
			$this->createMock(AuditService::class));
	}

	private static function day(string $d): \DateTime
	{
		return new \DateTime($d . ' 12:00:00', new \DateTimeZone('UTC'));
	}

	public function testOffsetCrossedTodayIsDue(): void
	{
		// due 2026-12-10, offsets [3,7] → reminder days 12-07 and 12-03; today 12-07 crossed one.
		self::assertSame(3, $this->service([3, 7], 3)->dueOffset(
			self::day('2026-12-07'), self::day('2026-12-10'), 0));
	}

	public function testNothingDueBeforeTheFirstBoundary(): void
	{
		self::assertNull($this->service([3, 7], 3)->dueOffset(
			self::day('2026-12-02'), self::day('2026-12-10'), 0));
	}

	public function testEarliestCrossedOffsetIsReturnedNotTheLatest(): void
	{
		// Both boundaries crossed but zero sent → the first due offset wins.
		self::assertSame(3, $this->service([3, 7], 3)->dueOffset(
			self::day('2026-12-08'), self::day('2026-12-10'), 0));
	}

	public function testFullySentLadderSuppressesFurtherReminders(): void
	{
		// crossed=2, sent=2 → nothing left to send.
		self::assertNull($this->service([3, 7], 3)->dueOffset(
			self::day('2026-12-08'), self::day('2026-12-10'), 2));
	}

	public function testSecondCrossedOffsetDueWhenOneAlreadySent(): void
	{
		// crossed=2, sent=1 → one more due, still the earliest permissible.
		self::assertSame(3, $this->service([3, 7], 3)->dueOffset(
			self::day('2026-12-09'), self::day('2026-12-10'), 1));
	}

	public function testMaxCapStopsReminders(): void
	{
		self::assertNull($this->service([3, 7], 1)->dueOffset(
			self::day('2026-12-08'), self::day('2026-12-10'), 1));
	}

	public function testNeverNagsOnOrAfterTheDeadline(): void
	{
		$svc = $this->service([3, 7], 3);
		self::assertNull($svc->dueOffset(self::day('2026-12-10'), self::day('2026-12-10'), 0));
		self::assertNull($svc->dueOffset(self::day('2026-12-11'), self::day('2026-12-10'), 0));
	}

	public function testConfiguredZeroMaxFallsBackToDefaultThree(): void
	{
		// getInt returns 0 → `?: 3` default applies → count 3 already maxed.
		self::assertNull($this->service([3], 0)->dueOffset(
			self::day('2026-12-08'), self::day('2026-12-10'), 3));
	}
}
