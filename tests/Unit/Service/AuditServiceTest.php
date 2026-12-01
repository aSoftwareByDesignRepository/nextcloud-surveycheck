<?php
declare(strict_types=1);

namespace OCA\SurveyCheck\Tests\Unit\Service;

use OCA\SurveyCheck\Db\AuditEvent;
use OCA\SurveyCheck\Db\AuditEventMapper;
use OCA\SurveyCheck\Exception\DomainException;
use OCA\SurveyCheck\Service\AuditService;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use PHPUnit\Framework\TestCase;

/**
 * Audit chain integrity: append-only hash linkage, content-free payloads,
 * and tamper detection. The chain is the compliance evidence — a silent
 * break means the log is worthless.
 */
final class AuditServiceTest extends TestCase
{
	private function locks(bool $contended = false): ILockingProvider
	{
		$locks = $this->createMock(ILockingProvider::class);
		if ($contended) {
			$locks->method('acquireLock')->willThrowException(new LockedException('x'));
		}
		return $locks;
	}

	private function captureMapper(array &$inserted): AuditEventMapper
	{
		$mapper = $this->createMock(AuditEventMapper::class);
		$mapper->method('insert')->willReturnCallback(
			static function (AuditEvent $e) use (&$inserted): AuditEvent {
				$e->setId(count($inserted) + 1);
				$inserted[] = $e;
				return $e;
			});
		$mapper->method('findLastForUpdate')->willReturnCallback(
			static function () use (&$inserted): ?AuditEvent {
				return $inserted === [] ? null : end($inserted);
			});
		return $mapper;
	}

	public function testFirstEventChainsFromGenesis(): void
	{
		$inserted = [];
		$svc = new AuditService($this->captureMapper($inserted), $this->locks());
		$svc->record('test.event', 'alice', 1, []);
		self::assertSame(1, $inserted[0]->getSeq());
		self::assertSame('svc-genesis', $inserted[0]->getPrevHash());
	}

	public function testChainLinksSequentially(): void
	{
		$inserted = [];
		$svc = new AuditService($this->captureMapper($inserted), $this->locks());
		$svc->record('test.one', 'alice', 1, []);
		$svc->record('test.two', 'alice', 1, []);
		$svc->record('test.three', 'alice', 1, []);
		self::assertSame([1, 2, 3], array_map(static fn (AuditEvent $e): int => $e->getSeq(), $inserted));
		self::assertSame($inserted[0]->getHash(), $inserted[1]->getPrevHash());
		self::assertSame($inserted[1]->getHash(), $inserted[2]->getPrevHash());
		self::assertNotSame($inserted[0]->getHash(), $inserted[1]->getHash());
	}

	public function testPayloadDropsNonWhitelistedKeys(): void
	{
		// content-free audit is a privacy contract: free-text answers,
		// emails, names must never land in the append-only log.
		$inserted = [];
		$svc = new AuditService($this->captureMapper($inserted), $this->locks());
		$svc->record('test.event', 'alice', 1, [
			'count' => 5,
			'email' => 'leak@x.de',
			'answer_text' => 'sensitive content',
			'name' => 'Alice A',
		]);
		$payload = (string)$inserted[0]->getPayloadJson();
		self::assertStringContainsString('count', $payload);
		self::assertStringNotContainsString('leak@x.de', $payload);
		self::assertStringNotContainsString('sensitive content', $payload);
		self::assertStringNotContainsString('Alice A', $payload);
	}

	public function testPayloadDropsNonScalarValues(): void
	{
		$inserted = [];
		$svc = new AuditService($this->captureMapper($inserted), $this->locks());
		$svc->record('test.event', 'alice', 1, ['count' => ['nested' => 'array']]);
		// the only payload key was non-scalar → nothing storable → null payload
		self::assertNull($inserted[0]->getPayloadJson());
	}

	public function testLockContentionReturnsBusyNotPartialWrite(): void
	{
		$inserted = [];
		$svc = new AuditService($this->captureMapper($inserted), $this->locks(true));
		try {
			$svc->record('test.event', 'alice', 1, []);
			self::fail('expected busy');
		} catch (DomainException $e) {
			self::assertSame('busy', $e->errorCode);
			self::assertSame(503, $e->getCode());
		}
		self::assertCount(0, $inserted, 'no partial chain write on contention');
	}

	public function testVerifyChainPassesForUntamperedLog(): void
	{
		$inserted = [];
		$mapper = $this->captureMapper($inserted);
		$svc = new AuditService($mapper, $this->locks());
		$svc->record('test.one', 'alice', 1, ['count' => 1]);
		$svc->record('test.two', 'bob', 2, ['count' => 2]);
		$mapper->method('findAllOrdered')->willReturnCallback(static function () use (&$inserted): array {
			return $inserted;
		});
		self::assertSame(-1, $svc->verifyChain(), 'intact chain verifies clean (-1 = no break)');
	}

	public function testVerifyChainDetectsPayloadTampering(): void
	{
		$inserted = [];
		$mapper = $this->captureMapper($inserted);
		$svc = new AuditService($mapper, $this->locks());
		$svc->record('test.one', 'alice', 1, ['count' => 1]);
		$svc->record('test.two', 'bob', 2, ['count' => 2]);
		// an attacker with DB write access edits history — the hash must not match
		$inserted[0]->setPayloadJson('{"count":999}');
		$mapper->method('findAllOrdered')->willReturn($inserted);
		$brokenAt = $svc->verifyChain();
		self::assertSame(1, $brokenAt, 'tampering at seq 1 must be detected at seq 1');
	}

	public function testVerifyChainDetectsDeletedRow(): void
	{
		$inserted = [];
		$mapper = $this->captureMapper($inserted);
		$svc = new AuditService($mapper, $this->locks());
		$svc->record('test.one', 'alice', 1, []);
		$svc->record('test.two', 'bob', 2, []);
		$svc->record('test.three', 'bob', 2, []);
		// attacker deletes the middle row to hide an event
		unset($inserted[1]);
		$mapper->method('findAllOrdered')->willReturn(array_values($inserted));
		self::assertGreaterThan(0, $svc->verifyChain(), 'a deleted row must break verification');
	}
}
