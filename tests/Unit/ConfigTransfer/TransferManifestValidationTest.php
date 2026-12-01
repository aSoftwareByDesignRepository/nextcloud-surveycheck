<?php
declare(strict_types=1);

namespace OCA\SurveyCheck\Tests\Unit\ConfigTransfer;

use OCA\SurveyCheck\ConfigTransfer\AbstractTransferManifest;
use OCA\SurveyCheck\ConfigTransfer\TransferManifest;
use PHPUnit\Framework\TestCase;

/**
 * The manifest drives what export/import is allowed to touch. A malformed
 * manifest must be caught by validate() — and the shipped manifest itself
 * must always validate clean, or apply would corrupt config silently.
 */
final class TransferManifestValidationTest extends TestCase
{
	public function testShippedManifestValidatesClean(): void
	{
		$manifest = new TransferManifest();
		self::assertSame([], $manifest->validate(),
			'the shipped manifest must never have validation problems');
	}

	public function testShippedManifestCoversExpectedTablesAndKeys(): void
	{
		$manifest = new TransferManifest();
		self::assertNotEmpty($manifest->keys());
		self::assertNotEmpty($manifest->tables());
		// security-class keys exist and are flagged — export must treat them
		// distinctly from cosmetic settings.
		$securityKeys = 0;
		foreach ($manifest->keys() as $key => $spec) {
			if (($spec['security'] ?? false) === true) {
				$securityKeys++;
			}
		}
		self::assertGreaterThan(3, $securityKeys);
	}

	public function testTableSortRespectsFkDependencies(): void
	{
		$manifest = new TransferManifest();
		$order = $manifest->transferableTablesSorted();
		self::assertNotEmpty($order);
		self::assertContainsOnly('string', $order);
		// parents must come before children wherever depends_on is declared
		$pos = array_flip($order);
		foreach ($manifest->tables() as $table => $spec) {
			if (!isset($pos[$table])) {
				continue;
			}
			foreach ((array)($spec['depends_on'] ?? []) as $parent) {
				if (!isset($pos[$parent])) {
					continue;
				}
				self::assertLessThan($pos[$table], $pos[$parent],
					"parent $parent must sort before child $table");
			}
		}
		// reverse order must be the exact inverse (delete order)
		self::assertSame(array_reverse($order), $manifest->transferableTablesReverseSorted());
	}

	public function testJsonPathValidation(): void
	{
		self::assertTrue(AbstractTransferManifest::isWellFormedJsonPath('$.items[*].uid'));
		self::assertTrue(AbstractTransferManifest::isWellFormedJsonPath('$.owner'));
		self::assertFalse(AbstractTransferManifest::isWellFormedJsonPath('items.uid'));
		self::assertFalse(AbstractTransferManifest::isWellFormedJsonPath(''));
		self::assertFalse(AbstractTransferManifest::isWellFormedJsonPath('$'));
	}

	public function testExtractJsonRefsFindsNestedValues(): void
	{
		$node = ['a' => ['b' => ['uid' => 'alice']], 'list' => [['uid' => 'bob']]];
		$refs = AbstractTransferManifest::extractJsonRefs($node, '$.a.b.uid');
		self::assertSame([['path' => '$.a.b.uid', 'value' => 'alice']], $refs);
		$refs = AbstractTransferManifest::extractJsonRefs($node, '$.list[*].uid');
		self::assertCount(1, $refs);
		self::assertSame('bob', $refs[0]['value']);
		self::assertSame('$.list[0].uid', $refs[0]['path']);
	}

	public function testMalformedManifestIsCaughtByValidate(): void
	{
		$broken = new class extends AbstractTransferManifest {
			public function schemaVersion(): int
			{
				return 1;
			}

			public function keys(): array
			{
				return self::normaliseKeys([
					'bad key!' => ['class' => 'plain', 'section' => 'x'],
					'mystery' => ['class' => 'nonexistent', 'section' => 'x'],
				]);
			}

			public function tables(): array
			{
				return [];
			}
		};
		$problems = $broken->validate();
		self::assertNotEmpty($problems);
		self::assertGreaterThanOrEqual(2, count($problems));
	}
}
