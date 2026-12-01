<?php
declare(strict_types=1);

namespace OCA\SurveyCheck\Tests\Unit\Service;

use OCA\SurveyCheck\Db\AlertRule;
use OCA\SurveyCheck\Db\AlertRuleMapper;
use OCA\SurveyCheck\Db\DraftMapper;
use OCA\SurveyCheck\Db\Invitation;
use OCA\SurveyCheck\Db\InvitationMapper;
use OCA\SurveyCheck\Db\OutboxMapper;
use OCA\SurveyCheck\Db\ParticipationMapper;
use OCA\SurveyCheck\Db\ResponseMapper;
use OCA\SurveyCheck\Db\Survey;
use OCA\SurveyCheck\Db\SurveyMapper;
use OCA\SurveyCheck\Db\SvcOptionMapper;
use OCA\SurveyCheck\Exception\ValidationException;
use OCA\SurveyCheck\Service\AlertService;
use OCA\SurveyCheck\Service\AuditService;
use OCA\SurveyCheck\Service\ConfigService;
use OCA\SurveyCheck\Service\OutboxService;
use OCA\SurveyCheck\Service\ResultsService;
use OCA\SurveyCheck\Service\RetentionService;
use OCP\IDBConnection;
use PHPUnit\Framework\TestCase;

final class AlertAndRetentionTest extends TestCase
{
	// ---- AlertService ------------------------------------------------------

	private function alertRule(string $kind, float $threshold, int $active = 1, ?string $firedKey = null): AlertRule
	{
		$rule = new AlertRule();
		$rule->setId(5);
		$rule->setKind($kind);
		$rule->setThresholdNum($threshold);
		$rule->setActive($active);
		if ($firedKey !== null) {
			$rule->setLastFiredKey($firedKey);
		}
		return $rule;
	}

	private function survey(): Survey
	{
		$s = new Survey();
		$s->setId(9);
		$s->setOwnerUid('owner1');
		$s->setTitle('S');
		return $s;
	}

	private function alertService(array $o): AlertService
	{
		return new AlertService(
			$o['rules'] ?? $this->createMock(AlertRuleMapper::class),
			$o['results'] ?? $this->createMock(ResultsService::class),
			$o['options'] ?? $this->createMock(SvcOptionMapper::class),
			$o['outbox'] ?? $this->createMock(OutboxService::class),
			$o['audit'] ?? $this->createMock(AuditService::class),
		);
	}

	public function testInactiveRuleNeverFires(): void
	{
		$outbox = $this->createMock(OutboxService::class);
		$outbox->expects(self::never())->method('enqueue');
		$this->alertService(['outbox' => $outbox])
			->evaluate($this->alertRule('response_rate', 50, 0), $this->survey());
	}

	public function testDailyDedupePreventsSecondFireSameDay(): void
	{
		$outbox = $this->createMock(OutboxService::class);
		$outbox->expects(self::never())->method('enqueue');
		$this->alertService(['outbox' => $outbox])
			->evaluate($this->alertRule('response_rate', 50, 1, gmdate('Ymd')), $this->survey());
	}

	public function testResponseRateFiresBelowThresholdOnlyWhenAssigned(): void
	{
		$results = $this->createMock(ResultsService::class);
		$results->method('turnout')->willReturn(['assigned' => 10, 'participation_pct' => 20.0]);
		$outbox = $this->createMock(OutboxService::class);
		$outbox->expects(self::once())->method('enqueue')
			->with(OutboxService::KIND_NOTIFY, '',
				self::callback(static fn (array $p): bool => ($p['to_uid'] ?? '') === 'owner1'),
				self::callback(static fn (string $key): bool => str_contains($key, 'alert:5:')));
		$rules = $this->createMock(AlertRuleMapper::class);
		$rules->expects(self::once())->method('update')
			->with(self::callback(static fn (AlertRule $r): bool => $r->getLastFiredKey() === gmdate('Ymd')));

		$this->alertService(['results' => $results, 'outbox' => $outbox, 'rules' => $rules])
			->evaluate($this->alertRule('response_rate', 50), $this->survey());
	}

	public function testResponseRateSilentWhenNobodyAssigned(): void
	{
		// without assigned respondents the rate is undefined — nagging the
		// owner about 0% participation on an unassigned survey is noise.
		$results = $this->createMock(ResultsService::class);
		$results->method('turnout')->willReturn(['assigned' => 0, 'participation_pct' => 0.0]);
		$outbox = $this->createMock(OutboxService::class);
		$outbox->expects(self::never())->method('enqueue');
		$this->alertService(['results' => $results, 'outbox' => $outbox])
			->evaluate($this->alertRule('response_rate', 50), $this->survey());
	}

