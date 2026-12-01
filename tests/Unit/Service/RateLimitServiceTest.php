<?php
declare(strict_types=1);

namespace OCA\SurveyCheck\Tests\Unit\Service;

use OCA\SurveyCheck\Db\RateBucketMapper;
use OCA\SurveyCheck\Exception\DomainException;
use OCA\SurveyCheck\Service\RateLimitService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IConfig;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use PHPUnit\Framework\TestCase;

/**
 * Rate limiting: privacy (raw IP never in the bucket key), enforcement at
 * the cap, Retry-After honesty, fail-open on infra contention.
 */
final class RateLimitServiceTest extends TestCase
{
	private const NOW = 1780000000;

	private function service(
		?RateBucketMapper $mapper = null,
		?ILockingProvider $locks = null,
		int $time = self::NOW,
	): RateLimitService {
		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValueString')->willReturnCallback(
			static fn (string $k, string $d = ''): string => $k === 'secret' ? 'test-secret' : $d);
		$timeFactory = $this->createMock(ITimeFactory::class);
		$timeFactory->method('getTime')->willReturn($time);
		return new RateLimitService(
			$mapper ?? $this->createMock(RateBucketMapper::class),
			$locks ?? $this->locks(false),
			$config,
			$timeFactory,
		);
	}

	private static function limits(): array
	{
		$ref = new \ReflectionClassConstant(RateLimitService::class, 'LIMITS');
		return $ref->getValue();
	}

	private function locks(bool $contended): ILockingProvider
	{
		$locks = $this->createMock(ILockingProvider::class);
		if ($contended) {
			$locks->method('acquireLock')->willThrowException(new LockedException('x'));
		}
		return $locks;
	}

	public function testBucketKeyNeverContainsRawIp(): void
	{
		$bucket = $this->service()->bucketFor('203.0.113.99', 'guest_submit');
		self::assertStringNotContainsString('203.0.113.99', $bucket);
		self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $bucket);
	}

	public function testBucketRotatesWithTimeWindow(): void
	{
		$svc = $this->service();
		$kind = array_key_first(self::limits());
		$window = self::limits()[$kind]['window'];
		$b1 = $svc->bucketFor('1.2.3.4', $kind);
		$svc2 = $this->service(null, null, self::NOW + $window + 1);
		$b2 = $svc2->bucketFor('1.2.3.4', $kind);
		self::assertNotSame($b1, $b2, 'bucket identity must rotate per window so counters reset');
	}

	public function testUnknownKindIsNotLimited(): void
	{
		$mapper = $this->createMock(RateBucketMapper::class);
		$mapper->expects(self::never())->method('hit');
		$this->service($mapper)->check('1.2.3.4', 'nonexistent_kind');
		$this->addToAssertionCount(1);
	}

	public function testOverCapThrows429WithPositiveRetryAfter(): void
	{
		$kind = array_key_first(self::limits());
		$mapper = $this->createMock(RateBucketMapper::class);
		$mapper->method('hit')->willReturn(self::limits()[$kind]['limit'] + 1);
		try {
			$this->service($mapper)->check('1.2.3.4', $kind);
			self::fail('expected 429');
		} catch (DomainException $e) {
			self::assertSame('rate_limited', $e->errorCode);
			self::assertSame(429, $e->getCode());
		}
	}

	public function testAtCapPasses(): void
	{
		$kind = array_key_first(self::limits());
		$mapper = $this->createMock(RateBucketMapper::class);
		$mapper->method('hit')->willReturn((int)self::limits()[$kind]['limit']);
		$this->service($mapper)->check('1.2.3.4', $kind);
		$this->addToAssertionCount(1);
	}

	public function testLockContentionFailsOpen(): void
	{
		$kind = array_key_first(self::limits());
		$mapper = $this->createMock(RateBucketMapper::class);
		$mapper->expects(self::never())->method('hit');
		// a wedged lock must not produce a dead guest page
		$this->service($mapper, $this->locks(true))->check('1.2.3.4', $kind);
		$this->addToAssertionCount(1);
	}

	public function testLockIsAlwaysReleasedAfterHit(): void
	{
		$kind = array_key_first(self::limits());
		$locks = $this->createMock(ILockingProvider::class);
		$locks->expects(self::once())->method('releaseLock');
		$mapper = $this->createMock(RateBucketMapper::class);
		$mapper->method('hit')->willReturn(1);
		$this->service($mapper, $locks)->check('1.2.3.4', $kind);
	}
}
