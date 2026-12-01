<?php

declare(strict_types=1);

namespace OCA\SurveyCheck\Tests\Unit\Listener;

use OCA\SurveyCheck\Listener\UserDeletedListener;
use OCA\SurveyCheck\Service\ConfigService;
use OCA\SurveyCheck\Service\ErasureService;
use OCA\SurveyCheck\Service\RoleService;
use OCP\EventDispatcher\Event;
use OCP\IUser;
use OCP\User\Events\UserDeletedEvent;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * User-deletion hygiene: the sweep runs with uid + e-mail, access allow
 * lists are scrubbed, and no failure may ever block the deletion itself.
 */
final class UserDeletedListenerTest extends TestCase
{
	private function listener(array $o): UserDeletedListener
	{
		return new UserDeletedListener(
			$o['erasure'] ?? $this->createMock(ErasureService::class),
			$o['roles'] ?? $this->createMock(RoleService::class),
			$o['config'] ?? $this->createMock(ConfigService::class),
			$o['logger'] ?? $this->createMock(LoggerInterface::class),
		);
	}

	private function event(string $uid = 'alice', ?string $email = 'alice@example.org'): UserDeletedEvent
	{
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($uid);
		$user->method('getEMailAddress')->willReturn($email);
		return new UserDeletedEvent($user);
	}

	public function testErasureRunsWithUidEmailAndAdminPool(): void
	{
		$erasure = $this->createMock(ErasureService::class);
		$erasure->expects(self::once())->method('eraseUser')
			->with('alice', ['rootadmin'], 'system', 'alice@example.org')
			->willReturn(['errors' => []]);
		$roles = $this->createMock(RoleService::class);
		$roles->method('adminList')->willReturn(['rootadmin']);
		$config = $this->createMock(ConfigService::class);
		$config->method('get')->with('access_users')->willReturn('bob,alice,carol');
		$config->expects(self::once())->method('set')
			->with('access_users', 'bob,carol');

		$this->listener([
			'erasure' => $erasure, 'roles' => $roles, 'config' => $config,
		])->handle($this->event());
	}

	public function testErasureFailureNeverPropagates(): void
	{
		$erasure = $this->createMock(ErasureService::class);
		$erasure->method('eraseUser')->willThrowException(new \RuntimeException('table missing'));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects(self::atLeastOnce())->method('warning');
		$config = $this->createMock(ConfigService::class);
		$config->method('get')->willReturn('');
		// No exception may escape — user deletion must proceed.

		$this->listener(['erasure' => $erasure, 'logger' => $logger, 'config' => $config])
			->handle($this->event());
		self::addToAssertionCount(1);
	}

	public function testStepErrorsInsideReportAreLoggedNotThrown(): void
	{
		$erasure = $this->createMock(ErasureService::class);
		$erasure->method('eraseUser')->willReturn(['errors' => ['identity: boom']]);
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects(self::once())->method('warning')
			->with('surveycheck user erasure step failed', self::anything());
		$config = $this->createMock(ConfigService::class);
		$config->method('get')->willReturn('');

		$this->listener(['erasure' => $erasure, 'logger' => $logger, 'config' => $config])
			->handle($this->event());
	}

	public function testAccessListUntouchedWhenUidAbsent(): void
	{
		$config = $this->createMock(ConfigService::class);
		$config->method('get')->willReturn('bob,carol');
		$config->expects(self::never())->method('set');

		$this->listener(['config' => $config])->handle($this->event());
	}

	public function testUnrelatedEventsAreIgnored(): void
	{
		$erasure = $this->createMock(ErasureService::class);
		$erasure->expects(self::never())->method('eraseUser');

		$this->listener(['erasure' => $erasure])->handle(new Event());
	}

	public function testNullEmailIsPassedThroughAsNull(): void
	{
		$erasure = $this->createMock(ErasureService::class);
		$erasure->expects(self::once())->method('eraseUser')
			->with('alice', self::anything(), 'system', null)
			->willReturn(['errors' => []]);
		$config = $this->createMock(ConfigService::class);
		$config->method('get')->willReturn('');

		$this->listener(['erasure' => $erasure, 'config' => $config])
			->handle($this->event('alice', null));
	}
}
