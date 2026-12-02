<?php
declare(strict_types=1);

namespace OCA\SurveyCheck\Tests\Unit\Service;

use OCA\SurveyCheck\Db\Outcome;
use OCA\SurveyCheck\Db\OutcomeMapper;
use OCA\SurveyCheck\Db\InvitationMapper;
use OCA\SurveyCheck\Db\Participation;
use OCA\SurveyCheck\Db\ParticipationMapper;
use OCA\SurveyCheck\Db\Survey;
use OCA\SurveyCheck\Service\AuditService;
use OCA\SurveyCheck\Service\OutcomeService;
use OCA\SurveyCheck\Service\OutboxService;
use OCA\SurveyCheck\Service\SanitizeService;
use PHPUnit\Framework\TestCase;

/**
 * Close-the-loop privacy contract: anonymous-tier surveys must never mail
 * outcome notes (participants are unlinkable by design), and delivery is
 * dedupe-keyed per outcome per participation.
 */
final class OutcomeServiceTest extends TestCase
{
	private function service(array $o): OutcomeService
	{
		return new OutcomeService(
			$o['outcomes'] ?? $this->outcomes(),
			$o['participations'] ?? $this->createMock(ParticipationMapper::class),
			$o['invitations'] ?? $this->createMock(InvitationMapper::class),
			$o['outbox'] ?? $this->createMock(OutboxService::class),
			$o['sanitize'] ?? new SanitizeService(),
			$o['audit'] ?? $this->createMock(AuditService::class),
		);
	}

	private function outcomes(): OutcomeMapper
	{
		$outcomes = $this->createMock(OutcomeMapper::class);
		$outcomes->method('insert')->willReturnCallback(static function (Outcome $o): Outcome {
			$o->setId(3);
			return $o;
		});
		return $outcomes;
	}

	private function survey(string $tier): Survey
	{
		$s = new Survey();
		$s->setId(8);
		$s->setTier($tier);
		$s->setTitle('T');
		return $s;
	}

	public function testAnonymousTierNeverMailsOutcomes(): void
	{
		$outbox = $this->createMock(OutboxService::class);
		$outbox->expects(self::never())->method('enqueue');
		$this->service(['outbox' => $outbox])->publish($this->survey('anonymous'), 'what happened', 'owner');
	}

	public function testIdentifiedTierMailsAnsweredParticipantsOnly(): void
	{
		$answered = new Participation();
		$answered->setId(1);
		$answered->setRespondentUid('alice');
		$pending = new Participation(); // not in the 'answered' list the mapper returns
		$participations = $this->createMock(ParticipationMapper::class);
		$participations->method('listForSurvey')->willReturn([$answered]);

		$outbox = $this->createMock(OutboxService::class);
		$outbox->expects(self::once())->method('enqueue')
			->with(OutboxService::KIND_OUTCOME, '',
				self::callback(static fn (array $p): bool => ($p['to_uid'] ?? '') === 'alice'),
				'outcome:3:u:alice');

		$this->service(['participations' => $participations, 'outbox' => $outbox])
			->publish($this->survey('identified'), 'what happened', 'owner');
	}

	public function testParticipantWithoutUidIsSkipped(): void
	{
		$noUid = new Participation();
		$noUid->setId(2);
		$noUid->setRespondentUid(null);
		$participations = $this->createMock(ParticipationMapper::class);
		$participations->method('listForSurvey')->willReturn([$noUid]);
		$outbox = $this->createMock(OutboxService::class);
		$outbox->expects(self::never())->method('enqueue');
		$this->service(['participations' => $participations, 'outbox' => $outbox])
			->publish($this->survey('identified'), 'body', 'owner');
	}

	public function testEmptyOutcomeIsRefused(): void
	{
		$this->expectException(\InvalidArgumentException::class);
		$this->service([])->publish($this->survey('identified'), '   ', 'owner');
	}
}
