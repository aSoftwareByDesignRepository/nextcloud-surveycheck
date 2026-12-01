<?php
declare(strict_types=1);

namespace OCA\SurveyCheck\Tests\Unit\ConfigTransfer;

use OCA\SurveyCheck\ConfigTransfer\TransferCrypto;
use OCA\SurveyCheck\ConfigTransfer\TransferException;
use OCA\SurveyCheck\ConfigTransfer\TransferFormat;
use PHPUnit\Framework\TestCase;

/**
 * Security-critical crypto/format core of the config transfer feature.
 * Every assertion is behavioral: wrong keys, tampering, or bombs must fail
 * closed with the documented uniform error classes.
 */
final class TransferCryptoFormatTest extends TestCase
{
	private const PASS = 'correct horse battery staple';

	protected function setUp(): void
	{
		if (!TransferCrypto::sodiumAvailable()) {
			self::markTestSkipped('sodium missing');
		}
	}

	private function errorCode(callable $fn): string
	{
		try {
			$fn();
		} catch (TransferException $e) {
			return $e->getMessage(); // TransferException carries the code as message
		}
		self::fail('expected TransferException');
	}

	// ---- passphrase policy ------------------------------------------------

	public function testWeakPassphraseIsRejected(): void
	{
		self::assertSame('TRANSFER_PASSPHRASE_WEAK',
			$this->errorCode(fn () => TransferCrypto::assertPassphraseStrength('short')));
	}

	public function testTwelveCharPassphrasePasses(): void
	{
		TransferCrypto::assertPassphraseStrength(str_repeat('x', 12));
		$this->addToAssertionCount(1);
	}

	// ---- seal/open round trip ---------------------------------------------

	public function testSealOpenRoundTrip(): void
	{
		$sealed = TransferCrypto::seal('payload-bytes', self::PASS, 'aad-1');
		self::assertSame('payload-bytes', TransferCrypto::open($sealed, self::PASS, 'aad-1'));
	}

	public function testWrongPassphraseCannotDecrypt(): void
	{
		$sealed = TransferCrypto::seal('payload', self::PASS, 'aad');
		self::assertSame('TRANSFER_CANNOT_DECRYPT',
			$this->errorCode(fn () => TransferCrypto::open($sealed, 'wrong horse battery staple', 'aad')));
	}

	public function testTamperedAadCannotDecrypt(): void
	{
		// AEAD bound metadata: swapping the AAD must fail exactly like a wrong key.
		$sealed = TransferCrypto::seal('payload', self::PASS, 'aad-original');
		self::assertSame('TRANSFER_CANNOT_DECRYPT',
			$this->errorCode(fn () => TransferCrypto::open($sealed, self::PASS, 'aad-tampered')));
	}

	public function testTamperedCiphertextCannotDecrypt(): void
	{
		$sealed = TransferCrypto::seal('payload', self::PASS, 'aad');
		$raw = base64_decode($sealed['payload_b64'], true);
		$raw[0] = $raw[0] === 'A' ? 'B' : 'A'; // flip one bit/char
		$sealed['payload_b64'] = base64_encode($raw);
		self::assertSame('TRANSFER_CANNOT_DECRYPT',
			$this->errorCode(fn () => TransferCrypto::open($sealed, self::PASS, 'aad')));
	}

	public function testTruncatedCiphertextCannotDecrypt(): void
	{
		$sealed = TransferCrypto::seal('payload', self::PASS, 'aad');
		$sealed['payload_b64'] = base64_encode(substr(base64_decode($sealed['payload_b64']), 0, 4));
		self::assertSame('TRANSFER_CANNOT_DECRYPT',
			$this->errorCode(fn () => TransferCrypto::open($sealed, self::PASS, 'aad')));
	}

	public function testOutOfRangeKdfParamsCannotDecrypt(): void
	{
		// A hostile file can claim absurd opslimit/memlimit to DoS the server;
		// range checks must fail closed before any KDF work.
		$sealed = TransferCrypto::seal('payload', self::PASS, 'aad');
		$sealed['kdf']['opslimit'] = 999999;
		self::assertSame('TRANSFER_CANNOT_DECRYPT',
			$this->errorCode(fn () => TransferCrypto::open($sealed, self::PASS, 'aad')));
	}

	// ---- server wrap round trip --------------------------------------------

