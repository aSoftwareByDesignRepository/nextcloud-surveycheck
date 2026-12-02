<?php

declare(strict_types=1);

namespace OCA\SurveyCheck\Tests\Unit\Service;

use OCA\SurveyCheck\Db\Survey;
use OCA\SurveyCheck\Db\SurveyAcl;
use OCA\SurveyCheck\Db\SurveyAclMapper;
use OCA\SurveyCheck\Exception\ValidationException;
use OCA\SurveyCheck\Service\AclService;
use OCA\SurveyCheck\Service\CircleService;
use OCA\SurveyCheck\Service\AuditService;
use OCA\SurveyCheck\Service\LicenseService;
use OCA\SurveyCheck\Service\RoleService;
use OCA\SurveyCheck\Service\TokenService;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IUserManager;
use PHPUnit\Framework\TestCase;

final class AclAndTokenTest extends TestCase
{
	private function survey(): Survey
	{
		$s = new Survey();
		$s->setId(1);
		$s->setOwnerUid('alice');
		return $s;
	}

	private function grant(string $type, string $id, string $level): SurveyAcl
	{
		$g = new SurveyAcl();
		$g->setGranteeType($type);
		$g->setGranteeId($id);
		$g->setLevel($level);
		return $g;
	}

	private function acl(array $grants, array $groups = [], bool $admin = false): AclService
	{
		$mapper = $this->createMock(SurveyAclMapper::class);
		$mapper->method('listForSurvey')->willReturn($grants);
		$roles = $this->createMock(RoleService::class);
		$roles->method('isAppAdmin')->willReturn($admin);
		$gm = $this->createMock(IGroupManager::class);
		$gm->method('isInGroup')->willReturnCallback(
			static fn(string $uid, string $gid): bool => in_array($gid, $groups, true));
		return $this->aclService($mapper, $roles, $this->createMock(IUserManager::class), $gm);
	}

	private function aclService(
		SurveyAclMapper $mapper,
		RoleService $roles,
		IUserManager $um,
		IGroupManager $gm,
		?LicenseService $license = null,
		?CircleService $circles = null,
	): AclService {
		return new AclService($mapper, $roles, $um, $gm, $circles ?? $this->createMock(CircleService::class), $this->createMock(AuditService::class),
			$license ?? $this->createMock(LicenseService::class), $this->createMock(IDBConnection::class));
	}

	public function testOwnerAndAppAdminAreAlwaysOwnerLevel(): void
	{
		$s = $this->survey();
		self::assertSame('owner', $this->acl([], [], false)->levelFor($s, 'alice'));
		self::assertSame('owner', $this->acl([], [], true)->levelFor($s, 'bob'));
	}

	public function testNoGrantMeansNoAccess(): void
	{
		self::assertSame('none', $this->acl([])->levelFor($this->survey(), 'mallory'));
		self::assertFalse($this->acl([])->atLeast($this->survey(), 'mallory', 'viewer'));
	}

	public function testUserGrantMatchesExactly(): void
	{
		$svc = $this->acl([$this->grant('user', 'bob', 'viewer')]);
		self::assertSame('viewer', $svc->levelFor($this->survey(), 'bob'));
		self::assertSame('none', $svc->levelFor($this->survey(), 'bob2'));
	}

	public function testGroupGrantResolvesMembership(): void
	{
		$svc = $this->acl([$this->grant('group', 'staff', 'analyst')], ['staff']);
		self::assertSame('analyst', $svc->levelFor($this->survey(), 'carol'));
	}

	public function testHighestGrantWinsAcrossEntries(): void
	{
		$svc = $this->acl([
			$this->grant('user', 'dave', 'viewer'),
			$this->grant('group', 'mgmt', 'manager'),
		], ['mgmt']);
		self::assertSame('manager', $svc->levelFor($this->survey(), 'dave'));
		self::assertTrue($svc->atLeast($this->survey(), 'dave', 'moderator'));
		self::assertFalse($svc->atLeast($this->survey(), 'dave', 'owner'));
	}

