<?php
declare(strict_types=1);

namespace OCA\SurveyCheck\Tests\Unit\Service;

use OCA\SurveyCheck\Codec\Svc2ProductWireCodec;
use OCA\SurveyCheck\Config\VendorPublicKey;
use OCA\SurveyCheck\Db\ParticipationMapper;
use OCA\SurveyCheck\Db\ShareLinkMapper;
use OCA\SurveyCheck\Db\SurveyAclMapper;
use OCA\SurveyCheck\Db\SurveyMapper;
use OCA\SurveyCheck\Service\CircleService;
use OCA\SurveyCheck\Service\ConfigService;
use OCA\SurveyCheck\Service\LicenseService;
use OCP\IGroupManager;
use OCP\IUserManager;
use PHPUnit\Framework\TestCase;

final class LicenseServiceTest extends TestCase
{
	protected function setUp(): void
	{
		parent::setUp();
		putenv('SVC_VENDOR_PUBLIC_KEY_B64=' . VendorPublicKey::TEST_PUBLIC_KEY_B64);
	}

	protected function tearDown(): void
	{
		putenv('SVC_VENDOR_PUBLIC_KEY_B64');
		parent::tearDown();
	}

	private function service(
		string $wireKey = '',
		int $liveLinks = 0,
		int $externalThisMonth = 0,
		array $ownerUids = [],
		array $managerGrants = [],
		array $existingUsers = [],
	): LicenseService {
		$config = $this->createMock(ConfigService::class);
		$config->method('get')->willReturnCallback(
			static fn (string $key): string => $key === 'license_key' ? $wireKey : '');
		$links = $this->createMock(ShareLinkMapper::class);
		$links->method('countLive')->willReturn($liveLinks);
		$participations = $this->createMock(ParticipationMapper::class);
		$participations->method('countExternalThisMonth')->willReturn($externalThisMonth);
		$surveys = $this->createMock(SurveyMapper::class);
		$surveys->method('listOwnerUids')->willReturn($ownerUids);
		$acl = $this->createMock(SurveyAclMapper::class);
		$acl->method('listManagerGrants')->willReturn($managerGrants);
		$users = $this->createMock(IUserManager::class);
		$users->method('userExists')->willReturnCallback(
			static fn (string $uid): bool => in_array($uid, $existingUsers, true));
		$groups = $this->createMock(IGroupManager::class);
		return new LicenseService($config, $links, $participations, new Svc2ProductWireCodec(),
			$surveys, $acl, $users, $groups, $this->createMock(CircleService::class));
	}

	private function managerGrant(string $type, string $id, int $surveyId = 1): \OCA\SurveyCheck\Db\SurveyAcl
	{
		$g = new \OCA\SurveyCheck\Db\SurveyAcl();
		$g->setSurveyId($surveyId);
		$g->setGranteeType($type);
		$g->setGranteeId($id);
		$g->setLevel('manager');
		return $g;
	}

	private function signedWire(?string $validUntil = null): string
	{
		$validUntil ??= (new \DateTimeImmutable('tomorrow'))->format('Y-m-d');
		$payload = [
			'v' => Svc2ProductWireCodec::VERSION,
			'product' => Svc2ProductWireCodec::PRODUCT,
			'customerId' => 'test-customer',
			'issuedAt' => '2026-01-01',
			'validUntil' => $validUntil,
			'authorManagerSeats' => 5,
		];
		$payloadBytes = Svc2ProductWireCodec::canonicalJson($payload);
		$seed = hash('sha256', 'surveycheck-svc2-test-signing-v1', true);
		$keyPair = sodium_crypto_sign_seed_keypair($seed);
		$signature = sodium_crypto_sign_detached($payloadBytes, sodium_crypto_sign_secretkey($keyPair));
		return 'SVC2.'
			. VendorPublicKey::base64urlEncode($payloadBytes) . '.'
			. VendorPublicKey::base64urlEncode($signature);
	}

	public function testMissingKeyIsUnpaid(): void
	{
		self::assertFalse($this->service()->isPaid());
	}

	public function testInvalidSignatureIsUnpaid(): void
	{
		$wire = $this->signedWire();
		$last = substr($wire, -1);
		$tampered = substr($wire, 0, -1) . ($last === 'A' ? 'B' : 'A');
		self::assertFalse($this->service($tampered)->isPaid());
	}

	public function testExpiredLicenseIsUnpaid(): void
	{
		$validUntil = (new \DateTimeImmutable('yesterday'))->format('Y-m-d');
		$svc = $this->service($this->signedWire($validUntil));
		self::assertFalse($svc->isPaid());
		self::assertFalse($svc->allows(LicenseService::CAP_AI));
	}

