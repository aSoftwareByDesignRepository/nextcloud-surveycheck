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

	// ── US-042 manual one-click run ────────────────────────────────

	/**
	 * @param list<\OCA\SurveyCheck\Db\Participation> $parts
	 * @param list<\OCA\SurveyCheck\Db\Invitation> $invs
	 * @param array<string,int> $enqueueReturns dedupe-key → outbox id (missing key = null/dedupe)
	 * @return array{0:ReminderService,1:FakeReminderOutbox,2:ParticipationMapper&\PHPUnit\Framework\MockObject\MockObject,3:InvitationMapper&\PHPUnit\Framework\MockObject\MockObject}
	 */
	private function manualHarness(array $parts, array $invs, array $enqueueReturns, int $max = 3, ?AuditService $audit = null): array
	{
		$config = $this->createMock(ConfigService::class);
		$config->method('getInt')->with('reminder_max')->willReturn($max);
		$participations = $this->createMock(ParticipationMapper::class);
		$participations->method('listForSurvey')->willReturn($parts);
		$invitations = $this->createMock(InvitationMapper::class);
		$invitations->method('listForSurvey')->willReturn($invs);
		$outbox = new FakeReminderOutbox($enqueueReturns);
		$svc = new ReminderService($config, $this->createMock(SurveyMapper::class),
			$this->createMock(AssignmentMapper::class), $participations,
			$invitations, $outbox, $audit ?? $this->createMock(AuditService::class));
		return [$svc, $outbox, $participations, $invitations];
	}

	private static function survey(): \OCA\SurveyCheck\Db\Survey
	{
		$s = new \OCA\SurveyCheck\Db\Survey();
		$s->setId(7);
		$s->setTitle('Pulse');
		return $s;
	}

	private static function part(int $id, int $count, ?string $uid = 'alice', ?\DateTime $last = null): \OCA\SurveyCheck\Db\Participation
	{
		$p = new \OCA\SurveyCheck\Db\Participation();
		$p->setId($id);
		$p->setRemindedCount($count);
		$p->setRespondentUid($uid);
		$p->setLastRemindedAt($last);
		return $p;
	}

	private static function inv(int $id, string $status, int $count): \OCA\SurveyCheck\Db\Invitation
	{
		$i = new \OCA\SurveyCheck\Db\Invitation();
		$i->setId($id);
		$i->setStatus($status);
		$i->setRemindedCount($count);
		$i->setEmail('ext@example.org');
		return $i;
	}

	public function testManualEnqueuesPendingAndMarksOnlyOnInsert(): void
	{
		[$svc, $outbox, $participations] = $this->manualHarness(
			[self::part(11, 0)], [], ['reminder:p:11:0' => 501]);
		$participations->expects(self::once())->method('recordReminder')
			->with(11, self::anything());
		$result = $svc->runManualForSurvey(self::survey(), 'manager1', self::day('2026-12-05'));
		self::assertSame(1, $result['enqueued']);
		self::assertSame(0, $result['skipped']);
		self::assertCount(1, $outbox->calls);
	}

	public function testManualDedupeHitDoesNotAdvanceCounter(): void
	{
		// enqueue returns null (unique-key collision / race loser) → the
		// counter must NOT increment, or the ladder burns unsent offsets.
		[$svc, $outbox, $participations] = $this->manualHarness([self::part(11, 0)], [], []);
		$participations->expects(self::never())->method('recordReminder');
		$result = $svc->runManualForSurvey(self::survey(), 'manager1', self::day('2026-12-05'));
		self::assertSame(0, $result['enqueued']);
		self::assertSame(1, $result['skipped']);
		self::assertCount(1, $outbox->calls); // enqueue attempted, dedupe lost
	}

	public function testManualSkipsMaxedOutRecipients(): void
	{
		[$svc, $outbox] = $this->manualHarness([self::part(11, 3)], [], [], 3);
		$result = $svc->runManualForSurvey(self::survey(), 'manager1', self::day('2026-12-05'));
		self::assertSame(['enqueued' => 0, 'skipped' => 1, 'recipients' => 1], $result);
		self::assertCount(0, $outbox->calls);
	}

	public function testManualSameDayGuardStopsDoubleClick(): void
	{
		// last_reminded_at today → even though the count advanced and the
		// dedupe key would differ, no second mail goes out.
		$last = new \DateTime('2026-12-05 08:00:00', new \DateTimeZone('UTC'));
		[$svc, $outbox] = $this->manualHarness([self::part(11, 1, 'alice', $last)], [], []);
		$result = $svc->runManualForSurvey(self::survey(), 'manager1', self::day('2026-12-05'));
		self::assertSame(0, $result['enqueued']);
		self::assertCount(0, $outbox->calls);
	}

	public function testManualYesterdayReminderDoesNotBlockToday(): void
	{
		$last = new \DateTime('2026-12-04 23:59:00', new \DateTimeZone('UTC'));
		[$svc] = $this->manualHarness(
			[self::part(11, 1, 'alice', $last)], [], ['reminder:p:11:1' => 502]);
		$result = $svc->runManualForSurvey(self::survey(), 'manager1', self::day('2026-12-05'));
		self::assertSame(1, $result['enqueued']);
	}

	public function testManualSkipsParticipationsWithoutUid(): void
	{
		[$svc, $outbox] = $this->manualHarness([self::part(11, 0, null)], [], []);
		$result = $svc->runManualForSurvey(self::survey(), 'manager1', self::day('2026-12-05'));
		self::assertSame(0, $result['recipients']);
		self::assertCount(0, $outbox->calls);
	}

	public function testManualInvitationReminderCarriesOriginalLink(): void
	{
		[$svc, $outbox, , $invitations] = $this->manualHarness(
			[], [self::inv(21, 'sent', 0)], ['reminder:i:21:0' => 601]);
		$invitations->expects(self::once())->method('recordReminder')->with(21, self::anything());
		$result = $svc->runManualForSurvey(self::survey(), 'manager1', self::day('2026-12-05'));
		self::assertSame(1, $result['enqueued']);
		self::assertCount(1, $outbox->calls);
		[$kind, $toEmail, $payload, $dedupe] = $outbox->calls[0];
		self::assertSame('ext@example.org', $toEmail);
		self::assertSame('https://hc/i/abc', $payload['link'] ?? '');
		self::assertSame(21, $payload['invitation_id'] ?? 0);
		self::assertSame('reminder:i:21:0', $dedupe);
	}

	public function testManualInvitationUsesSpineCounterAndMarksBothRows(): void
	{
		$spine = self::part(31, 1, null);
		$spine->setRefType('invite');
		$spine->setRefId(21);
		$spine->setStatus('pending');
		[$svc, $outbox, $participations, $invitations] = $this->manualHarness(
			[], [self::inv(21, 'sent', 0)], ['reminder:i:21:1' => 602]);
		$participations->method('findByRef')->willReturn($spine);
		$participations->expects(self::once())->method('recordReminder')->with(31, self::anything());
		$invitations->expects(self::once())->method('recordReminder')->with(21, self::anything());

		$result = $svc->runManualForSurvey(self::survey(), 'manager1', self::day('2026-12-05'));

		self::assertSame(1, $result['enqueued']);
		self::assertSame('reminder:i:21:1', $outbox->calls[0][3]);
		self::assertSame(31, $outbox->calls[0][2]['participation_id'] ?? 0);
	}

	public function testManualNeverRemindsAnsweredOrDeclinedInvitations(): void
	{
		foreach (['answered', 'declined', 'revoked', 'pending'] as $status) {
			[$svc, $outbox] = $this->manualHarness([], [self::inv(21, $status, 0)], []);
			$result = $svc->runManualForSurvey(self::survey(), 'manager1', self::day('2026-12-05'));
			self::assertSame(0, $result['enqueued'], 'status ' . $status);
			self::assertCount(0, $outbox->calls, 'status ' . $status);
		}
	}

	public function testManualRunIsAuditedWithActor(): void
	{
		$audit = $this->createMock(AuditService::class);
		$audit->expects(self::once())->method('record')
			->with('reminder.manual', 'manager1', 7, self::anything());
		[$svc] = $this->manualHarness([], [], [], 3, $audit);
		$svc->runManualForSurvey(self::survey(), 'manager1', self::day('2026-12-05'));
	}
}

/**
 * Outbox fake: records every enqueue call so tests assert on BEHAVIOR.
 * (A mock carrying both an enqueue stub and a never() expectation on the
 * same method would false-pass — only the first matcher counts
 * invocations, so the negative assertion must be structural.)
 */
final class FakeReminderOutbox extends OutboxService
{
	/** @var list<array{0:string,1:string,2:array,3:string}> */
	public array $calls = [];

	/** @param array<string,int> $returns */
	public function __construct(private readonly array $returns)
	{
		// parent ctor intentionally skipped — no mapper needed
	}

	public function enqueue(string $kind, string $toEmail, array $payload, string $dedupeKey, ?\DateTime $sendAfter = null): ?int
	{
		$this->calls[] = [$kind, $toEmail, $payload, $dedupeKey];
		return $this->returns[$dedupeKey] ?? null;
	}

	public function payloadForInvitation(int $invitationId): ?array
	{
		return ['link' => 'https://hc/i/abc'];
	}
}
