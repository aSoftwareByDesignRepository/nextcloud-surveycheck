<?php

declare(strict_types=1);

namespace OCA\SurveyCheck\Tests\Unit\Service;

use OCA\SurveyCheck\Db\FormToken;
use OCA\SurveyCheck\Db\FormTokenMapper;
use OCA\SurveyCheck\Exception\DomainException;
use OCA\SurveyCheck\Service\FormTokenService;
use OCA\SurveyCheck\Service\RateLimitService;
use PHPUnit\Framework\TestCase;

final class FormTokenServiceTest extends TestCase
{
	private function token(array $over = []): FormToken
	{
		$t = new FormToken();
		$t->setToken($over['token'] ?? 'tok');
		$t->setKind($over['kind'] ?? FormTokenService::KIND_SUBMIT);
		$ref = $over['ref'] ?? null;
		$t->setRefHash($ref === null ? null : hash('sha256', 'svc-formref-v1|' . $ref));
		$t->setIssuedAt($over['issued'] ?? new \DateTime('now', new \DateTimeZone('UTC')));
		$t->setMinSubmitAt($over['min'] ?? new \DateTime('@' . (time() - 10)));
		$t->setUsed($over['used'] ?? 0);
		return $t;
	}

	private function service(?FormToken $found, ?FormTokenMapper $mapper = null): FormTokenService
	{
		if ($mapper === null) {
			$mapper = $this->createMock(FormTokenMapper::class);
			$mapper->method('findByToken')->willReturn($found);
			$mapper->method('claim')->willReturn(true);
		}
		$rate = $this->createMock(RateLimitService::class);
		$rate->method('bucketFor')->willReturn('b');
		return new FormTokenService($mapper, $rate);
	}

	private function expectUniform(): void
	{
		$this->expectException(DomainException::class);
		$this->expectExceptionMessage('expired or was already submitted');
	}

	public function testEmptyTokenIsRejected(): void
	{
		$this->expectUniform();
		$this->service(null)->consume('', FormTokenService::KIND_SUBMIT);
	}

	public function testUnknownTokenIsRejected(): void
	{
		$this->expectUniform();
		$this->service(null)->consume('x', FormTokenService::KIND_SUBMIT);
	}

	public function testWrongKindIsRejected(): void
	{
		$this->expectUniform();
		$this->service($this->token(['kind' => FormTokenService::KIND_SUGGEST]))
			->consume('tok', FormTokenService::KIND_SUBMIT);
	}

	public function testSubmittingBeforeMinDelayIsRejected(): void
	{
		$this->expectUniform();
		$this->service($this->token(['min' => new \DateTime('@' . (time() + 60))]))
			->consume('tok', FormTokenService::KIND_SUBMIT);
	}

	public function testExpiredTokenIsRejected(): void
	{
		$this->expectUniform();
		$this->service($this->token(['issued' => new \DateTime('@' . (time() - 7201))]))
			->consume('tok', FormTokenService::KIND_SUBMIT);
	}

	public function testTokenForAnotherCredentialIsRejected(): void
	{
		$this->expectUniform();
		$this->service($this->token(['ref' => 'other-ref']))
			->consume('tok', FormTokenService::KIND_SUBMIT, 'my-ref');
	}

	public function testClaimLossIsRejected(): void
	{
		$mapper = $this->createMock(FormTokenMapper::class);
		$mapper->method('findByToken')->willReturn($this->token());
		$mapper->method('claim')->willReturn(false);
		$this->expectUniform();
		$this->service(null, $mapper)->consume('tok', FormTokenService::KIND_SUBMIT);
	}

	public function testValidTokenIsConsumedExactlyOnce(): void
	{
		$mapper = $this->createMock(FormTokenMapper::class);
		$mapper->method('findByToken')->willReturn($this->token(['ref' => 'r1']));
		$mapper->expects($this->once())->method('claim')->with('tok')->willReturn(true);
		$this->service(null, $mapper)->consume('tok', FormTokenService::KIND_SUBMIT, 'r1');
	}

	public function testMintReturnsA64CharTokenBoundToKindAndRef(): void
	{
		$mapper = $this->createMock(FormTokenMapper::class);
		$mapper->expects($this->once())->method('insert')
			->willReturnCallback(static function (FormToken $t): FormToken {
				self::assertSame(hash('sha256', 'svc-formref-v1|r1'), $t->getRefHash());
				self::assertStringNotContainsString('r1|', (string)$t->getRefHash());
				return $t;
			});
		$tok = $this->service(null, $mapper)->mint(FormTokenService::KIND_SUGGEST, '10.0.0.1', 'r1');
		self::assertSame(64, strlen($tok));
	}

	public function testNonUniqueInsertErrorPropagates(): void
	{
		$mapper = $this->createMock(FormTokenMapper::class);
		$mapper->method('insert')->willThrowException(new \RuntimeException('disk full'));
		$this->expectException(\RuntimeException::class);
		$this->service(null, $mapper)->mint(FormTokenService::KIND_SUBMIT, '10.0.0.1');
	}
}