	public function testValidLicenseIsPaidAndUnlocksCaps(): void
	{
		$svc = $this->service($this->signedWire());
		self::assertTrue($svc->isPaid());
		foreach (LicenseService::PAID_CAPS as $cap) {
			self::assertTrue($svc->allows($cap), "paid instance must allow $cap");
		}
	}

	public function testUnpaidInstanceDeniesAllPaidCaps(): void
	{
		$svc = $this->service();
		foreach (LicenseService::PAID_CAPS as $cap) {
			self::assertFalse($svc->allows($cap), "free instance must deny $cap");
		}
	}

	public function testUnknownCapabilityFailsClosed(): void
	{
		// Every caller passes CAP_* constants; a key outside the registry can
		// only be a typo, and a typo must never unlock a paid feature for free.
		$svc = $this->service();
		self::assertFalse($svc->allows('trigers'), 'typo cap must not fail open');
		self::assertFalse($svc->allows(''), 'empty cap must not fail open');
	}

	public function testLicenseBoundaryAtValidUntilIsStillPaid(): void
	{
		// SVC2 dates are inclusive: the licence remains valid through validUntil
		// and expires on the following day.
		$today = (new \DateTimeImmutable('today'))->format('Y-m-d');
		self::assertTrue($this->service($this->signedWire($today))->isPaid());
	}

	public function testLinkCapAppliesOnlyToFreeTier(): void
	{
		$free = $this->service('', LicenseService::FREE_LINK_CAP);
		self::assertTrue($free->atLinkCap());
		$freeUnder = $this->service('', LicenseService::FREE_LINK_CAP - 1);
		self::assertFalse($freeUnder->atLinkCap());
		$paid = $this->service($this->signedWire(), 999);
		self::assertFalse($paid->atLinkCap(), 'paid tier has no link cap');
	}

	public function testExternalMonthlyCapAppliesOnlyToFreeTier(): void
	{
		$free = $this->service('', 0, LicenseService::FREE_EXTERNAL_MONTHLY_CAP);
		self::assertTrue($free->atExternalCap());
		$paid = $this->service($this->signedWire(), 0, 99999);
		self::assertFalse($paid->atExternalCap());
	}

	// ── licenseStatus robustness (§13.2) ────────────────────────────

	public function testLicenseStatusToleratesMissingTierKey(): void
	{
		// The SVC2 payload validated by the codec has no `tier` field —
		// reading it unchecked used to raise undefined-array-key.
		$status = $this->service($this->signedWire())->licenseStatus();
		self::assertIsArray($status);
		self::assertSame('', $status['tier']);
		self::assertSame(5, $status['seats']);
		self::assertSame('test-customer', $status['customerId']);
		self::assertTrue($status['active']);
	}

	public function testLicenseStatusIsNullWithoutKey(): void
	{
		self::assertNull($this->service()->licenseStatus());
	}

	public function testKeyHintNeverExposesFullKey(): void
	{
		$wire = $this->signedWire();
		$svc = $this->service($wire);
		$hint = $svc->keyHint();
		self::assertNotSame($wire, $hint);
		self::assertLessThan(10, strlen($hint));
		self::assertStringEndsWith(substr($wire, -4), $hint);
		self::assertSame('', $this->service()->keyHint());
	}

	// ── seat accounting (§13.2 N/M meter) ───────────────────────────

	public function testSeatHoldersCountsDistinctLiveOwners(): void
	{
		$svc = $this->service('', 0, 0, ['alice', 'bob', 'alice'], [], ['alice', 'bob']);
		self::assertSame(['alice', 'bob'], $svc->seatHolders());
	}

	public function testSeatHoldersSkipsDeletedOwnerUsers(): void
	{
		// A deleted user's ownership row cannot be exercised — counting it
		// would bill a ghost (api-security §2 existence leg).
		$svc = $this->service('', 0, 0, ['alice', 'ghost'], [], ['alice']);
		self::assertSame(['alice'], $svc->seatHolders());
	}

	public function testSeatHoldersCountsDirectManagerGrants(): void
	{
		$svc = $this->service('', 0, 0, ['alice'],
			[$this->managerGrant('user', 'carol')], ['alice', 'carol']);
		self::assertSame(['alice', 'carol'], $svc->seatHolders());
	}

	public function testSeatHoldersIgnoresNonManagerAclLevels(): void
	{
		// listManagerGrants only returns manager rows — this test pins the
		// other half of the contract: viewer-level override grants never
		// add a seat through the prospective path.
		$svc = $this->service('', 0, 0, ['alice'], [], ['alice', 'bob']);
		$prospective = $svc->seatHolders(7, [
			['type' => 'user', 'id' => 'bob', 'level' => 'viewer'],
		]);
		self::assertSame(['alice'], $prospective);
	}

