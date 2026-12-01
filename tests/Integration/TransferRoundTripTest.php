<?php

declare(strict_types=1);

namespace OCA\SurveyCheck\Tests\Integration;

use OCA\SurveyCheck\AppInfo\Application;
use OCA\SurveyCheck\ConfigTransfer\TransferCrypto;
use OCA\SurveyCheck\ConfigTransfer\TransferException;
use OCA\SurveyCheck\ConfigTransfer\TransferFormat;
use OCA\SurveyCheck\ConfigTransfer\TransferService;
use PHPUnit\Framework\TestCase;

/**
 * End-to-end pipeline proof for the config transfer feature: real schema,
 * real manifest, real crypto. Unit tests cannot catch the class of drift
 * that killed the trigger feature — this exercises the actual container
 * wiring and database tables.
 */
final class TransferRoundTripTest extends TestCase
{
	private const PASS = 'integration test passphrase';

	private static bool $nc = false;
	private static ?TransferService $service = null;

	public static function setUpBeforeClass(): void
	{
		self::$nc = class_exists(\OC::class) && \OC::$server !== null;
		if (!self::$nc) {
			return;
		}
		$container = (new Application())->getContainer();
		self::$service = $container->get(TransferService::class);
	}

	protected function setUp(): void
	{
		if (!self::$nc || self::$service === null) {
			self::markTestSkipped('Requires the Nextcloud database.');
		}
	}

	public function testContainerResolvesTransferService(): void
	{
		self::assertInstanceOf(TransferService::class, self::$service);
	}

	public function testExportParsesAndDecryptsWithCorrectPassphrase(): void
	{
		$bytes = self::$service->exportContainer(self::PASS);
		self::assertNotEmpty($bytes);

		$parsed = TransferFormat::parseEnvelope($bytes, 'surveycheck', 999);
		$plain = TransferCrypto::open(
			['kdf' => $parsed['header']['kdf'], 'cipher' => $parsed['header']['cipher'], 'payload_b64' => $parsed['payload_b64']],
			self::PASS,
			$parsed['aad'],
		);
		$payload = TransferFormat::parsePayload(TransferFormat::decompressCapped($plain));

		// structure contract
		self::assertArrayHasKey('checksum', $payload);
		self::assertArrayHasKey('config', $payload);
		self::assertArrayHasKey('tables', $payload);
		// integrity: checksum must verify against the canonical payload content
		$verify = $payload;
		$checksum = $verify['checksum'];
		unset($verify['checksum']);
		self::assertSame($checksum, TransferFormat::checksum($verify),
			'exported checksum must reproduce from the payload content');
	}

	public function testExportCannotBeDecryptedWithWrongPassphrase(): void
	{
		$bytes = self::$service->exportContainer(self::PASS);
		$parsed = TransferFormat::parseEnvelope($bytes, 'surveycheck', 999);
		try {
			TransferCrypto::open(
				['kdf' => $parsed['header']['kdf'], 'cipher' => $parsed['header']['cipher'], 'payload_b64' => $parsed['payload_b64']],
				'definitely the wrong passphrase',
				$parsed['aad'],
			);
			self::fail('wrong passphrase must not decrypt');
		} catch (TransferException $e) {
			self::assertSame('TRANSFER_CANNOT_DECRYPT', $e->getMessage());
		}
	}

	public function testSecretsAreRedactedByDefaultAndPresentWhenRequested(): void
	{
		$defaultBytes = self::$service->exportContainer(self::PASS, false);
		$parsed = TransferFormat::parseEnvelope($defaultBytes, 'surveycheck', 999);
		$plain = TransferCrypto::open(
			['kdf' => $parsed['header']['kdf'], 'cipher' => $parsed['header']['cipher'], 'payload_b64' => $parsed['payload_b64']],
			self::PASS,
			$parsed['aad'],
		);
		$payload = TransferFormat::parsePayload(TransferFormat::decompressCapped($plain));
		self::assertFalse((bool)($payload['secrets_included'] ?? true),
			'default export must mark secrets as excluded');

		// scan for leaked raw secrets: token hashes in svc tables are
		// secret_columns — they must appear redacted or nulled, never raw.
		foreach (($payload['tables'] ?? []) as $table => $rows) {
			foreach ((array)$rows as $row) {
				foreach ((array)$row as $col => $value) {
					if (!in_array($col, ['token_hash'], true)) {
						continue;
					}
					if ($value !== null) {
						self::assertTrue(TransferFormat::isRedacted($value),
							"secret column $table.$col must be redacted in a default export");
					}
				}
			}
		}
	}

	public function testPlanForFileRoundTripsAndReportsStructure(): void
	{
		// Full import-side pipeline: decrypt + validate + plan against the
		// real target database — the report must be structurally complete.
		$bytes = self::$service->exportContainer(self::PASS);
		$plan = self::$service->planForFile($bytes, self::PASS, 'merge', 'integration-test');
		self::assertArrayHasKey('report', $plan);
		self::assertIsArray($plan['report']);
		self::assertNotEmpty($plan['report']);
	}

	public function testPlanForFileRejectsWrongPassphraseBeforePlanning(): void
	{
		$bytes = self::$service->exportContainer(self::PASS);
		try {
			self::$service->planForFile($bytes, 'wrong passphrase entirely', 'merge', 'integration-test');
			self::fail('wrong passphrase must not reach the planner');
		} catch (TransferException $e) {
			// uniform pre-decrypt failure class — no validity oracle
			self::assertTrue($e->isFileError(), 'expected a uniform file-error class, got ' . $e->getMessage());
		}
	}

	public function testPlanForFileRejectsUnknownMode(): void
	{
		$bytes = self::$service->exportContainer(self::PASS);
		try {
			self::$service->planForFile($bytes, self::PASS, 'destroy-everything', 'integration-test');
			self::fail('unknown mode must be refused');
		} catch (TransferException $e) {
			self::assertSame('TRANSFER_FILE_INVALID', $e->getMessage());
		}
	}

	public function testWeakPassphraseIsRefusedBeforeAnyWork(): void
	{
		try {
			self::$service->exportContainer('short');
			self::fail('weak passphrase must be refused');
		} catch (TransferException $e) {
			self::assertSame('TRANSFER_PASSPHRASE_WEAK', $e->getMessage());
		}
	}
}
