<?php
declare(strict_types=1);

namespace OCA\SurveyCheck\Tests\Unit\Service;

use OCP\TaskProcessing\IManager as ITaskManager;
use OCA\SurveyCheck\Db\AiJob;
use OCA\SurveyCheck\Db\AiJobMapper;
use OCA\SurveyCheck\Db\ResponseMapper;
use OCA\SurveyCheck\Db\Survey;
use OCA\SurveyCheck\Exception\DomainException;
use OCA\SurveyCheck\Service\AiService;
use OCA\SurveyCheck\Service\AuditService;
use OCA\SurveyCheck\Service\ConfigService;
use OCA\SurveyCheck\Service\LicenseService;
use OCA\SurveyCheck\Service\ResultsService;
use OCA\SurveyCheck\Service\RoleService;
use PHPUnit\Framework\TestCase;

/**
 * AI privacy contract: the n≥5 floor applies BEFORE any text reaches the
 * provider, anonymous-tier surveys stay opt-in, and input is length-capped.
 */
final class AiServiceTest extends TestCase
{
	private function service(array $o = []): AiService
	{
		return new AiService(
			$o['jobs'] ?? $this->jobs(),
			$o['license'] ?? $this->license(true),
			$o['config'] ?? $this->config(true),
			$o['roles'] ?? $this->roles(true),
			$o['results'] ?? $this->createMock(ResultsService::class),
			$o['responses'] ?? $this->createMock(ResponseMapper::class),
			$o['audit'] ?? $this->createMock(AuditService::class),
			array_key_exists('tasks', $o) ? $o['tasks'] : $this->tasks(true),
		);
	}

	private function license(bool $allows): LicenseService
	{
		$l = $this->createMock(LicenseService::class);
		$l->method('allows')->willReturn($allows);
		return $l;
	}

	private function config(bool $aiEnabled): ConfigService
	{
		$c = $this->createMock(ConfigService::class);
		$c->method('getBool')->willReturn($aiEnabled);
		return $c;
	}

	private function roles(bool $canAuthor): RoleService
	{
		$r = $this->createMock(RoleService::class);
		$r->method('canAuthor')->willReturn($canAuthor);
		return $r;
	}

	private function tasks(bool $hasProviders): ITaskManager
	{
		$t = $this->createMock(ITaskManager::class);
		$t->method('hasProviders')->willReturn($hasProviders);
		return $t;
	}

	private function jobs(): AiJobMapper
	{
		$jobs = $this->createMock(AiJobMapper::class);
		$jobs->method('insert')->willReturnCallback(static function (AiJob $j): AiJob {
			$j->setId(1);
			return $j;
		});
		return $jobs;
	}

	private function survey(int $aiAllowed = 1): Survey
	{
		$s = new Survey();
		$s->setId(7);
		$s->setAiAllowed($aiAllowed);
		return $s;
	}

	private function expectDomainError(string $code, callable $fn): void
	{
		try {
			$fn();
			self::fail("expected DomainException $code");
		} catch (DomainException $e) {
			self::assertSame($code, $e->errorCode);
		}
	}

	public function testInstanceToggleOffBlocksEverything(): void
	{
		$this->expectDomainError('ai_disabled',
			fn () => $this->service(['config' => $this->config(false)])->draftSurvey('uid', 'x'));
	}

	public function testUnpaidLicenseBlocks(): void
	{
		$this->expectDomainError('license_required',
			fn () => $this->service(['license' => $this->license(false)])->draftSurvey('uid', 'x'));
	}

	public function testMissingProviderBlocks(): void
	{
		$this->expectDomainError('ai_disabled',
			fn () => $this->service(['tasks' => $this->tasks(false)])->draftSurvey('uid', 'x'));
	}

	public function testNonAuthorBlocked(): void
	{
		$this->expectDomainError('forbidden',
			fn () => $this->service(['roles' => $this->roles(false)])->draftSurvey('uid', 'x'));
	}

	public function testSurveyLevelOptOutBlocks(): void
	{
		$results = $this->createMock(ResultsService::class);
		$results->method('aggregateQuestion')->willReturn(['n' => 100, 'values' => []]);
		$this->expectDomainError('ai_not_allowed',
			fn () => $this->service(['results' => $results])->summarize('uid', $this->survey(0), 1));
	}

	public function testSummarizeRefusesBelowPrivacyFloor(): void
	{
		// THE critical invariant: few responses must never reach the AI —
		// a summary of 3 people is effectively their raw answers.
		$results = $this->createMock(ResultsService::class);
		$results->method('aggregateQuestion')->willReturn(['n' => 4, 'values' => [1, 2, 3, 4]]);
		$responses = $this->createMock(ResponseMapper::class);
		$responses->method('listCurrentForSurvey')->willReturn([]);
		$this->expectDomainError('ai_floor',
			fn () => $this->service(['results' => $results, 'responses' => $responses])
				->summarize('uid', $this->survey(), 1));
	}

	public function testClusterRefusesBelowPrivacyFloor(): void
	{
		$results = $this->createMock(ResultsService::class);
		$results->method('aggregateQuestion')->willReturn(['n' => 3, 'values' => [1, 2, 3]]);
		$this->expectDomainError('ai_floor',
			fn () => $this->service(['results' => $results])->cluster('uid', $this->survey(), 1));
	}