	public function testSeatHoldersOverrideReplacesStoredAclOfThatSurvey(): void
	{
		// Stored: carol is manager on survey 7. Prospective write removes
		// carol and adds dave — the seat set must reflect exactly that.
		$svc = $this->service('', 0, 0, ['alice'],
			[$this->managerGrant('user', 'carol', 7)], ['alice', 'carol', 'dave']);
		self::assertSame(['alice', 'carol'], $svc->seatHolders());
		$prospective = $svc->seatHolders(7, [
			['type' => 'user', 'id' => 'dave', 'level' => 'manager'],
		]);
		self::assertSame(['alice', 'dave'], $prospective);
	}

	public function testSeatHoldersKeepsOtherSurveyManagerRowsInOverride(): void
	{
		$svc = $this->service('', 0, 0, [],
			[$this->managerGrant('user', 'carol', 7), $this->managerGrant('user', 'erin', 8)],
			['carol', 'erin']);
		$prospective = $svc->seatHolders(7, []);
		self::assertSame(['erin'], $prospective);
	}

	public function testSeatHoldersExpandsGroupManagerGrantsLive(): void
	{
		$memberA = $this->createMock(\OCP\IUser::class);
		$memberA->method('getUID')->willReturn('ginny');
		$memberB = $this->createMock(\OCP\IUser::class);
		$memberB->method('getUID')->willReturn('harry');
		$group = $this->createMock(\OCP\IGroup::class);
		$group->method('getUsers')->willReturn([$memberA, $memberB]);

		$config = $this->createMock(ConfigService::class);
		$config->method('get')->willReturn('');
		$links = $this->createMock(ShareLinkMapper::class);
		$participations = $this->createMock(ParticipationMapper::class);
		$surveys = $this->createMock(SurveyMapper::class);
		$surveys->method('listOwnerUids')->willReturn([]);
		$acl = $this->createMock(SurveyAclMapper::class);
		$acl->method('listManagerGrants')->willReturn([$this->managerGrant('group', 'mgmt')]);
		$users = $this->createMock(IUserManager::class);
		$users->method('userExists')->willReturn(false);
		$groups = $this->createMock(IGroupManager::class);
		$groups->method('get')->willReturnCallback(
			static fn (string $gid): ?\OCP\IGroup => $gid === 'mgmt' ? $group : null);
		$svc = new LicenseService($config, $links, $participations, new Svc2ProductWireCodec(),
			$surveys, $acl, $users, $groups, $this->createMock(CircleService::class));
		self::assertSame(['ginny', 'harry'], $svc->seatHolders());

		// Dissolved group → inert grant, zero seats (spec §3.2d live resolution).
		$groups2 = $this->createMock(IGroupManager::class);
		$groups2->method('get')->willReturn(null);
		$svc2 = new LicenseService($config, $links, $participations, new Svc2ProductWireCodec(),
			$surveys, $acl, $users, $groups2, $this->createMock(CircleService::class));
		self::assertSame([], $svc2->seatHolders());
	}

	public function testCircleManagerGrantExpandsLiveMembersIntoSeatHolders(): void
	{
		$config = $this->createMock(ConfigService::class);
		$config->method('get')->willReturn('');
		$links = $this->createMock(ShareLinkMapper::class);
		$participations = $this->createMock(ParticipationMapper::class);
		$surveys = $this->createMock(SurveyMapper::class);
		$surveys->method('listOwnerUids')->willReturn([]);
		$acl = $this->createMock(SurveyAclMapper::class);
		$acl->method('listManagerGrants')->willReturn([$this->managerGrant('circle', 'circle-1')]);
		$users = $this->createMock(IUserManager::class);
		$users->method('userExists')->willReturn(true);
		$circles = $this->createMock(CircleService::class);
		$circles->method('localUserIdsInCircle')->willReturn(['carol', 'dave']);
		$svc = new LicenseService($config, $links, $participations, new Svc2ProductWireCodec(),
			$surveys, $acl, $users, $this->createMock(IGroupManager::class), $circles);

		self::assertSame(['carol', 'dave'], $svc->seatHolders());
	}

	public function testSeatUsageMeterShapeAndCapFlag(): void
	{
		// signedWire carries authorManagerSeats = 5.
		$svc = $this->service($this->signedWire(), 0, 0, ['alice', 'bob'], [], ['alice', 'bob']);
		$usage = $svc->seatUsage();
		self::assertSame(2, $usage['used']);
		self::assertSame(5, $usage['limit']);
		self::assertFalse($usage['atCap']);
		self::assertSame(['alice', 'bob'], $usage['holders']);
	}
}
