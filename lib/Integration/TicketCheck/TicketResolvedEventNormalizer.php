<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\Integration\TicketCheck;

use OCP\EventDispatcher\Event;

/**
 * Best-effort, dependency-free projection of TicketCheck's ticket-resolved
 * event into the trigger payload contract.
 *
 * TicketCheck owns the event class. SurveyCheck cannot type-hint it without
 * creating a hard app dependency, so this projector accepts the small set of
 * stable accessor/serialization shapes a typed OCP event can reasonably use
 * and discards everything outside the CSAT contract.
 */
final class TicketResolvedEventNormalizer
{
	/**
	 * @return array{event_id:string,payload:array<string,mixed>}|null
	 */
	public static function normalize(Event $event): ?array
	{
		try {
			$payloadBag = self::payloadBag($event);
			[$ticketBag, $ticketObject] = self::ticketBag($event, $payloadBag);

			$status = self::stringValue(self::field($payloadBag, $ticketBag, $ticketObject, $event,
				['status'], ['getStatus']));
			if ($status !== '' && !in_array(strtolower($status), ['done', 'resolved', 'closed'], true)) {
				return null;
			}

			$ticketId = self::intValue(self::firstPresent([
				$payloadBag['ticket_id'] ?? null,
				$payloadBag['ticketId'] ?? null,
				$ticketBag['id'] ?? null,
				$ticketBag['ticket_id'] ?? null,
				$ticketBag['ticketId'] ?? null,
				self::callGetter($event, 'getTicketId'),
				$ticketObject !== null ? self::callGetter($ticketObject, 'getId') : null,
			]));
			$ticketNumber = self::stringValue(self::field($payloadBag, $ticketBag, $ticketObject, $event,
				['ticket_number', 'ticketNumber', 'number'], ['getTicketNumber']));
			$correlation = $ticketId > 0 ? (string)$ticketId : $ticketNumber;
			if ($correlation === '') {
				return null; // without a ticket correlation key there is no honest write-back path
			}

			$resolvedAtRaw = self::field($payloadBag, $ticketBag, $ticketObject, $event,
				['resolved_at', 'resolvedAt', 'closed_at', 'closedAt'], ['getResolvedAt', 'getClosedAt']);
			$resolvedAt = self::dateTimeString($resolvedAtRaw);
			$eventId = self::stringValue(self::field($payloadBag, $ticketBag, $ticketObject, $event,
				['event_id', 'eventId', 'idempotency_key', 'idempotencyKey'], ['getEventId', 'getIdempotencyKey']));
			if ($eventId === '') {
				// Re-delivery must collapse even when the producer did not mint
				// a UUID. closed_at is part of the key so a reopened ticket that
				// is resolved again is a new business event, while retries of the
				// same resolution keep one key.
				$eventId = 'ticket-resolved:' . $correlation . ':'
					. ($resolvedAt !== '' ? hash('sha256', $resolvedAt) : 'current');
			}
			if (strlen($eventId) > 128) {
				$eventId = 'h:' . hash('sha256', $eventId);
			}

			$customerEmail = self::stringValue(self::field($payloadBag, $ticketBag, $ticketObject, $event,
				['customer_email', 'customerEmail', 'requester_email', 'requesterEmail'],
				['getCustomerEmail', 'getRequesterEmail']));
			$customerName = self::stringValue(self::field($payloadBag, $ticketBag, $ticketObject, $event,
				['customer_name', 'customerName', 'requester_name', 'requesterName'],
				['getCustomerName', 'getRequesterName']));
			$customerId = self::intValue(self::field($payloadBag, $ticketBag, $ticketObject, $event,
				['customer_id', 'customerId'], ['getCustomerId']));

			$payload = [];
			if ($ticketId > 0) {
				$payload['ticket_id'] = $ticketId;
			}
			if ($ticketNumber !== '') {
				$payload['ticket_number'] = mb_substr($ticketNumber, 0, 64);
			}
			if ($customerId > 0) {
				$payload['customer_id'] = $customerId;
			}
			if ($customerEmail !== '') {
				$payload['customer_email'] = mb_substr($customerEmail, 0, 255);
			}
			if ($customerName !== '') {
				$payload['customer_name'] = mb_substr($customerName, 0, 255);
			}
			if ($resolvedAt !== '') {
				$payload['resolved_at'] = $resolvedAt;
			}
			if ($status !== '') {
				$payload['status'] = strtolower($status);
			}

			return ['event_id' => $eventId, 'payload' => $payload];
		} catch (\Throwable) {
			// A malformed sibling event must never break ticket resolution.
			return null;
		}
	}