	public function testDraftPromptIsLengthCapped(): void
	{
		$jobs = $this->createMock(AiJobMapper::class);
		$jobs->method('insert')->willReturnCallback(static function (AiJob $j): AiJob {
			$payload = json_decode((string)$j->getPayloadJson(), true);
			self::assertLessThanOrEqual(4000, mb_strlen((string)$payload['prompt']));
			$j->setId(1);
			return $j;
		});
		$this->service(['jobs' => $jobs])->draftSurvey('uid', str_repeat('x', 10000));
	}

	public function testImproveCapsAt50QuestionsOf1000Chars(): void
	{
		$jobs = $this->createMock(AiJobMapper::class);
		$jobs->method('insert')->willReturnCallback(static function (AiJob $j): AiJob {
			$payload = json_decode((string)$j->getPayloadJson(), true);
			self::assertCount(50, $payload['questions']);
			foreach ($payload['questions'] as $q) {
				self::assertLessThanOrEqual(1000, mb_strlen((string)$q));
			}
			$j->setId(1);
			return $j;
		});
		$this->service(['jobs' => $jobs])->improve('uid', array_fill(0, 80, str_repeat('y', 2000)));
	}

	public function testSummarizePassesFloorWithEnoughResponses(): void
	{
		$results = $this->createMock(ResultsService::class);
		$results->method('aggregateQuestion')->willReturn([
			'n' => 5,
			'values' => array_map(static fn ($i): array => ['text' => "t$i"], range(1, 5)),
		]);
		$id = $this->service(['results' => $results])->summarize('uid', $this->survey(), 1);
		self::assertSame(1, $id);
	}

	// --- Budget enforcement (spec §12.5: 50/user/day, 500/instance/day) ---

	private function jobsWithCounts(int $userCount, int $instanceCount, bool &$inserted = false): AiJobMapper
	{
		$jobs = $this->createMock(AiJobMapper::class);
		$jobs->method('countTodayByUser')->willReturn($userCount);
		$jobs->method('countToday')->willReturn($instanceCount);
		$jobs->method('insert')->willReturnCallback(static function (AiJob $j) use (&$inserted): AiJob {
			$inserted = true;
			$j->setId(1);
			return $j;
		});
		return $jobs;
	}

	public function testUserBudgetCapRefusesEnqueue(): void
	{
		$inserted = false;
		$jobs = $this->jobsWithCounts(AiService::USER_DAILY_BUDGET, 10, $inserted);
		$this->expectDomainError('ai_budget_user',
			fn () => $this->service(['jobs' => $jobs])->draftSurvey('uid', 'x'));
		self::assertFalse($inserted, 'no job row must be written past the user cap');
	}

	public function testUserBudgetErrorCarries429AndRetryAfter(): void
	{
		$inserted = false;
		$jobs = $this->jobsWithCounts(AiService::USER_DAILY_BUDGET, 10, $inserted);
		try {
			$this->service(['jobs' => $jobs])->draftSurvey('uid', 'x');
			self::fail('expected DomainException');
		} catch (DomainException $e) {
			self::assertSame('ai_budget_user', $e->errorCode);
			self::assertSame(429, $e->httpStatus);
			self::assertNotNull($e->retryAfterSeconds);
			self::assertGreaterThan(0, $e->retryAfterSeconds);
			self::assertLessThanOrEqual(86400, $e->retryAfterSeconds);
		}
	}

	public function testInstanceBudgetCapRefusesEnqueue(): void
	{
		$inserted = false;
		$jobs = $this->jobsWithCounts(3, AiService::INSTANCE_DAILY_BUDGET, $inserted);
		$this->expectDomainError('ai_budget_instance',
			fn () => $this->service(['jobs' => $jobs])->improve('uid', ['q']));
		self::assertFalse($inserted, 'no job row must be written past the instance cap');
	}

	public function testEnqueueSucceedsBelowBothCaps(): void
	{
		$inserted = false;
		// one below both caps — boundary proof the comparison is >= not >
		$jobs = $this->jobsWithCounts(
			AiService::USER_DAILY_BUDGET - 1,
			AiService::INSTANCE_DAILY_BUDGET - 1,
			$inserted);
		$id = $this->service(['jobs' => $jobs])->draftSurvey('uid', 'x');
		self::assertSame(1, $id);
		self::assertTrue($inserted);
	}

	public function testBudgetGateUsesUtcDayStart(): void
	{
		$inserted = false;
		$jobs = $this->createMock(AiJobMapper::class);
		$jobs->method('countTodayByUser')->willReturnCallback(
			static function (string $uid, \DateTimeInterface $dayStart): int {
				// UTC midnight of the current day — the spec's day boundary
				$expected = (new \DateTime('now', new \DateTimeZone('UTC')))->setTime(0, 0, 0);
				self::assertSame($expected->format('Y-m-d H:i:s'), $dayStart->format('Y-m-d H:i:s'));
				return 0;
			});
		$jobs->method('countToday')->willReturn(0);
		$jobs->method('insert')->willReturnCallback(static function (AiJob $j) use (&$inserted): AiJob {
			$inserted = true;
			$j->setId(1);
			return $j;
		});
		$this->service(['jobs' => $jobs])->draftSurvey('uid', 'x');
		self::assertTrue($inserted);
	}
}
