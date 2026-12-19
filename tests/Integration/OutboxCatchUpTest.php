<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\Tests\Integration;

use OCA\SurveyCheck\AppInfo\Application;
use OCA\SurveyCheck\Service\OutboxService;
use OCP\IDBConnection;
use PHPUnit\Framework\TestCase;

/**
 * US-064 AC-2 / edge 41: a send window missed while the job was down is
 * reconciled on the next run (claim is "due and overdue", never "exactly
 * now"), and a future row is never sent early.
 */
final class OutboxCatchUpTest extends TestCase
{
	private IDBConnection $db;
	private \Psr\Container\ContainerInterface $container;

	protected function setUp(): void
	{
		if (!class_exists(\OC::class) || \OC::$server === null) {
			self::markTestSkipped('Requires the Nextcloud database.');
		}
		$this->container = (new Application())->getContainer();
		$this->db = $this->container->get(IDBConnection::class);
		$this->db->beginTransaction();
	}

	protected function tearDown(): void
	{
		if (isset($this->db)) {
			$this->db->rollBack();
		}
	}

	public function testMissedSendWindowIsClaimedOnTheNextRunAndFutureRowsWait(): void
	{
		$outbox = $this->container->get(OutboxService::class);
		$missed = $outbox->enqueue(OutboxService::KIND_NOTIFY, 'ops@example.invalid', [
			'survey_id' => 0, 'subject' => 'missed window', 'body' => 'catch up',
		], 'catchup-missed:' . bin2hex(random_bytes(8)),
			new \DateTime('-2 hours', new \DateTimeZone('UTC')));
		$future = $outbox->enqueue(OutboxService::KIND_NOTIFY, 'ops@example.invalid', [
			'survey_id' => 0, 'subject' => 'future window', 'body' => 'wait',
		], 'catchup-future:' . bin2hex(random_bytes(8)),
			new \DateTime('+2 hours', new \DateTimeZone('UTC')));
		self::assertNotNull($missed);
		self::assertNotNull($future);

		$claimed = array_map(
			static fn($row): int => (int)$row->getId(),
			$outbox->claimDue(500));
		self::assertContains($missed, $claimed, 'an overdue row must be claimed on the next run');
		self::assertNotContains($future, $claimed, 'a future row must never be sent early');
	}
}
