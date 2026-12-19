<?php

declare(strict_types=1);

namespace OCA\SurveyCheck\Tests\Integration;

use OCA\SurveyCheck\Exception\UpgradeBackupException;
use OCA\SurveyCheck\Service\UpgradeBackupService;
use OCA\SurveyCheck\Tests\Support\UpgradeBackupStateGuard;
use OCP\IDBConnection;
use OCP\IAppConfig;
use Test\TestCase;

final class UpgradeBackupIntegrationTest extends TestCase
{
	private UpgradeBackupService $backupService;
	private IDBConnection $db;
	private UpgradeBackupStateGuard $backupStateGuard;

	protected function setUp(): void
	{
		parent::setUp();
		// createSnapshot() writes a real snapshot under appdata and updates the
		// upgrade_backup_last_snapshot_id registry — record the baseline first so
		// the guard can sweep them in tearDown.
		$this->backupStateGuard = new UpgradeBackupStateGuard();
		$this->backupStateGuard->setUp();
		$this->backupService = \OCP\Server::get(UpgradeBackupService::class);
		$this->db = \OCP\Server::get(IDBConnection::class);
	}

	protected function tearDown(): void
	{
		$this->backupStateGuard->tearDown();
		parent::tearDown();
	}

	public function testCreateListAndRestoreRoundTrip(): void
	{
		if (!$this->db->tableExists('svc_survey')) {
			self::markTestSkipped('SurveyCheck tables not present in this instance.');
		}

		$before = $this->countRows('svc_survey');

		$result = $this->backupService->createSnapshot('integration-test');
		$snapshotId = $result['id'];
		self::assertNotSame('', $snapshotId);
		self::assertTrue($result['manifest']['complete'] ?? false);
		self::assertNotEmpty($result['manifest']['tables'] ?? [], 'Snapshot must include table metadata when tables exist.');

		$snapshots = $this->backupService->listSnapshots();
		$ids = array_map(static fn (array $snapshot): string => (string)($snapshot['id'] ?? ''), $snapshots);
		self::assertContains($snapshotId, $ids, 'listSnapshots must find the snapshot just created');

		$this->db->getQueryBuilder()
			->delete('svc_survey')
			->executeStatement();
		self::assertSame(0, $this->countRows('svc_survey'));

		$this->backupService->restoreSnapshot($snapshotId, false);
		self::assertSame($before, $this->countRows('svc_survey'));
	}

	public function testRestoreRejectsInvalidSnapshotId(): void
	{
		$this->expectException(UpgradeBackupException::class);
		$this->backupService->restoreSnapshot('../evil', false);
	}

	/**
	 * Sensitive app config values are stored as encrypted envelopes. A restore
	 * that deletes and rewrites them through the legacy setter leaves them
	 * unreadable (this happened for real: a restore silently killed the
	 * instance license). They are instance-bound credentials, so the backup
	 * excludes them and a restore leaves the live value untouched.
	 */
	public function testRestoreNeverClobbersSensitiveAppConfig(): void
	{
		if (!$this->db->tableExists('svc_survey')) {
			self::markTestSkipped('SurveyCheck tables not present in this instance.');
		}
		$appConfig = \OCP\Server::get(IAppConfig::class);
		$key = 'sensitive_restore_probe';
		$appConfig->setValueString('surveycheck', $key, 'before-snapshot', true);
		try {
			$snapshot = $this->backupService->createSnapshot('integration-test');
			$appConfig->setValueString('surveycheck', $key, 'after-snapshot', true);
			$this->backupService->restoreSnapshot((string)$snapshot['id'], false);
			self::assertSame('after-snapshot', $appConfig->getValueString('surveycheck', $key),
				'a restore must never rewrite a sensitive value from the backup');
		} finally {
			$appConfig->deleteKey('surveycheck', $key);
		}
	}

	private function countRows(string $table): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('*', 'cnt'))
			->from($table);
		$result = $qb->executeQuery();
		$count = (int)$result->fetchOne();
		$result->closeCursor();

		return $count;
	}
}