	public function testResponseRateSilentAboveThreshold(): void
	{
		$results = $this->createMock(ResultsService::class);
		$results->method('turnout')->willReturn(['assigned' => 10, 'participation_pct' => 80.0]);
		$outbox = $this->createMock(OutboxService::class);
		$outbox->expects(self::never())->method('enqueue');
		$this->alertService(['results' => $results, 'outbox' => $outbox])
			->evaluate($this->alertRule('response_rate', 50), $this->survey());
	}

	public function testModerationQueueThresholdZeroNeverFires(): void
	{
		// threshold 0 must not mean "alert on empty queue" — that would nag
		// constantly; zero disables the rule.
		$options = $this->createMock(SvcOptionMapper::class);
		$options->method('listPendingForSurvey')->willReturn([]);
		$outbox = $this->createMock(OutboxService::class);
		$outbox->expects(self::never())->method('enqueue');
		$this->alertService(['options' => $options, 'outbox' => $outbox])
			->evaluate($this->alertRule('moderation_queue', 0), $this->survey());
	}

	public function testModerationQueueFiresAtOrAboveThreshold(): void
	{
		$options = $this->createMock(SvcOptionMapper::class);
		$options->method('listPendingForSurvey')->willReturn([1, 2, 3]); // 3 pending
		$outbox = $this->createMock(OutboxService::class);
		$outbox->expects(self::once())->method('enqueue');
		$this->alertService(['options' => $options, 'outbox' => $outbox])
			->evaluate($this->alertRule('moderation_queue', 3), $this->survey());
	}

	// ---- RetentionService --------------------------------------------------

	private function retentionService(array $o): RetentionService
	{
		return new RetentionService(
			$o['surveys'] ?? $this->createMock(SurveyMapper::class),
			$o['invitations'] ?? $this->createMock(InvitationMapper::class),
			$o['participations'] ?? $this->createMock(ParticipationMapper::class),
			$o['responses'] ?? $this->createMock(ResponseMapper::class),
			$o['drafts'] ?? $this->createMock(DraftMapper::class),
			$o['outbox'] ?? $this->createMock(OutboxMapper::class),
			$o['config'] ?? $this->createMock(ConfigService::class),
			$o['audit'] ?? $this->createMock(AuditService::class),
			$o['db'] ?? $this->createMock(IDBConnection::class),
		);
	}

	public function testRetentionSaveRejectsOutOfRangeMonths(): void
	{
		$this->expectException(ValidationException::class);
		$this->retentionService([])->save(121, 'admin');
	}

	public function testRetentionSaveRejectsNegativeMonths(): void
	{
		$this->expectException(ValidationException::class);
		$this->retentionService([])->save(-1, 'admin');
	}

	public function testEnforcePurgesOnlyInvitationsOlderThanHorizon(): void
	{
		$old = new Invitation();
		$old->setId(1);
		$old->setCreatedAt(new \DateTime('-400 days', new \DateTimeZone('UTC')));
		$fresh = new Invitation();
		$fresh->setId(2);
		$fresh->setCreatedAt(new \DateTime('-10 days', new \DateTimeZone('UTC')));

		$survey = new Survey();
		$survey->setId(3);
		$surveys = $this->createMock(SurveyMapper::class);
		$surveys->method('listByStatus')->willReturn([$survey]);
		$invitations = $this->createMock(InvitationMapper::class);
		$invitations->method('listForSurvey')->willReturn([$old, $fresh]);
		$deleted = [];
		$invitations->method('deleteById')->willReturnCallback(
			static function (int $id) use (&$deleted): void {
				$deleted[] = $id;
			});
		$outbox = $this->createMock(OutboxMapper::class);
		$outbox->method('purgeSent')->willReturn(0);

		$purged = $this->retentionService([
			'surveys' => $surveys, 'invitations' => $invitations, 'outbox' => $outbox,
		])->enforce(12);

		self::assertSame([1], $deleted, 'only the pre-horizon row may be purged');
		self::assertSame(1, $purged);
	}

	public function testRetentionPolicyNeverNegative(): void
	{
		$config = $this->createMock(ConfigService::class);
		$config->method('getInt')->willReturn(-5);
		$policy = $this->retentionService(['config' => $config])->policy();
		self::assertSame(0, $policy['months']);
	}
}