	public function testCircleGrantResolvesLiveMembership(): void
	{
		$mapper = $this->createMock(SurveyAclMapper::class);
		$mapper->method('listForSurvey')->willReturn([$this->grant('circle', 'circle-1', 'viewer')]);
		$circles = $this->createMock(CircleService::class);
		$circles->method('isUserInCircle')->willReturnCallback(
			static fn (string $uid, string $circleId): bool => $uid === 'carol' && $circleId === 'circle-1');
		$svc = $this->aclService($mapper, $this->createMock(RoleService::class),
			$this->createMock(IUserManager::class), $this->createMock(IGroupManager::class), null, $circles);

		self::assertSame('viewer', $svc->levelFor($this->survey(), 'carol'));
		self::assertSame('none', $svc->levelFor($this->survey(), 'mallory'));
	}

	public function testUnknownGranteeTypeIsIgnored(): void
	{
		$svc = $this->acl([$this->grant('role', 'admin', 'owner')]);
		self::assertSame('none', $svc->levelFor($this->survey(), 'eve'));
	}

	public function testReplaceAclValidatesEveryGrantBeforeWriting(): void
	{
		$mapper = $this->createMock(SurveyAclMapper::class);
		$mapper->expects($this->never())->method('deleteForSurvey');
		$um = $this->createMock(IUserManager::class);
		$um->method('userExists')->willReturn(false);
		$svc = $this->aclService($mapper, $this->createMock(RoleService::class), $um,
			$this->createMock(IGroupManager::class));
		$this->expectException(ValidationException::class);
		$svc->replaceAcl(1, [['type' => 'user', 'id' => 'ghost', 'level' => 'viewer']], 'alice');
	}

	public function testReplaceAclRejectsOwnerLevelGrants(): void
	{
		$mapper = $this->createMock(SurveyAclMapper::class);
		$mapper->expects($this->never())->method('deleteForSurvey');
		$svc = $this->aclService($mapper, $this->createMock(RoleService::class),
			$this->createMock(IUserManager::class), $this->createMock(IGroupManager::class));
		$this->expectException(ValidationException::class);
		$svc->replaceAcl(1, [['type' => 'user', 'id' => 'bob', 'level' => 'owner']], 'alice');
	}

	public function testReplaceAclRejectsUnknownCircle(): void
	{
		$mapper = $this->createMock(SurveyAclMapper::class);
		$mapper->expects($this->never())->method('deleteForSurvey');
		$circles = $this->createMock(CircleService::class);
		$circles->method('circleExists')->willReturn(false);
		$svc = $this->aclService($mapper, $this->createMock(RoleService::class),
			$this->createMock(IUserManager::class), $this->createMock(IGroupManager::class), null, $circles);
		$this->expectException(ValidationException::class);
		$svc->replaceAcl(1, [['type' => 'circle', 'id' => 'missing', 'level' => 'viewer']], 'alice');
	}

	// ── seat enforcement (spec §13.2) ───────────────────────────────

	private function licenseStub(array $currentHolders, array $prospectiveHolders, int $limit): LicenseService
	{
		$license = $this->createMock(LicenseService::class);
		$license->method('seatHolders')->willReturnCallback(
			static function (?int $overrideSurveyId = null, ?array $overrideGrants = null) use ($currentHolders, $prospectiveHolders): array {
				return $overrideSurveyId === null ? $currentHolders : $prospectiveHolders;
			});
		$license->method('seatLimit')->willReturn($limit);
		return $license;
	}

	private function writableAclService(LicenseService $license): array
	{
		$mapper = $this->createMock(SurveyAclMapper::class);
		$um = $this->createMock(IUserManager::class);
		$um->method('userExists')->willReturn(true);
		$svc = $this->aclService($mapper, $this->createMock(RoleService::class), $um,
			$this->createMock(IGroupManager::class), $license);
		return [$svc, $mapper];
	}