	/** @return array<string,mixed> */
	private static function payloadBag(object $event): array
	{
		$out = [];
		foreach (['getWebhookSerializable', 'getPayload', 'toArray', 'jsonSerialize'] as $method) {
			$value = self::callGetter($event, $method);
			if (is_array($value)) {
				$out = array_replace($out, $value);
			}
		}
		return $out;
	}

	/**
	 * @param array<string,mixed> $payloadBag
	 * @return array{0:array<string,mixed>,1:?object}
	 */
	private static function ticketBag(object $event, array $payloadBag): array
	{
		$ticket = self::callGetter($event, 'getTicket');
		if (!is_object($ticket) && !is_array($ticket) && isset($payloadBag['ticket'])) {
			$ticket = $payloadBag['ticket'];
		}
		if (is_array($ticket)) {
			return [$ticket, null];
		}
		if (!is_object($ticket)) {
			return [[], null];
		}
		foreach (['toArray', 'jsonSerialize'] as $method) {
			$value = self::callGetter($ticket, $method);
			if (is_array($value)) {
				return [$value, $ticket];
			}
		}
		return [[], $ticket];
	}

	/**
	 * @param array<string,mixed> $payloadBag
	 * @param array<string,mixed> $ticketBag
	 * @param list<string> $keys
	 * @param list<string> $getters
	 */
	private static function field(
		array $payloadBag,
		array $ticketBag,
		?object $ticketObject,
		object $event,
		array $keys,
		array $getters,
	): mixed {
		foreach ($keys as $key) {
			if (array_key_exists($key, $payloadBag)) {
				return $payloadBag[$key];
			}
			if (array_key_exists($key, $ticketBag)) {
				return $ticketBag[$key];
			}
		}
		foreach ($getters as $getter) {
			$value = self::callGetter($event, $getter);
			if ($value !== null) {
				return $value;
			}
			if ($ticketObject !== null) {
				$value = self::callGetter($ticketObject, $getter);
				if ($value !== null) {
					return $value;
				}
			}
		}
		return null;
	}

	private static function callGetter(object $object, string $method): mixed
	{
		if (!method_exists($object, $method)) {
			return null;
		}
		try {
			return $object->{$method}();
		} catch (\Throwable) {
			return null;
		}
	}

	/** @param list<mixed> $values */
	private static function firstPresent(array $values): mixed
	{
		foreach ($values as $value) {
			if ($value !== null && $value !== '') {
				return $value;
			}
		}
		return null;
	}

	private static function stringValue(mixed $value): string
	{
		if ($value instanceof \DateTimeInterface) {
			return $value->format('c');
		}
		if (!is_scalar($value)) {
			return '';
		}
		return trim((string)$value);
	}

	private static function intValue(mixed $value): int
	{
		if (is_int($value)) {
			return $value;
		}
		if (is_string($value) && preg_match('/^\d+$/', trim($value)) === 1) {
			return (int)trim($value);
		}
		return 0;
	}

	private static function dateTimeString(mixed $value): string
	{
		if ($value instanceof \DateTimeInterface) {
			return $value->format('c');
		}
		if (is_int($value) && $value > 0) {
			return (new \DateTimeImmutable('@' . $value))->format('c');
		}
		$string = self::stringValue($value);
		return mb_substr($string, 0, 64);
	}
}
