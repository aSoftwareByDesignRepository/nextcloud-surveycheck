<?php

declare(strict_types=1);

namespace OCA\SurveyCheck\Tests\Unit\Trigger;

use OCA\SurveyCheck\Trigger\Resolver\TicketResolvedCsatResolver;
use OCP\App\IAppManager;
use PHPUnit\Framework\TestCase;

final class TicketResolvedCsatResolverTest extends TestCase
{
	private function resolver(bool $enabled): TicketResolvedCsatResolver
	{
		$apps = $this->createMock(IAppManager::class);
		$apps->method('isEnabledForAnyone')->with('ticketcheck')->willReturn($enabled);
		return new TicketResolvedCsatResolver($apps);
	}

	public function testAbsentTicketCheckResolvesEmptyAudience(): void
	{
		self::assertSame([], $this->resolver(false)->resolve([], [
			'customer_email' => 'customer@example.test',
		]));
	}

	public function testEnabledTicketCheckNormalizesCustomerEmail(): void
	{
		self::assertSame(['customer@example.test'], $this->resolver(true)->resolve([], [
			'customer_email' => '  Customer@Example.TEST ',
		]));
	}

	public function testInvalidOrMissingEmailResolvesEmptyAudience(): void
	{
		$resolver = $this->resolver(true);
		self::assertSame([], $resolver->resolve([], ['customer_email' => 'not-an-email']));
		self::assertSame([], $resolver->resolve([], []));
	}
}
