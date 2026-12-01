<?php

declare(strict_types=1);

namespace OCA\SurveyCheck\Tests\Unit\Service;

use OCA\SurveyCheck\Db\VoteCode;
use OCA\SurveyCheck\Db\VoteCodeMapper;
use OCA\SurveyCheck\Exception\DomainException;
use OCA\SurveyCheck\Service\RateLimitService;
use OCA\SurveyCheck\Service\TokenService;
use OCA\SurveyCheck\Service\VotingCodeService;
use PHPUnit\Framework\TestCase;

final class VotingCodeServiceTest extends TestCase
{
	private function code(int $surveyId, string $status): VoteCode
	{
		$c = new VoteCode();
		$c->setSurveyId($surveyId);
		$c->setCodeHash('h');
		$c->setStatus($status);
		return $c;
	}

	private function service(?VoteCode $found, ?TokenService $tokens = null, ?VoteCodeMapper $mapper = null): VotingCodeService
	{
		$tokens ??= $this->createMock(TokenService::class);
		if ($mapper === null) {
			$mapper = $this->createMock(VoteCodeMapper::class);
			$mapper->method('findByCodeHash')->willReturn($found);
		}
		return new VotingCodeService($mapper, $tokens, $this->createMock(RateLimitService::class));
	}

	public function testUnknownCodeGetsTheUniformRejection(): void
	{
		$this->expectException(DomainException::class);
		$this->expectExceptionMessage(VotingCodeService::UNIFORM_MSG);
		$this->service(null)->resolveForEntry(1, 'RAW', '10.0.0.1');
	}

	public function testWrongSurveyGetsTheUniformRejection(): void
	{
		$this->expectException(DomainException::class);
		$this->service($this->code(2, 'unused'))->resolveForEntry(1, 'RAW', '10.0.0.1');
	}

	public function testUsedCodeIsRejectedWithoutAllowChange(): void
	{
		$this->expectException(DomainException::class);
		$this->service($this->code(1, 'used'))->resolveForEntry(1, 'RAW', '10.0.0.1');
	}

	public function testUsedCodeIsAcceptedWithAllowChange(): void
	{
		$code = $this->service($this->code(1, 'used'))
			->resolveForEntry(1, 'RAW', '10.0.0.1', true);
		self::assertSame(1, $code->getSurveyId());
	}

	public function testRevokedAndPendingCodesAreRejected(): void
	{
		foreach (['revoked', 'pending', 'burned'] as $status) {
			try {
				$this->service($this->code(1, $status))->resolveForEntry(1, 'RAW', '10.0.0.1');
				self::fail($status . ' accepted');
			} catch (DomainException $e) {
				self::assertSame('code_invalid', $e->errorCode);
			}
		}
	}

	public function testMintBatchReturnsUniqueRawCodesAndNeverStoresThem(): void
	{
		$tokens = $this->createMock(TokenService::class);
		$i = 0;
		$tokens->method('generateVotingCode')->willReturnCallback(
			static function () use (&$i): string { return 'RAW-' . $i++; });
		$tokens->method('hashVotingCode')->willReturnCallback(
			static fn(string $raw): string => 'hash-' . $raw);
		$inserted = [];
		$mapper = $this->createMock(VoteCodeMapper::class);
		$mapper->method('findByCodeHash')->willReturn(null);
		$mapper->expects($this->exactly(3))->method('insert')
			->willReturnCallback(static function (VoteCode $row) use (&$inserted): VoteCode {
				$inserted[] = $row;
				return $row;
			});
		$codes = $this->service(null, $tokens, $mapper)->mintBatch(9, 3);
		self::assertSame(['RAW-0', 'RAW-1', 'RAW-2'], $codes);
		foreach ($inserted as $row) {
			self::assertSame(9, $row->getSurveyId());
			self::assertSame('unused', $row->getStatus());
			self::assertStringStartsWith('hash-RAW-', $row->getCodeHash());
		}
	}

	public function testMintBatchRetriesOnCollision(): void
	{
		$tokens = $this->createMock(TokenService::class);
		$tokens->method('generateVotingCode')->willReturnOnConsecutiveCalls('A', 'A', 'B');
		$tokens->method('hashVotingCode')->willReturnCallback(
			static fn(string $raw): string => 'h-' . $raw);
		$mapper = $this->createMock(VoteCodeMapper::class);
		$mapper->method('findByCodeHash')->willReturn(null);
		$mapper->method('insert')->willReturnArgument(0);
		$codes = $this->service(null, $tokens, $mapper)->mintBatch(1, 2);
		self::assertSame(['A', 'B'], $codes);
	}

	public function testBurnReportsExactlyOneClaim(): void
	{
		$mapper = $this->createMock(VoteCodeMapper::class);
		$mapper->method('claimUsed')->willReturn(0);
		self::assertFalse($this->service(null, null, $mapper)->burn(5));
	}

	public function testRateLimitRunsBeforeLookup(): void
	{
		$rate = $this->createMock(RateLimitService::class);
		$rate->expects($this->once())->method('check')
			->with('10.9.9.9', RateLimitService::KIND_CODE)
			->willThrowException(new DomainException('rate_limited', 'slow down', 429));
		$mapper = $this->createMock(VoteCodeMapper::class);
		$mapper->expects($this->never())->method('findByCodeHash');
		$svc = new VotingCodeService($mapper, $this->createMock(TokenService::class), $rate);
		$this->expectException(DomainException::class);
		$this->expectExceptionMessage('slow down');
		$svc->resolveForEntry(1, 'RAW', '10.9.9.9');
	}
}
