<?php

declare(strict_types=1);

namespace OCA\SurveyCheck\Tests\Integration;

use OCA\SurveyCheck\AppInfo\Application;
use OCA\SurveyCheck\Service\UpgradeBackupCatalog;
use OCA\SurveyCheck\Service\UpgradeBackupService;
use OCP\Files\IRootFolder;
use PHPUnit\Framework\TestCase;

/**
 * Snapshot integrity on the real instance: the backup an upgrade depends on
 * must actually contain every table as valid JSON with matching checksums.
 * Restore is deliberately NOT exercised here — it rewrites live tables and
 * this instance is shared; restore correctness is covered by the checksum/
 * format contract assertions instead.
 */
final class UpgradeBackupSnapshotTest extends TestCase
{
	private static bool $nc = false;
	private static ?\Psr\Container\ContainerInterface $container = null;
	private array $createdIds = [];

	public static function setUpBeforeClass(): void
	{
		self::$nc = class_exists(\OC::class) && \OC::$server !== null;
		if (self::$nc) {
			self::$container = (new Application())->getContainer();
		}
	}

	protected function setUp(): void
	{
		if (!self::$nc) {
			self::markTestSkipped('Requires the Nextcloud database.');
		}
	}

	protected function tearDown(): void
	{
		if (!self::$nc || $this->createdIds === []) {
			return;
		}
		// clean up only what this test created — never touch other snapshots
		try {
			$root = self::$container->get(IRootFolder::class);
			$appData = $root->get('appdata_' . \OC::$server->get(\OCP\IConfig::class)->getSystemValueString('instanceid')
				. '/surveycheck/' . UpgradeBackupCatalog::APPDATA_ROOT);
			foreach ($this->createdIds as $id) {
				try {
					$appData->get($id)->delete();
				} catch (\Throwable) {
				}
			}
		} catch (\Throwable) {
		}
	}

	public function testSnapshotContainsValidTablesWithMatchingChecksums(): void
	{
		$service = self::$container->get(UpgradeBackupService::class);
		$meta = $service->createSnapshot('integration-test', false);
		$id = (string)($meta['id'] ?? $meta['snapshot'] ?? '');
		self::assertNotEmpty($id, 'snapshot id returned');
		$this->createdIds[] = $id;

		// appears in listing
		$listed = array_map(static fn ($s): string => (string)($s['id'] ?? ''), $service->listSnapshots());
		self::assertContains($id, $listed);

		// read back through the filesystem: every table file must be valid
		// JSON whose sha256 matches the manifest checksum.
		$root = self::$container->get(IRootFolder::class);
		$folder = $root->get('appdata_' . \OC::$server->get(\OCP\IConfig::class)->getSystemValueString('instanceid')
			. '/surveycheck/' . UpgradeBackupCatalog::APPDATA_ROOT . '/' . $id);
		$manifest = json_decode($folder->get('manifest.json')->getContent(), true, 512, JSON_THROW_ON_ERROR);
		self::assertArrayHasKey('tables', $manifest);
		self::assertNotEmpty($manifest['tables']);

		foreach ($manifest['tables'] as $table => $info) {
			$file = $folder->get('tables/' . $table . '.json');
			$content = $file->getContent();
			self::assertSame($info['checksum'], hash('sha256', $content),
				"checksum mismatch for $table — a corrupted backup must be detectable");
			$rows = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
			self::assertIsArray($rows);
			self::assertCount($info['rowCount'], $rows, "row count drift for $table");
		}
	}

	public function testSnapshotIncludesAppConfigAndMigrationState(): void
	{
		$service = self::$container->get(UpgradeBackupService::class);
		$meta = $service->createSnapshot('integration-test', false);
		$id = (string)($meta['id'] ?? $meta['snapshot'] ?? '');
		$this->createdIds[] = $id;

		$root = self::$container->get(IRootFolder::class);
		$folder = $root->get('appdata_' . \OC::$server->get(\OCP\IConfig::class)->getSystemValueString('instanceid')
			. '/surveycheck/' . UpgradeBackupCatalog::APPDATA_ROOT . '/' . $id);
		// without migration state a restore cannot know which migrations ran —
		// restoring into a newer schema would corrupt silently.
		foreach (['appconfig.json', 'migrations.json'] as $file) {
			$decoded = json_decode($folder->get($file)->getContent(), true, 512, JSON_THROW_ON_ERROR);
			self::assertIsArray($decoded, "$file must be valid JSON");
		}
	}
}
