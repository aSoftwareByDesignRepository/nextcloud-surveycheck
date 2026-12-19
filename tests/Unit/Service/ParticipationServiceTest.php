<?php
declare(strict_types=1);

namespace OCA\SurveyCheck\Tests\Unit\Service;

use OCA\SurveyCheck\Db\AssignmentMapper;
use OCA\SurveyCheck\Db\Invitation;
use OCA\SurveyCheck\Db\InvitationMapper;
use OCA\SurveyCheck\Db\Participation;
use OCA\SurveyCheck\Db\ParticipationMapper;
use OCA\SurveyCheck\Db\ShareLinkMapper;
use OCA\SurveyCheck\Db\Survey;
use OCA\SurveyCheck\Service\AuditService;
use OCA\SurveyCheck\Service\CircleService;
use OCA\SurveyCheck\Service\ConfigService;
use OCA\SurveyCheck\Service\OutboxService;
use OCA\SurveyCheck\Service\OptOutService;
use OCA\SurveyCheck\Exception\ValidationException;
use OCA\SurveyCheck\Service\ParticipationService;
use OCA\SurveyCheck\Service\RoleService;
use OCA\SurveyCheck\Service\SanitizeService;
use OCA\SurveyCheck\Service\TokenService;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IUserManager;
use PHPUnit\Framework\TestCase;

final class ParticipationServiceTest extends TestCase
{
	private array $mocks = [];

	private function service(array $overrides = []): ParticipationService
	{
		$m = [];
		$m['participations'] = $overrides['participations'] ?? $this->createMock(ParticipationMapper::class);
		$m['assignments'] = $overrides['assignments'] ?? $this->createMock(AssignmentMapper::class);
		$m['invitations'] = $overrides['invitations'] ?? $this->createMock(InvitationMapper::class);
		$m['shareLinks'] = $overrides['shareLinks'] ?? $this->createMock(ShareLinkMapper::class);
		$m['userManager'] = $overrides['userManager'] ?? $this->createMock(IUserManager::class);
		$m['groupManager'] = $overrides['groupManager'] ?? $this->createMock(IGroupManager::class);
		$m['circles'] = $overrides['circles'] ?? $this->createMock(CircleService::class);
		if (!isset($overrides['roles'])) {
			$roles = $this->createMock(RoleService::class);
			$roles->method('isAppAdmin')->willReturn(true);
			$m['roles'] = $roles;
		} else {
			$m['roles'] = $overrides['roles'];
		}
		$m['tokens'] = $overrides['tokens'] ?? $this->tokens();
		$m['sanitize'] = $overrides['sanitize'] ?? new SanitizeService();
		$m['optOut'] = $overrides['optOut'] ?? $this->createMock(OptOutService::class);
		$m['audit'] = $overrides['audit'] ?? $this->createMock(AuditService::class);
		$m['outbox'] = $overrides['outbox'] ?? $this->createMock(OutboxService::class);
		$m['db'] = $overrides['db'] ?? $this->createMock(IDBConnection::class);
		$m['config'] = $overrides['config'] ?? $this->config();
		if (isset($overrides['appConfig'])) {
			$m['appConfig'] = $overrides['appConfig'];
		} else {
			$appConfig = $this->createMock(ConfigService::class);
			$appConfig->method('getBool')->willReturn(true);
			$m['appConfig'] = $appConfig;
		}
		$this->mocks = $m;
		return new ParticipationService(
			$m['participations'], $m['assignments'], $m['invitations'], $m['shareLinks'],
			$m['userManager'], $m['groupManager'], $m['circles'], $m['roles'], $m['tokens'], $m['sanitize'],
			$m['optOut'], $m['audit'], $m['outbox'], $m['db'], $m['config'], $m['appConfig'], null,
		);
	}

