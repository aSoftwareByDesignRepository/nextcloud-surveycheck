<?php

declare(strict_types=1);

namespace OCA\SurveyCheck\Tests\Unit\Controller;

use OCA\SurveyCheck\Controller\SurveyApiController;
use OCA\SurveyCheck\Db\Invitation;
use OCA\SurveyCheck\Db\Survey;
use PHPUnit\Framework\TestCase;

/** NN-01: anonymous external invitations never expose per-person answer state. */
final class InvitationPrivacyTest extends TestCase
{
	/** @return array<string,mixed> */
	private function row(string $tier, string $status): array
	{
		$survey = new Survey();
		$survey->setTier($tier);
		$inv = new Invitation();
		$inv->setId(91);
		$inv->setEmail('external@example.org');
		$inv->setStatus($status);
		$inv->setWave('full');
		$inv->setAnsweredAt(new \DateTime('2026-12-01 10:00:00', new \DateTimeZone('UTC')));
		$method = new \ReflectionMethod(SurveyApiController::class, 'invitationRow');
		$method->setAccessible(true);
		return $method->invoke(null, $survey, $inv);
	}

	public function testAnonymousAnsweredAndDeclinedAreIndistinguishableFromSent(): void
	{
		foreach (['answered', 'declined'] as $status) {
			$row = $this->row('anonymous', $status);
			self::assertSame('sent', $row['status']);
			self::assertNull($row['answered_at']);
		}
	}

	public function testIdentifiedKeepsTheHonestDeliveryState(): void
	{
		$row = $this->row('identified', 'answered');
		self::assertSame('answered', $row['status']);
		self::assertNotNull($row['answered_at']);
	}
}
