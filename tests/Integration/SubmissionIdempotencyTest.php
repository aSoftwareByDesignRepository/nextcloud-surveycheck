<?php

declare(strict_types=1);

namespace OCA\SurveyCheck\Tests\Integration;

use OCA\SurveyCheck\Db\IdemKeyMapper;
use OCA\SurveyCheck\Service\IdempotencyService;
use OCA\SurveyCheck\Support\UniqueConflict;
use OCP\IDBConnection;
use PHPUnit\Framework\TestCase;

final class SubmissionIdempotencyTest extends TestCase
{
	public function testUS034DuplicateReceiptInsertAbortsTheTransaction(): void
	{
		if (!class_exists(\OC::class) || \OC::$server === null) {
			self::markTestSkipped('Requires the Nextcloud database.');
		}
		$db = \OC::$server->get(IDBConnection::class);
		$service = new IdempotencyService(new IdemKeyMapper($db));
		$key = hash('sha256', random_bytes(32));
		$db->beginTransaction();
		try {
			$service->store($key, 'submit', 31);
			self::assertSame(31, $service->lookup($key));
			try {
				$service->store($key, 'submit', 32);
				self::fail('A competing receipt must raise a uniqueness conflict.');
			} catch (\Throwable $error) {
				self::assertTrue(UniqueConflict::isUniqueConstraintViolation($error), $error->getMessage());
			}
		} finally {
			$db->rollBack();
		}
		self::assertNull($service->lookup($key));
	}
}
