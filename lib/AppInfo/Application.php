<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\AppInfo;

use OCA\SurveyCheck\BackgroundJob\TransferApplyJob;
use OCA\SurveyCheck\Controller\TransferApiController;
use OCA\SurveyCheck\Integration\TicketCheck\TicketCheckContract;
use OCA\SurveyCheck\Listener\TicketResolvedListener;
use OCA\SurveyCheck\Repair\BackupBeforeUpdate;
use OCA\SurveyCheck\Repair\EnsureSurveyCheckDefaults;
use OCA\SurveyCheck\Repair\EnsureSurveyCheckSchema;
use OCA\SurveyCheck\Repair\UninstallDropTables;
use OCA\SurveyCheck\Service\InstanceBrandService;
use OCA\SurveyCheck\Service\UpgradeBackupService;
use OCA\SurveyCheck\Support\NavGate;
use OCP\App\IAppManager;
use OCP\AppFramework\App;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IBootstrap;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\Files\IRootFolder;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\L10N\IFactory as IL10NFactory;
use OCP\Lock\ILockingProvider;
use OCP\Security\Bruteforce\IThrottler;
use OCP\User\Events\UserDeletedEvent;
use Psr\Log\LoggerInterface;
use OCA\SurveyCheck\Repair\VerifyDeployedTree;

// Bundled splitbrain/phpQRCode lives under lib/Vendor. Nextcloud only autoloads
// OCA\* classes, so map the vendored prefix here (appended — never shadows
// OCP/OC; same pattern as tourcheck).
spl_autoload_register(static function (string $class): void {
	$prefix = 'splitbrain\\phpQRCode\\';
	if (str_starts_with($class, $prefix)) {
		$file = __DIR__ . '/../Vendor/splitbrain/phpQRCode/'
			. str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
		if (is_file($file)) {
			require_once $file;
		}
	}
}, true, false);

class Application extends App implements IBootstrap
{
	public const APP_ID = 'surveycheck';

	public function __construct()
	{
		parent::__construct(self::APP_ID);
	}