	public function testNewManagerSeatBeyondCapIsRefusedBeforeAnyWrite(): void
	{
		// cap 2, holders already alice+bob; granting carol a manager seat
		// would push the instance to 3 — hard refusal, zero rows touched.
		$license = $this->licenseStub(['alice', 'bob'], ['alice', 'bob', 'carol'], 2);
		[$svc, $mapper] = $this->writableAclService($license);
		$mapper->expects($this->never())->method('deleteForSurvey');
		$mapper->expects($this->never())->method('insert');
		try {
			$svc->replaceAcl(1, [['type' => 'user', 'id' => 'carol', 'level' => 'manager']], 'alice');
			self::fail('seat-cap violation must throw');
		} catch (ValidationException $e) {
			self::assertSame('seats_exhausted', $e->getErrorCode());
			self::assertArrayHasKey('acl', $e->getFields());
		}
	}

	public function testExistingSeatRegrantAtCapIsAllowed(): void
	{
		// carol already holds a seat elsewhere: re-granting her a manager
		// seat on this survey adds NO new seat — the write must pass even
		// at cap (spec: existing seats remain valid).
		$license = $this->licenseStub(['alice', 'carol'], ['alice', 'carol'], 2);
		[$svc, $mapper] = $this->writableAclService($license);
		$mapper->expects($this->once())->method('deleteForSurvey');
		$svc->replaceAcl(1, [['type' => 'user', 'id' => 'carol', 'level' => 'manager']], 'alice');
		self::assertTrue(true); // no exception = write proceeded
	}

	public function testNewSeatUnderCapIsAllowed(): void
	{
		$license = $this->licenseStub(['alice'], ['alice', 'carol'], 5);
		[$svc, $mapper] = $this->writableAclService($license);
		$mapper->expects($this->once())->method('deleteForSurvey');
		$svc->replaceAcl(1, [['type' => 'user', 'id' => 'carol', 'level' => 'manager']], 'alice');
		self::assertTrue(true);
	}

	public function testViewerOnlyAclNeverTripsSeatEnforcement(): void
	{
		// viewer/analyst/moderator grants are not seats — the seat service
		// must not even be consulted for them.
		$license = $this->createMock(LicenseService::class);
		$license->expects($this->never())->method('seatHolders');
		[$svc, $mapper] = $this->writableAclService($license);
		$mapper->expects($this->once())->method('deleteForSurvey');
		$svc->replaceAcl(1, [
			['type' => 'user', 'id' => 'carol', 'level' => 'viewer'],
			['type' => 'user', 'id' => 'dave', 'level' => 'moderator'],
		], 'alice');
		self::assertTrue(true);
	}

	public function testRemovingSeatsWhileOverCapIsAllowed(): void
	{
		// over cap (3 holders, limit 2): shrinking the ACL must never be
		// blocked — only net-new seats are refused.
		$license = $this->licenseStub(['alice', 'bob', 'carol'], ['alice', 'bob'], 2);
		[$svc, $mapper] = $this->writableAclService($license);
		$mapper->expects($this->once())->method('deleteForSurvey');
		$svc->replaceAcl(1, [['type' => 'user', 'id' => 'bob', 'level' => 'manager']], 'alice');
		self::assertTrue(true);
	}

	// ── TokenService ────────────────────────────────────────────────

	public function testTokenIsBase64url43Chars(): void
	{
		$t = new TokenService();
		$raw = $t->generate();
		self::assertSame(43, strlen($raw));
		self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]+$/', $raw);
	}

	public function testTokenHashIsDeterministicAndDomainSeparated(): void
	{
		$t = new TokenService();
		self::assertSame($t->hash('x'), $t->hash('x'));
		self::assertNotSame($t->hash('x'), $t->hashVotingCode('x'));
		self::assertSame(hash('sha256', 'svc-token-v1|x'), $t->hash('x'));
	}

	public function testVotingCodeIsDigitsOnlyExactLength(): void
	{
		$t = new TokenService();
		for ($i = 0; $i < 20; $i++) {
			$code = $t->generateVotingCode();
			self::assertMatchesRegularExpression('/^\d{8}$/', $code);
		}
		self::assertMatchesRegularExpression('/^\d{10}$/', $t->generateVotingCode(10));
	}

	public function testVotingCodeHashTrimsWhitespace(): void
	{
		$t = new TokenService();
		self::assertSame($t->hashVotingCode(' 1234 '), $t->hashVotingCode('1234'));
	}
}
