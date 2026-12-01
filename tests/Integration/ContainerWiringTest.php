<?php

declare(strict_types=1);

namespace OCA\SurveyCheck\Tests\Integration;

use OCA\SurveyCheck\AppInfo\Application;
use OCP\App\IAppManager;
use PHPUnit\Framework\TestCase;

/**
 * Boots the real NC DI container and resolves the app's critical services.
 * Catches constructor-autowiring fatals (wrong interface, missing binding,
 * scalar injection) that unit mocks cannot see — the exact failure class
 * behind the invite-mail getURLGenerator() and OCP\Defaults regressions.
 *
 * Only meaningful inside the Docker tree (bootstrap loads lib/base.php
 * there); skipped gracefully on host runs without a server.
 */
final class ContainerWiringTest extends TestCase
{
	private static bool $nc = false;
	private static ?\Psr\Container\ContainerInterface $container = null;

	public static function setUpBeforeClass(): void
	{
		self::$nc = class_exists(\OC::class) && \OC::$server !== null;
		if (!self::$nc) {
			return;
		}
		$app = new Application();
		self::$container = $app->getContainer();
	}

	/** @return array<string,list<string>> */
	public static function serviceProvider(): array
	{
		return [
			'survey service' => [\OCA\SurveyCheck\Service\SurveyService::class],
			'participation' => [\OCA\SurveyCheck\Service\ParticipationService::class],
			'submission' => [\OCA\SurveyCheck\Service\SubmissionService::class],
			'option' => [\OCA\SurveyCheck\Service\OptionService::class],
			'outbox' => [\OCA\SurveyCheck\Service\OutboxService::class],
			'mail send' => [\OCA\SurveyCheck\Service\MailSendService::class],
			'export' => [\OCA\SurveyCheck\Service\ExportService::class],
			'voting codes' => [\OCA\SurveyCheck\Service\VotingCodeService::class],
			'license' => [\OCA\SurveyCheck\Service\LicenseService::class],
			'audit' => [\OCA\SurveyCheck\Service\AuditService::class],
			'api controller' => [\OCA\SurveyCheck\Controller\SurveyApiController::class],
			'public controller' => [\OCA\SurveyCheck\Controller\PublicController::class],
			'moderation controller' => [\OCA\SurveyCheck\Controller\ModerationApiController::class],
			'reminder controller' => [\OCA\SurveyCheck\Controller\ReminderApiController::class],
			'preview controller' => [\OCA\SurveyCheck\Controller\PreviewApiController::class],
			'option controller' => [\OCA\SurveyCheck\Controller\OptionApiController::class],
		];
	}

	/** @dataProvider serviceProvider */
	public function testServiceResolves(string $class): void
	{
		if (!self::$nc) {
			self::markTestSkipped('Nextcloud server not bootstrapped (host run)');
		}
		$instance = self::$container->get($class);
		self::assertInstanceOf($class, $instance);
	}

	public function testAppIsInstalledAndMappersReachDb(): void
	{
		if (!self::$nc) {
			self::markTestSkipped('Nextcloud server not bootstrapped (host run)');
		}
		self::assertTrue(\OC::$server->get(IAppManager::class)->isInstalled(Application::APP_ID));
		$db = self::$container->get(\OCP\IDBConnection::class);
		$qb = $db->getQueryBuilder();
		$qb->select($qb->func()->count('*'))->from('svc_survey');
		self::assertIsInt((int)$qb->executeQuery()->fetchOne());
	}
}