	public function testServerWrapRoundTripAndWrongKeyFails(): void
	{
		$key = TransferCrypto::instanceWrapKey('instance-secret', 'surveycheck');
		$blob = TransferCrypto::serverWrap('pending-payload', $key);
		self::assertSame('pending-payload', TransferCrypto::serverUnwrap($blob, $key));
		$otherKey = TransferCrypto::instanceWrapKey('other-secret', 'surveycheck');
		// serverUnwrap deliberately collapses decryption failure into the
		// not-found class so the pending store leaks no validity oracle.
		self::assertSame('TRANSFER_PENDING_NOT_FOUND',
			$this->errorCode(fn () => TransferCrypto::serverUnwrap($blob, $otherKey)));
	}

	// ---- format helpers ----------------------------------------------------

	public function testCanonicalizeIsKeyOrderIndependent(): void
	{
		$a = TransferFormat::canonicalize(['x' => 1, 'y' => ['b' => 2, 'a' => 1]]);
		$b = TransferFormat::canonicalize(['y' => ['a' => 1, 'b' => 2], 'x' => 1]);
		self::assertSame($a, $b);
	}

	public function testChecksumChangesWhenPayloadChanges(): void
	{
		$base = TransferFormat::checksum(['a' => 1]);
		self::assertNotSame($base, TransferFormat::checksum(['a' => 2]));
		self::assertSame($base, TransferFormat::checksum(['a' => 1]));
	}

	public function testCompressDecompressRoundTrip(): void
	{
		$json = str_repeat('{"k": "value"}', 1000);
		self::assertSame($json, TransferFormat::decompressCapped(TransferFormat::compress($json)));
	}

	public function testDecompressionBombIsRefused(): void
	{
		// tiny deflate input that inflates far beyond the cap must be rejected,
		// not expanded into memory.
		$inner = str_repeat('A', 3 * 1024 * 1024);
		$deflated = TransferFormat::compress($inner);
		self::assertLessThan(200 * 1024, strlen($deflated), 'precondition: highly compressible');
		self::assertSame('TRANSFER_INNER_TOO_LARGE',
			$this->errorCode(fn () => TransferFormat::decompressCapped($deflated, 1024 * 1024)));
	}

	public function testParseEnvelopeRejectsNonJson(): void
	{
		self::assertSame('TRANSFER_FILE_INVALID',
			$this->errorCode(fn () => TransferFormat::parseEnvelope('not json at all', 'surveycheck', 2)));
	}

	public function testParseEnvelopeRejectsWrongApp(): void
	{
		$envelope = json_encode([
			'format' => TransferFormat::FORMAT,
			'app' => 'otherapp',
			'app_version' => '1.0.0',
			'schema_version' => 1,
			'exported_at' => '2026-01-01T00:00:00Z',
			'kdf' => [], 'cipher' => [], 'payload_b64' => 'eA==',
		]);
		self::assertSame('TRANSFER_FILE_WRONG_APP',
			$this->errorCode(fn () => TransferFormat::parseEnvelope($envelope, 'surveycheck', 2)));
	}

	public function testParseEnvelopeRejectsNewerSchemaBeforeDecrypt(): void
	{
		$envelope = json_encode([
			'format' => TransferFormat::FORMAT,
			'app' => 'surveycheck',
			'app_version' => '1.0.0',
			'schema_version' => 99,
			'exported_at' => '2026-01-01T00:00:00Z',
			'kdf' => [], 'cipher' => [], 'payload_b64' => 'eA==',
		]);
		self::assertSame('TRANSFER_NEWER_VERSION',
			$this->errorCode(fn () => TransferFormat::parseEnvelope($envelope, 'surveycheck', 2)));
	}

	public function testParseEnvelopeRejectsUnknownFields(): void
	{
		$envelope = json_encode([
			'format' => TransferFormat::FORMAT,
			'app' => 'surveycheck',
			'app_version' => '1.0.0',
			'schema_version' => 1,
			'exported_at' => '2026-01-01T00:00:00Z',
			'kdf' => [], 'cipher' => [], 'payload_b64' => 'eA==',
			'smuggled' => true,
		]);
		self::assertSame('TRANSFER_FILE_INVALID',
			$this->errorCode(fn () => TransferFormat::parseEnvelope($envelope, 'surveycheck', 2)));
	}

	public function testIsRedactedMarker(): void
	{
		self::assertTrue(TransferFormat::isRedacted(TransferFormat::REDACTED_MARKER));
		self::assertFalse(TransferFormat::isRedacted(['__redacted__' => false]));
		self::assertFalse(TransferFormat::isRedacted('string'));
	}
}