	public function register(IRegistrationContext $context): void
	{
		$context->registerService(VerifyDeployedTree::class, function ($c): VerifyDeployedTree {
			return new VerifyDeployedTree();
		});
		$context->registerService(InstanceBrandService::class, function ($c): InstanceBrandService {
			return new InstanceBrandService($c->get(IConfig::class));
		});
		// Repair steps — explicit registration, full constructor args
		// (repair-step-di rule: never rely on autowiring here).
		$context->registerMiddleware(\OCA\SurveyCheck\Middleware\PublicCookieFreeMiddleware::class);
		// GDPR user deletion sweep (MH-11/US-052/053) — never blocks deletion.
		$context->registerEventListener(
			UserDeletedEvent::class,
			\OCA\SurveyCheck\Listener\UserDeletedListener::class
		);
		$context->registerCapability(\OCA\SurveyCheck\Capabilities::class);
		$context->registerNotifierService(\OCA\SurveyCheck\Notification\Notifier::class);
		$context->registerDashboardWidget(\OCA\SurveyCheck\Dashboard\OpenSurveysWidget::class);
		$context->registerSearchProvider(\OCA\SurveyCheck\Search\SurveyProvider::class);
		// MH-13 optional suite hook. The event name is a string contract, not
		// a class lookup: with TicketCheck absent nothing is autoloaded and the
		// listener itself additionally checks app availability before ingesting.
		$context->registerEventListener(
			TicketCheckContract::TICKET_RESOLVED_EVENT_CLASS,
			TicketResolvedListener::class,
		);

		$context->registerService(EnsureSurveyCheckSchema::class, function ($c): EnsureSurveyCheckSchema {
			return new EnsureSurveyCheckSchema(
				$c->get(IDBConnection::class),
				$c->get(IConfig::class),
			);
		});
		$context->registerService(EnsureSurveyCheckDefaults::class, function ($c): EnsureSurveyCheckDefaults {
			return new EnsureSurveyCheckDefaults(
				$c->get(IGroupManager::class),
			);
		});
		$context->registerService(UpgradeBackupService::class, function ($c): UpgradeBackupService {
			return new UpgradeBackupService(
				$c->get(IDBConnection::class),
				$c->get(IConfig::class),
				$c->get(IRootFolder::class),
				$c->get(IAppManager::class),
				$c->get(ILockingProvider::class),
				$c->get(LoggerInterface::class),
				$c->get(IAppConfig::class),
			);
		});
		$context->registerService(BackupBeforeUpdate::class, function ($c): BackupBeforeUpdate {
			return new BackupBeforeUpdate(
				$c->get(UpgradeBackupService::class),
			);
		});
		$context->registerService(UninstallDropTables::class, function ($c): UninstallDropTables {
			return new UninstallDropTables(
				$c->get(IDBConnection::class),
				$c->get(IConfig::class),
				$c->get(IRootFolder::class),
			);
		});

		// ── Config & data transfer (test → production) ──────────────────
		$context->registerService(\OCA\SurveyCheck\ConfigTransfer\TransferManifest::class,
			fn () => new \OCA\SurveyCheck\ConfigTransfer\TransferManifest());
		$context->registerService(\OCA\SurveyCheck\ConfigTransfer\TransferHooks::class,
			function ($c): \OCA\SurveyCheck\ConfigTransfer\TransferHooks {
				return new \OCA\SurveyCheck\ConfigTransfer\TransferHooks(
					$c->get(\OCA\SurveyCheck\Service\ConfigService::class),
					$c->get(\OCA\SurveyCheck\Service\RoleService::class),
					$c->get(UpgradeBackupService::class),
					$c->get(\OCA\SurveyCheck\Service\AuditService::class),
					$c->get(LoggerInterface::class),
				);
			});
		$context->registerService(\OCA\SurveyCheck\ConfigTransfer\TransferPendingStore::class,
			fn ($c) => new \OCA\SurveyCheck\ConfigTransfer\TransferPendingStore(
				$c->get(IRootFolder::class), $c->get(IConfig::class), self::APP_ID,
				$c->get(\Psr\Log\LoggerInterface::class),
				));
		$context->registerService(\OCA\SurveyCheck\ConfigTransfer\TransferReceiptStore::class,
			fn ($c) => new \OCA\SurveyCheck\ConfigTransfer\TransferReceiptStore(
				$c->get(IConfig::class), self::APP_ID));
		$context->registerService(\OCA\SurveyCheck\ConfigTransfer\TransferService::class,
			function ($c): \OCA\SurveyCheck\ConfigTransfer\TransferService {
				return new \OCA\SurveyCheck\ConfigTransfer\TransferService(
					$c->get(IDBConnection::class),
					$c->get(IConfig::class),
					$c->get(IUserManager::class),
					$c->get(IGroupManager::class),
					$c->get(IRootFolder::class),
					$c->get(IAppManager::class),
					$c->get(ILockingProvider::class),
					$c->get(IURLGenerator::class),
					$c->get(LoggerInterface::class),
					$c->get(\OCA\SurveyCheck\ConfigTransfer\TransferManifest::class),
					$c->get(\OCA\SurveyCheck\ConfigTransfer\TransferHooks::class),
					$c->get(\OCA\SurveyCheck\ConfigTransfer\TransferPendingStore::class),
					$c->get(\OCA\SurveyCheck\ConfigTransfer\TransferReceiptStore::class),
					self::APP_ID,
					$c->get(IAppConfig::class),
				);
			});
		$context->registerService(TransferApplyJob::class, function ($c): TransferApplyJob {
			return new TransferApplyJob(
				$c->get(ITimeFactory::class),
				$c->get(\OCA\SurveyCheck\ConfigTransfer\TransferService::class),
				$c->get(ILockingProvider::class),
				$c->get(IJobList::class),
				$c->get(LoggerInterface::class),
			);
		});
		$context->registerService(TransferApiController::class, function ($c): TransferApiController {
			return new TransferApiController(
				self::APP_ID,
				$c->get(IRequest::class),
				$c->get(\OCA\SurveyCheck\ConfigTransfer\TransferHooks::class),
				$c->get(\OCA\SurveyCheck\ConfigTransfer\TransferService::class),
				$c->get(IJobList::class),
				$c->get(IThrottler::class),
				$c->get(IGroupManager::class),
				$c->get(IUserSession::class),
				$c->get(IL10NFactory::class),
			);
		});
	}

	public function boot(IBootContext $context): void
	{
		$container = $context->getAppContainer();
		NavGate::register(
			$container,
			'surveycheck.page.index',
			'app.svg',
			'SurveyCheck',
			10,
			static function (string $uid, $container): bool {
				try {
					return $container->get(\OCA\SurveyCheck\Service\RoleService::class)->mayEnter($uid);
				} catch (\Throwable) {
					return false;
				}
			},
		);
		try {
			$context->getServerContainer()->get(\OCP\Activity\IManager::class)
				->registerProvider(\OCA\SurveyCheck\Activity\Provider::class);
		} catch (\Throwable) {
			// Activity app absent/disabled — events are best-effort.
		}
	}
}
