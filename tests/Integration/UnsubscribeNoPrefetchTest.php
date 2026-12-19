<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\Tests\Integration;

use OCA\SurveyCheck\AppInfo\Application;
use OCA\SurveyCheck\Controller\PublicController;
use OCA\SurveyCheck\Db\Invitation;
use OCA\SurveyCheck\Db\InvitationMapper;
use OCA\SurveyCheck\Service\OptOutService;
use OCA\SurveyCheck\Service\TokenService;
use OCP\IDBConnection;
use PHPUnit\Framework\TestCase;

/**
 * Momos finding F2: /u/{token} must not unsubscribe on GET. Mail scanners
 * fetch every URL in a message; only the POST may write.
 *
 * DB ground truth, not page text: the GET response is uniform for valid and
 * invalid tokens by design, so only the opt-out row proves the side effect.
 */
final class UnsubscribeNoPrefetchTest extends TestCase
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

	public function testGetNeverSuppressesAndPostDoes(): void
	{
		$tokens = $this->container->get(TokenService::class);
		$raw = $tokens->generate();
		$email = 'prefetch-' . bin2hex(random_bytes(4)) . '@example.invalid';
		$inv = new Invitation();
		$inv->setSurveyId(1);
		$inv->setEmail($email);
		$inv->setEmailNorm($email);
		$inv->setTokenHash($tokens->hash($raw));
		$inv->setStatus('sent');
		$inv->setWave('full');
		$inv->setRemindedCount(0);
		$inv->setCreatedBy('surveycheck-test');
		$inv->setCreatedAt(new \DateTime());
		$this->container->get(InvitationMapper::class)->insert($inv);

		$optOut = $this->container->get(OptOutService::class);
		self::assertFalse($optOut->isSuppressed($email), 'precondition: not suppressed');

		// 1. A scanner (or preview) fetches the link: GET must be inert.
		$controller = $this->container->get(PublicController::class);
		$controller->unsubscribe($raw);
		self::assertFalse($optOut->isSuppressed($email),
			'a GET must never opt anyone out (mail scanners fetch every link)');

		// 2. The human confirms: POST is the only writer.
		$controller->confirmUnsubscribe($raw);
		self::assertTrue($optOut->isSuppressed($email), 'the confirmed POST records the opt-out');

		// 3. Uniform page for a forged token: never an oracle, never an error.
		$controller->unsubscribe(hash('sha256', random_bytes(16)));
		$controller->confirmUnsubscribe(hash('sha256', random_bytes(16)));
		self::assertTrue($optOut->isSuppressed($email), 'forged tokens change nothing');
	}
}
