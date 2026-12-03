<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\Codec;

use OCA\SurveyCheck\Config\VendorPublicKey;

/**
 * SVC2 wire codec (Family B): `SVC2.<payload_b64url>.<signature_b64url>`.
 *
 * The payload is canonical JSON signed with the vendor Ed25519 seed by
 * sbdlicenseops. SurveyCheck only verifies with the embedded public key.
 * Canonical key order: v, product, customerId, issuedAt, validUntil,
 * authorManagerSeats. Dates do not block parsing; expiry is an
 * apply/gate decision so stored keys can be shown honestly.
 */
class Svc2ProductWireCodec
{
	public const FORMAT = 'SVC2';
	public const VERSION = 2;
	public const PRODUCT = 'surveycheck';

	public const ERROR_INVALID_FORMAT = 'invalid_format';
	public const ERROR_INVALID_SIGNATURE = 'invalid_signature';
	public const ERROR_INVALID_PAYLOAD = 'invalid_payload';
	public const ERROR_EXPIRED = 'expired';
	public const ERROR_NO_PRODUCTS = 'no_products';

	public static function normalizeWireKey(string $wireKey): string
	{
		return preg_replace('/\s+/u', '', $wireKey) ?? trim($wireKey);
	}

	/**
	 * @return array{payload: array<string,mixed>, payloadBytes: string, payloadB64: string, signatureB64: string}|null
	 */
	public static function parseAndVerify(string $wireKey): ?array
	{
		if (self::classifyError($wireKey) !== '') {
			return null;
		}
		$wireKey = self::normalizeWireKey($wireKey);
		$parts = explode('.', $wireKey);
		$payloadBytes = VendorPublicKey::base64urlDecode($parts[1]);
		if ($payloadBytes === false) {
			return null;
		}
		$payload = json_decode($payloadBytes, true);
		if (!is_array($payload)) {
			return null;
		}
		return [
			'payload' => $payload,
			'payloadBytes' => $payloadBytes,
			'payloadB64' => $parts[1],
			'signatureB64' => $parts[2],
		];
	}

	/**
	 * Backwards-compatible service-facing verifier.
	 *
	 * @return array{seats:int,validUntil:string,tier:string,customerId:string,payload:array<string,mixed>}|null
	 */
	public static function verify(string $wireKey): ?array
	{
		$parsed = self::parseAndVerify($wireKey);
		if ($parsed === null) {
			return null;
		}
		$payload = $parsed['payload'];
		return [
			'seats' => (int)$payload['authorManagerSeats'],
			'validUntil' => (string)$payload['validUntil'],
			'customerId' => (string)$payload['customerId'],
			'payload' => $payload,
		];
	}

	/** '' when fully valid, else invalid_format|invalid_signature|invalid_payload. */
	public static function classifyError(string $wireKey): string
	{
		$wireKey = self::normalizeWireKey($wireKey);
		$parts = explode('.', $wireKey);
		if (count($parts) !== 3 || $parts[0] !== self::FORMAT) {
			return self::ERROR_INVALID_FORMAT;
		}
		$payloadBytes = VendorPublicKey::base64urlDecode($parts[1]);
		$signature = VendorPublicKey::base64urlDecode($parts[2]);
		if ($payloadBytes === false || $signature === false || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES
			|| VendorPublicKey::base64urlEncode($payloadBytes) !== $parts[1]
			|| VendorPublicKey::base64urlEncode($signature) !== $parts[2]) {
			return self::ERROR_INVALID_FORMAT;
		}
		if (!sodium_crypto_sign_verify_detached($signature, $payloadBytes, VendorPublicKey::bytes())) {
			return self::ERROR_INVALID_SIGNATURE;
		}
		try {
			$payload = json_decode($payloadBytes, true, 16, JSON_THROW_ON_ERROR);
		} catch (\JsonException) {
			return self::ERROR_INVALID_PAYLOAD;
		}
		if (!is_array($payload) || !self::validatePayloadFields($payload)) {
			return self::ERROR_INVALID_PAYLOAD;
		}
		// Canonical-byte equality prevents reordered/duplicate-key JSON tricks.
		if (!hash_equals(self::canonicalJson($payload), $payloadBytes)) {
			return self::ERROR_INVALID_PAYLOAD;
		}
		return '';
	}

	public static function classifyApplyError(string $wireKey, ?\DateTimeImmutable $today = null): string
	{
		$error = self::classifyError($wireKey);
		if ($error !== '') {
			return $error;
		}
		$parsed = self::parseAndVerify($wireKey);
		if ($parsed === null) {
			return self::ERROR_INVALID_FORMAT;
		}
		if ((int)$parsed['payload']['authorManagerSeats'] < 1) {
			return self::ERROR_NO_PRODUCTS;
		}
		if (!self::isValidOn((string)$parsed['payload']['validUntil'], ($today ?? new \DateTimeImmutable('today'))->format('Y-m-d'))) {
			return self::ERROR_EXPIRED;
		}
		return '';
	}

	/** @param array<string,mixed> $payload */
	public static function validatePayloadFields(array $payload): bool
	{
		if (($payload['v'] ?? null) !== self::VERSION
			|| ($payload['product'] ?? null) !== self::PRODUCT) {
			return false;
		}
		$customerId = $payload['customerId'] ?? null;
		if (!is_string($customerId) || !preg_match('/^[a-z0-9-]{3,64}$/', $customerId)) {
			return false;
		}
		foreach (['issuedAt', 'validUntil'] as $field) {
			$value = $payload[$field] ?? null;
			if (!is_string($value) || !self::isValidYmd($value)) {
				return false;
			}
		}
		if ($payload['validUntil'] < $payload['issuedAt']) {
			return false;
		}
		$seats = $payload['authorManagerSeats'] ?? null;
		if (!is_int($seats) || $seats < 1 || $seats > 100000) {
			return false;
		}
		return true;
	}

	/** Gate-time validity: valid iff today ≤ validUntil (inclusive). */
	public static function isValidOn(string $validUntil, string $today): bool
	{
		return $today <= $validUntil;
	}

	/** @param array<string,mixed> $payload */
	public static function canonicalJson(array $payload): string
	{
		$ordered = [
			'v' => (int)$payload['v'],
			'product' => (string)$payload['product'],
			'customerId' => (string)$payload['customerId'],
			'issuedAt' => (string)$payload['issuedAt'],
			'validUntil' => (string)$payload['validUntil'],
			'authorManagerSeats' => (int)$payload['authorManagerSeats'],
		];
		$json = json_encode($ordered, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
		if ($json === false) {
			throw new \RuntimeException('SVC2 canonical JSON encode failed.');
		}
		return $json;
	}

	private static function isValidYmd(string $value): bool
	{
		if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m)) {
			return false;
		}
		return checkdate((int)$m[2], (int)$m[3], (int)$m[1]);
	}
}