	private function tokens(): TokenService
	{
		$tokens = $this->createMock(TokenService::class);
		$tokens->method('generate')->willReturn('raw-token-abc');
		$tokens->method('hash')->willReturnCallback(static fn (string $t): string => hash('sha256', $t));
		return $tokens;
	}

	private function config(): IConfig
	{
		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValueString')->willReturnCallback(
			static fn (string $k, string $d = ''): string => $k === 'secret' ? 'test-secret' : $d);
		return $config;
	}

	private function survey(string $tier = 'anonymous'): Survey
	{
		$s = new Survey();
		$s->setId(42);
		$s->setTier($tier);
		$s->setTitle('T');
		return $s;
	}

	// ---- respondentKey: the single identity-shape truth -------------------

	public function testInvitationBatchIsCappedPerCall(): void
	{
		// §11.5: sends are bounded per survey action.
		$survey = new \OCA\SurveyCheck\Db\Survey();
		$survey->setId(7);
		$recipients = array_fill(0, ParticipationService::MAX_INVITATIONS_PER_CALL + 1, 'a@example.invalid');
		try {
			$this->service()->createInvitations($survey, $recipients, null, 'full', 'owner', 'http://nc');
			self::fail('an oversized invitation batch must be refused');
		} catch (ValidationException $e) {
			self::assertSame(['recipients' => 'too_many'], $e->getFields());
		}
	}

	public function testIdentifiedKeyCarriesRawIdentity(): void
	{
		$key = $this->service()->respondentKey($this->survey('identified'), 'uid', 'alice');
		self::assertSame('uid:alice', $key);
	}

	public function testAnonymousKeyNeverContainsRawIdentity(): void
	{
		$key = $this->service()->respondentKey($this->survey('anonymous'), 'uid', 'alice');
		self::assertStringStartsWith('ah:', $key);
		self::assertStringNotContainsString('alice', $key);
	}

	public function testConfidentialKeyIsHmacNotRaw(): void
	{
		$key = $this->service()->respondentKey($this->survey('confidential'), 'email', 'a@x.de');
		self::assertStringStartsWith('h:', $key);
		self::assertStringNotContainsString('a@x.de', $key);
	}

	public function testKeyIsStableButUnlinkableAcrossSurveys(): void
	{
		$svc = $this->service();
		$surveyA = $this->survey('anonymous');
		$k1 = $svc->respondentKey($surveyA, 'uid', 'alice');
		$k2 = $svc->respondentKey($surveyA, 'uid', 'alice');
		self::assertSame($k1, $k2, 'dedupe requires a stable key');

		$surveyB = new Survey();
		$surveyB->setId(43);
		$surveyB->setTier('anonymous');
		$k3 = $svc->respondentKey($surveyB, 'uid', 'alice');
		self::assertNotSame($k1, $k3, 'keys must not correlate one person across surveys');
	}

	// ---- createInvitations -------------------------------------------------

	public function testInvalidEmailsAreCountedNotInvited(): void
	{
		$result = $this->service()->createInvitations(
			$this->survey(), [['email' => 'not-an-email']], null, 'full', 'owner', 'https://b');
		self::assertSame(1, $result['invalid']);
		self::assertSame(0, $result['created']);
	}

	public function testDuplicateEmailIsDeduped(): void
	{
		$invitations = $this->createMock(InvitationMapper::class);
		$invitations->method('findByEmail')->willReturn(new Invitation());
		$invitations->expects(self::never())->method('insert');
		$result = $this->service(['invitations' => $invitations])->createInvitations(
			$this->survey(), [['email' => 'a@x.de']], null, 'full', 'owner', 'https://b');
		self::assertSame(1, $result['deduped']);
	}

	public function testOptedOutEmailIsSuppressed(): void
	{
		$optOut = $this->createMock(OptOutService::class);
		$optOut->method('isSuppressed')->willReturn(true);
		$invitations = $this->createMock(InvitationMapper::class);
		$invitations->method('findByEmail')->willReturn(null);
		$invitations->expects(self::never())->method('insert');
		$result = $this->service(['optOut' => $optOut, 'invitations' => $invitations])
			->createInvitations($this->survey(), [['email' => 'a@x.de']], null, 'full', 'owner', 'https://b');
		self::assertSame(1, $result['suppressed']);
		self::assertSame(0, $result['created']);
	}

	public function testInvitationStoresHashedTokenButLinkCarriesRaw(): void
	{
		$invitations = $this->createMock(InvitationMapper::class);
		$invitations->method('findByEmail')->willReturn(null);
		$invitations->method('insert')->willReturnCallback(static function (Invitation $inv): Invitation {
			$inv->setId(77);
			// the row must persist ONLY the hash — the raw token is the link secret
			self::assertSame(hash('sha256', 'raw-token-abc'), $inv->getTokenHash());
			self::assertNotSame('raw-token-abc', $inv->getTokenHash());
			self::assertStringNotContainsString('raw-token-abc', (string)json_encode([
				'token_hash' => $inv->getTokenHash(),
			]));
			return $inv;
		});
		$outbox = $this->createMock(OutboxService::class);
		$outbox->expects(self::once())->method('enqueue')
			->with(OutboxService::KIND_INVITE, 'a@x.de',
				self::callback(static fn (array $payload): bool =>
					str_ends_with((string)$payload['link'], '/i/raw-token-abc')),
				'invite:77', null);

		$result = $this->service(['invitations' => $invitations, 'outbox' => $outbox])
			->createInvitations($this->survey(), [['email' => 'a@x.de']], null, 'full', 'owner', 'https://b', true);
		self::assertSame(1, $result['created']);
		self::assertSame(['https://b/i/raw-token-abc'], $result['links']);
	}

	public function testInvitationsAreRefusedWhenInstanceToggleIsOff(): void
	{
		$appConfig = $this->createMock(ConfigService::class);
		$appConfig->method('getBool')->with('external_invites')->willReturn(false);
		$invitations = $this->createMock(InvitationMapper::class);
		$invitations->expects(self::never())->method('insert');
		$this->expectException(\OCA\SurveyCheck\Exception\DomainException::class);
		$this->service(['appConfig' => $appConfig, 'invitations' => $invitations])->createInvitations(
			$this->survey(), [['email' => 'a@x.de']], null, 'full', 'owner', 'https://b');
	}

	public function testShareLinksAreRefusedWhenInstanceToggleIsOff(): void
	{
		$appConfig = $this->createMock(ConfigService::class);
		$appConfig->method('getBool')->with('public_links')->willReturn(false);
		$shareLinks = $this->createMock(ShareLinkMapper::class);
		$shareLinks->expects(self::never())->method('insert');
		$this->expectException(\OCA\SurveyCheck\Exception\DomainException::class);
		$this->service(['appConfig' => $appConfig, 'shareLinks' => $shareLinks])->createShareLink(
			$this->survey(), null, null, [], false, 'owner');
	}

	// ---- createAssignments: group-overlap dedupe ---------------------------

	public function testUserInTwoAssignedGroupsGetsOneRow(): void
	{
		$userManager = $this->createMock(IUserManager::class);
		$groupManager = $this->createMock(IGroupManager::class);
		$groupManager->method('groupExists')->willReturn(true);
		$groupManager->method('displayNamesInGroup')->willReturnCallback(
			static fn (string $gid): array => $gid === 'g1' ? ['alice' => 'Alice', 'bob' => 'Bob'] : ['alice' => 'Alice']);

		$participations = $this->createMock(ParticipationMapper::class);
		$participations->method('findByKey')->willReturn(null);
		$insertedUids = [];
		$participations->method('insert')->willReturnCallback(
			static function (Participation $p) use (&$insertedUids): Participation {
				$insertedUids[] = $p->getRespondentUid();
				return $p;
			});

		$result = $this->service([
			'userManager' => $userManager,
			'groupManager' => $groupManager,
			'participations' => $participations,
		])->createAssignments($this->survey(),
			[['type' => 'group', 'id' => 'g1'], ['type' => 'group', 'id' => 'g2']],
			null, 'full', 'owner');

		sort($insertedUids);
		self::assertSame(['alice', 'bob'], $insertedUids, 'alice appears in both groups but must get exactly one row');
		self::assertSame(2, $result['created']);
	}

	public function testCircleAssignmentFansOutToLiveLocalMembers(): void
	{
		$circles = $this->createMock(CircleService::class);
		$circles->method('mayTargetCircle')->willReturn(true);
		$circles->method('localUserIdsInCircle')->willReturn(['alice', 'carol']);
		$participations = $this->createMock(ParticipationMapper::class);
		$participations->method('findByKey')->willReturn(null);
		$insertedUids = [];
		$participations->method('insert')->willReturnCallback(
			static function (Participation $p) use (&$insertedUids): Participation {
				$insertedUids[] = $p->getRespondentUid();
				return $p;
			});

		$result = $this->service(['circles' => $circles, 'participations' => $participations])
			->createAssignments($this->survey(), [['type' => 'circle', 'id' => 'circle-1']], null, 'full', 'owner');

		sort($insertedUids);
		self::assertSame(['alice', 'carol'], $insertedUids);
		self::assertSame(2, $result['created']);
	}

	public function testAuthorCannotTargetCircleTheyDoNotBelongTo(): void
	{
		$roles = $this->createMock(RoleService::class);
		$roles->method('isAppAdmin')->willReturn(false);
		$circles = $this->createMock(CircleService::class);
		$circles->method('mayTargetCircle')->willReturn(false);
		$this->expectException(\OCA\SurveyCheck\Exception\ValidationException::class);
		$this->service(['circles' => $circles, 'roles' => $roles])->createAssignments(
			$this->survey(), [['type' => 'circle', 'id' => 'secret-circle']], null, 'full', 'author');
	}

	public function testAuthorCannotTargetGroupTheyDoNotBelongTo(): void
	{
		$roles = $this->createMock(RoleService::class);
		$roles->method('isAppAdmin')->willReturn(false);
		$groupManager = $this->createMock(IGroupManager::class);
		$groupManager->method('groupExists')->willReturn(true);
		$groupManager->method('isInGroup')->willReturn(false);
		$this->expectException(\OCA\SurveyCheck\Exception\ValidationException::class);
		$this->service(['groupManager' => $groupManager, 'roles' => $roles])->createAssignments(
			$this->survey(), [['type' => 'group', 'id' => 'all-staff']], null, 'full', 'author');
	}

	public function testUnknownUserInTargetsIsRejected(): void
	{
		$userManager = $this->createMock(IUserManager::class);
		$userManager->method('userExists')->willReturn(false);
		$this->expectException(\OCA\SurveyCheck\Exception\ValidationException::class);
		$this->service(['userManager' => $userManager])->createAssignments(
			$this->survey(), [['type' => 'user', 'id' => 'ghost']], null, 'full', 'owner');
	}

	// ---- createAssignments: one row per real target (no synthetic bulk) ---

	public function testAssignmentRowsCarryRealUserAndGroupIds(): void
	{
		$userManager = $this->createMock(IUserManager::class);
		$userManager->method('userExists')->willReturn(true);
		$groupManager = $this->createMock(IGroupManager::class);
		$groupManager->method('groupExists')->willReturn(true);
		$groupManager->method('displayNamesInGroup')->willReturn(['alice' => 'Alice']);

		$assignments = $this->createMock(AssignmentMapper::class);
		$assignments->method('findTarget')->willReturn(null);
		$rows = [];
		$assignments->method('insert')->willReturnCallback(
			static function (\OCA\SurveyCheck\Db\Assignment $a) use (&$rows): \OCA\SurveyCheck\Db\Assignment {
				$rows[] = [$a->getTargetType(), $a->getTargetId()];
				return $a;
			});

		$this->service([
			'userManager' => $userManager,
			'groupManager' => $groupManager,
			'assignments' => $assignments,
		])->createAssignments($this->survey(),
			[['type' => 'user', 'id' => 'alice'], ['type' => 'group', 'id' => 'team-a']],
			null, 'full', 'owner');

		sort($rows);
		self::assertSame([['group', 'team-a'], ['user', 'alice']], $rows,
			'each target persists as its own row — never a hashed synthetic bulk row');
	}

	public function testRepeatedTargetInInputYieldsOneAssignmentRow(): void
	{
		$userManager = $this->createMock(IUserManager::class);
		$userManager->method('userExists')->willReturn(true);
		$assignments = $this->createMock(AssignmentMapper::class);
		$assignments->method('findTarget')->willReturn(null);
		$assignments->expects(self::once())->method('insert')
			->willReturnCallback(static fn (\OCA\SurveyCheck\Db\Assignment $a): \OCA\SurveyCheck\Db\Assignment => $a);

		$this->service(['userManager' => $userManager, 'assignments' => $assignments])
			->createAssignments($this->survey(),
				[['type' => 'user', 'id' => 'alice'], ['type' => 'user', 'id' => 'alice']],
				null, 'full', 'owner');
	}

	public function testExistingTargetRowIsReusedNotReinserted(): void
	{
		$userManager = $this->createMock(IUserManager::class);
		$userManager->method('userExists')->willReturn(true);
		$assignments = $this->createMock(AssignmentMapper::class);
		$assignments->method('findTarget')->willReturn(new \OCA\SurveyCheck\Db\Assignment());
		$assignments->expects(self::never())->method('insert');

		$this->service(['userManager' => $userManager, 'assignments' => $assignments])
			->createAssignments($this->survey(), [['type' => 'user', 'id' => 'alice']],
				null, 'full', 'owner');
	}

	public function testOverlongTargetIdIsRejected(): void
	{
		$userManager = $this->createMock(IUserManager::class);
		$userManager->method('userExists')->willReturn(true);
		$this->expectException(\OCA\SurveyCheck\Exception\ValidationException::class);
		$this->service(['userManager' => $userManager])->createAssignments(
			$this->survey(), [['type' => 'user', 'id' => str_repeat('x', 65)]], null, 'full', 'owner');
	}

	public function testEmptyTargetListIsRejected(): void
	{
		$this->expectException(\OCA\SurveyCheck\Exception\ValidationException::class);
		$this->service()->createAssignments($this->survey(), [], null, 'full', 'owner');
	}

	// ---- reconcileGroupMembership ------------------------------------------

	/**
	 * @param list<\OCA\SurveyCheck\Db\Assignment> $assignRows
	 * @param array<string,array<string,string>> $groupMembers gid → uid → display
	 */
	private function reconcileService(array $assignRows, array $groupMembers, array $pendingRows, array &$deleted, array &$inserted, array $circleMembers = []): ParticipationService
	{
		$groupManager = $this->createMock(IGroupManager::class);
		$groupManager->method('groupExists')->willReturnCallback(
			static fn (string $gid): bool => isset($groupMembers[$gid]));
		$groupManager->method('displayNamesInGroup')->willReturnCallback(
			static fn (string $gid): array => $groupMembers[$gid] ?? []);

		$assignments = $this->createMock(AssignmentMapper::class);
		$assignments->method('listForSurvey')->willReturn($assignRows);

		$participations = $this->createMock(ParticipationMapper::class);
		$participations->method('listForSurvey')->willReturn($pendingRows);
		// Model the dedupe probe honestly: a pending row for a uid answers
		// that uid\'s respondent_key, so reconcile never re-inserts them.
		$keyService = $this->service();
		$keySurvey = $this->survey();
		$knownKeys = [];
		foreach ($pendingRows as $row) {
			if ($row->getRespondentUid() !== null) {
				$knownKeys[$keyService->respondentKey($keySurvey, 'uid', $row->getRespondentUid())] = $row;
			}
		}
		$participations->method('findByKey')->willReturnCallback(
			static function (int $sid, string $key) use (&$knownKeys): ?Participation {
				return $knownKeys[$key] ?? null;
			});
		$participations->method('insert')->willReturnCallback(
			static function (Participation $p) use (&$inserted): Participation {
				$inserted[] = $p->getRespondentUid();
				return $p;
			});
		$participations->method('deleteById')->willReturnCallback(
			static function (int $id) use (&$deleted): void {
				$deleted[] = $id;
			});

		$circles = $this->createMock(CircleService::class);
		$circles->method('localUserIdsInCircle')->willReturnCallback(
			static fn (string $circleId): ?array => $circleMembers[$circleId] ?? null);

		return $this->service([
			'groupManager' => $groupManager,
			'circles' => $circles,
			'assignments' => $assignments,
			'participations' => $participations,
		]);
	}

	private function assignRow(string $type, string $id, string $wave = 'full'): \OCA\SurveyCheck\Db\Assignment
	{
		$a = new \OCA\SurveyCheck\Db\Assignment();
		$a->setSurveyId(42);
		$a->setTargetType($type);
		$a->setTargetId($id);
		$a->setWave($wave);
		return $a;
	}

	private function partRow(int $id, string $uid, string $status = 'pending', string $refType = 'assign'): Participation
	{
		$p = new Participation();
		$p->setId($id);
		$p->setSurveyId(42);
		$p->setRespondentUid($uid);
		$p->setStatus($status);
		$p->setRefType($refType);
		return $p;
	}

	public function testReconcileAddsRowForUserWhoJoinedGroupLater(): void
	{
		$deleted = [];
		$inserted = [];
		$svc = $this->reconcileService(
			[$this->assignRow('group', 'team-a')],
			['team-a' => ['alice' => 'Alice', 'carol' => 'Carol']],
			[$this->partRow(1, 'alice')],
			$deleted, $inserted);
		$result = $svc->reconcileGroupMembership($this->survey());
		self::assertSame(['carol'], $inserted, 'carol joined after fan-out and must get a pending row');
		self::assertSame([], $deleted);
		self::assertSame(1, $result['added']);
		self::assertSame(0, $result['removed']);
	}

	public function testReconcileRemovesPendingAssignRowOfUserWhoLeftAllGroups(): void
	{
		$deleted = [];
		$inserted = [];
		$svc = $this->reconcileService(
			[$this->assignRow('group', 'team-a')],
			['team-a' => ['alice' => 'Alice']],
			[$this->partRow(1, 'alice'), $this->partRow(2, 'bob')],
			$deleted, $inserted);
		$result = $svc->reconcileGroupMembership($this->survey());
		self::assertSame([2], $deleted, 'bob is in no current target — his pending assign row goes');
		self::assertSame(1, $result['removed']);
	}

	public function testReconcileKeepsUserStillCoveredByDirectUserAssignment(): void
	{
		$deleted = [];
		$inserted = [];
		$svc = $this->reconcileService(
			[$this->assignRow('group', 'team-a'), $this->assignRow('user', 'bob')],
			['team-a' => ['alice' => 'Alice']],
			[$this->partRow(1, 'alice'), $this->partRow(2, 'bob')],
			$deleted, $inserted);
		$result = $svc->reconcileGroupMembership($this->survey());
		self::assertSame([], $deleted, 'bob left the group but is still a direct user target');
		self::assertSame(0, $result['removed']);
	}

	public function testReconcileNeverTouchesAnsweredOrNonAssignRows(): void
	{
		$deleted = [];
		$inserted = [];
		// only pending rows reach listForSurvey(...,'pending') in production —
		// but the service must still skip non-assign ref types defensively.
		$svc = $this->reconcileService(
			[$this->assignRow('group', 'team-a')],
			['team-a' => ['alice' => 'Alice']],
			[$this->partRow(3, 'bob', 'pending', 'invite')],
			$deleted, $inserted);
		$result = $svc->reconcileGroupMembership($this->survey());
		self::assertSame([], $deleted, 'invite-channel rows are never reconcile-removed');
		self::assertSame(0, $result['removed']);
	}

	public function testReconcileSkipsSurveyWithoutGroupAssignments(): void
	{
		$deleted = [];
		$inserted = [];
		$svc = $this->reconcileService(
			[$this->assignRow('user', 'alice')],
			[],
			[$this->partRow(1, 'alice')],
			$deleted, $inserted);
		$result = $svc->reconcileGroupMembership($this->survey());
		self::assertSame(['added' => 0, 'removed' => 0], $result);
		self::assertSame([], $inserted);
		self::assertSame([], $deleted);
	}

	public function testReconcileSkipsRemovalWhenLegacyUnknownTargetRowsExist(): void
	{
		$deleted = [];
		$inserted = [];
		$svc = $this->reconcileService(
			[$this->assignRow('group', 'team-a'), $this->assignRow('bulk', hash('sha256', 'legacy'))],
			['team-a' => ['alice' => 'Alice']],
			[$this->partRow(2, 'bob')],
			$deleted, $inserted);
		$result = $svc->reconcileGroupMembership($this->survey());
		self::assertSame([], $deleted, 'illegible legacy rows mean incomplete coverage — never remove');
		self::assertSame(0, $result['removed']);
	}

	public function testReconcileAddsJoinerAndRemovesLeaverForCircleAssignments(): void
	{
		$deleted = [];
		$inserted = [];
		$svc = $this->reconcileService(
			[$this->assignRow('circle', 'circle-1')],
			[],
			[$this->partRow(1, 'alice'), $this->partRow(2, 'bob')],
			$deleted, $inserted,
			['circle-1' => ['alice', 'carol']]);
		$result = $svc->reconcileGroupMembership($this->survey());
		self::assertSame(['carol'], $inserted);
		self::assertSame([2], $deleted);
		self::assertSame(['added' => 1, 'removed' => 1], $result);
	}

	public function testReconcileNeverRemovesWhenCircleMembershipIsUnresolvable(): void
	{
		$deleted = [];
		$inserted = [];
		$svc = $this->reconcileService(
			[$this->assignRow('circle', 'dissolved-circle')],
			[],
			[$this->partRow(2, 'bob')],
			$deleted, $inserted,
			[]);
		$result = $svc->reconcileGroupMembership($this->survey());
		self::assertSame([], $deleted);
		self::assertSame(0, $result['removed']);
	}

	public function testReconcileIsIdempotentWhenNothingChanged(): void
	{
		$deleted = [];
		$inserted = [];
		$participations = null;
		$groupManager = $this->createMock(IGroupManager::class);
		$groupManager->method('groupExists')->willReturn(true);
		$groupManager->method('displayNamesInGroup')->willReturn(['alice' => 'Alice']);
		$assignments = $this->createMock(AssignmentMapper::class);
		$assignments->method('listForSurvey')->willReturn([$this->assignRow('group', 'team-a')]);
		$participations = $this->createMock(ParticipationMapper::class);
		$participations->method('listForSurvey')->willReturn([$this->partRow(1, 'alice')]);
		// alice already has a row — the key probe finds it, nothing is inserted
		$participations->method('findByKey')->willReturn($this->partRow(1, 'alice'));
		$participations->expects(self::never())->method('insert');
		$participations->expects(self::never())->method('deleteById');
		$result = $this->service([
			'groupManager' => $groupManager,
			'assignments' => $assignments,
			'participations' => $participations,
		])->reconcileGroupMembership($this->survey());
		self::assertSame(['added' => 0, 'removed' => 0], $result);
	}
}
