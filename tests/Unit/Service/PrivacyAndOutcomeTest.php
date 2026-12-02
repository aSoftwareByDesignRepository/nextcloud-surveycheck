<?php

declare(strict_types=1);

namespace OCA\SurveyCheck\Tests\Unit\Service;

use OCA\SurveyCheck\Db\Optout;
use OCA\SurveyCheck\Db\OptoutMapper;
use OCA\SurveyCheck\Db\Outcome;
use OCA\SurveyCheck\Db\OutcomeMapper;
use OCA\SurveyCheck\Db\InvitationMapper;
use OCA\SurveyCheck\Db\Participation;
use OCA\SurveyCheck\Db\ParticipationMapper;
use OCA\SurveyCheck\Db\Survey;
use OCA\SurveyCheck\Exception\DomainException;
use OCA\SurveyCheck\Service\AuditService;
use OCA\SurveyCheck\Service\OptOutService;
use OCA\SurveyCheck\Service\OutboxService;
use OCA\SurveyCheck\Service\OutcomeService;
use OCA\SurveyCheck\Service\SanitizeService;
use PHPUnit\Framework\TestCase;

final class PrivacyAndOutcomeTest extends TestCase
{
	// ── OptOutService ───────────────────────────────────────────────

	private function optOut(OptoutMapper $mapper): OptOutService
	{
		return new OptOutService($mapper, new SanitizeService(),
			$this->createMock(AuditService::class));
	}

	public function testSuppressionIsIdempotent(): void
	{
		$mapper = $this->createMock(OptoutMapper::class);
		$mapper->method('findByHash')->willReturn(new Optout());
		$mapper->expects($this->never())->method('insert');
		$this->optOut($mapper)->suppress('a@b.example');
	}

	public function testSuppressHashesNormalizedEmailNotRawInput(): void
	{
		$mapper = $this->createMock(OptoutMapper::class);
		$mapper->method('findByHash')->willReturn(null);
		$mapper->expects($this->once())->method('insert')->willReturnCallback(
			static function ($row) {
				self::assertStringNotContainsString('@', (string)$row->getEmailHash());
				self::assertSame(64, strlen((string)$row->getEmailHash()));
				return $row;
			});
		$this->optOut($mapper)->suppress('  MixedCase@Example.ORG  ');
	}

	public function testCaseAndWhitespaceVariantsShareTheBucket(): void
	{
		// 'A@B.com' and 'a@b.com' must resolve to the same suppression hash —
		// otherwise an opted-out address slips back in via case change.
		$hashes = [];
		$mapper = $this->createMock(OptoutMapper::class);
		$mapper->method('isSuppressed')->willReturnCallback(
			static function (string $h) use (&$hashes): bool { $hashes[] = $h; return false; });
		$svc = $this->optOut($mapper);
		$svc->isSuppressed('A@B.com');
		$svc->isSuppressed(' a@b.com ');
		self::assertSame(1, count(array_unique($hashes)));
	}

	public function testAssertNotSuppressedThrowsTheDomainError(): void
	{
		$mapper = $this->createMock(OptoutMapper::class);
		$mapper->method('isSuppressed')->willReturn(true);
		$this->expectException(DomainException::class);
		$this->optOut($mapper)->assertNotSuppressed('x@y.example');
	}

	public function testReleaseIsAdminAudited(): void
	{
		$mapper = $this->createMock(OptoutMapper::class);
		$mapper->expects($this->once())->method('deleteById')->with(7);
		$audit = $this->createMock(AuditService::class);
		$audit->expects($this->once())->method('record')->with('optout.release', 'admin1');
		(new OptOutService($mapper, new SanitizeService(), $audit))->release(7, 'admin1');
	}

	// ── OutcomeService ──────────────────────────────────────────────

	private function outcomeSvc(ParticipationMapper $parts, OutboxService $outbox): OutcomeService
	{
		$outcomes = $this->createMock(OutcomeMapper::class);
		$outcomes->method('insert')->willReturnArgument(0);
		return new OutcomeService($outcomes, $parts, $this->createMock(InvitationMapper::class), $outbox, new SanitizeService(),
			$this->createMock(AuditService::class));
	}

	private function survey(string $tier): Survey
	{
		$s = new Survey();
		$s->setId(3);
		$s->setTitle('Pulse');
		$s->setTier($tier);
		return $s;
	}

	public function testAnonymousTierNeverMailsParticipants(): void
	{
		$parts = $this->createMock(ParticipationMapper::class);
		$parts->expects($this->never())->method('listForSurvey');
		$outbox = $this->createMock(OutboxService::class);
		$outbox->expects($this->never())->method('enqueue');
		$this->outcomeSvc($parts, $outbox)->publish($this->survey('anonymous'), 'We did X', 'owner1');
	}

	public function testIdentifiedTierMailsEveryAnsweredUidOnce(): void
	{
		$mk = static function (?string $uid, int $id): Participation {
			$p = new Participation();
			$p->setId($id);
			$p->setRespondentUid($uid);
			return $p;
		};
		$parts = $this->createMock(ParticipationMapper::class);
		$parts->method('listForSurvey')->with(3, 'answered')
			->willReturn([$mk('u1', 1), $mk(null, 2), $mk('u2', 3)]);
		$targets = [];
		$outbox = $this->createMock(OutboxService::class);
		$outbox->expects($this->exactly(2))->method('enqueue')->willReturnCallback(
			static function (string $kind, string $to, array $payload, string $key) use (&$targets) {
				$targets[] = $payload['to_uid'];
			});
		$this->outcomeSvc($parts, $outbox)->publish($this->survey('identified'), 'We did X', 'owner1');
		self::assertSame(['u1', 'u2'], $targets);
	}

	public function testEmptyOutcomeIsRejected(): void
	{
		$this->expectException(\InvalidArgumentException::class);
		$this->outcomeSvc($this->createMock(ParticipationMapper::class),
			$this->createMock(OutboxService::class))
			->publish($this->survey('identified'), "   \n  ", 'owner1');
	}
}
