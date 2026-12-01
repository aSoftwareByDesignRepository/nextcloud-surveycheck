<?php
declare(strict_types=1);

namespace OCA\SurveyCheck\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Kills the trigger-service bug class permanently: service code wrote
 * payloadJson/fireAt/status/createdAt on TrigEvent — fields the entity
 * never had — and every unit test passed because mocks don't validate
 * attributes. This scan extracts every ->setX()/->getX() call on variables
 * of entity type per file and fails on any attribute the entity does not
 * declare.
 */
final class EntityFieldDriftTest extends TestCase
{
	private static string $lib;

	public static function setUpBeforeClass(): void
	{
		self::$lib = dirname(__DIR__, 2) . '/lib';
	}

	/** @return array<string,list<string>> entity short name → properties */
	private static function entityProperties(): array
	{
		$out = [];
		foreach (glob(self::$lib . '/Db/*.php') ?: [] as $file) {
			if (str_ends_with($file, 'Mapper.php')) {
				continue;
			}
			$src = (string)file_get_contents($file);
			if (!preg_match('/class\s+(\w+)\s+extends\s+Entity/', $src, $m)) {
				continue;
			}
			preg_match_all('/protected\s+\$(\w+)\s*;/', $src, $props);
			$out[$m[1]] = array_merge(['id'], $props[1]);
		}
		return $out;
	}

	public function testEveryEntityFieldAccessExists(): void
	{
		$entities = self::entityProperties();
		self::assertNotEmpty($entities, 'scan precondition: entities found');

		$violations = [];
		$checked = 0;
		$it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::$lib, \FilesystemIterator::SKIP_DOTS));
		foreach ($it as $file) {
			if (!str_ends_with((string)$file, '.php')) {
				continue;
			}
			$src = (string)file_get_contents((string)$file);
			// collect per-file entity variable bindings:
			// "$x = new EntityName(", "function f(EntityName $x", "(EntityName $x"
			$vars = [];
			foreach ($entities as $entity => $_) {
				$hasDbImport = (bool)preg_match('/\buse\s+OCA\\\\SurveyCheck\\\\Db\\\\' . $entity . '\b/', $src);
				// a foreign import of the same short name (e.g. Symfony's
				// Console Question) wins — the Db entity cannot be meant.
				$foreignImport = (bool)preg_match('/\buse\s+(?!OCA\\\\SurveyCheck\\\\Db\\\\)[\w\\\\]+\\\\' . $entity . '\s*;/', $src);
				if ($foreignImport && !$hasDbImport) {
					continue;
				}
				if (!$hasDbImport && !preg_match('/\bnew\s+' . $entity . '\s*\(/', $src)) {
					continue;
				}
				preg_match_all('/\$(\w+)\s*=\s*new\s+' . $entity . '\s*\(/', $src, $m1);
				preg_match_all('/' . $entity . '\s+\$(\w+)/', $src, $m2);
				foreach (array_merge($m1[1], $m2[1]) as $var) {
					$vars[$var] = $entity;
				}
			}
			foreach ($vars as $var => $entity) {
				preg_match_all('/\$' . preg_quote($var, '/') . '->(set|get|is)(\w+)\s*\(/', $src, $calls, PREG_OFFSET_CAPTURE);
				foreach ($calls[2] as $idx => $cap) {
					$attr = lcfirst($cap[0]);
					$checked++;
					if (!in_array($attr, $entities[$entity], true)) {
						$line = substr_count(substr($src, 0, $cap[1]), "\n") + 1;
						$violations[] = sprintf('%s:%d $%s->%s%s() — %s has no such field',
							str_replace(self::$lib . '/', '', (string)$file), $line,
							$var, $calls[1][$idx][0], $cap[0], $entity);
					}
				}
			}
		}
		self::assertGreaterThan(100, $checked, 'scan precondition: enough attribute accesses analyzed');
		self::assertSame([], $violations, "entity field drift detected:\n" . implode("\n", $violations));
	}
}
