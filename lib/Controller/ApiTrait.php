<?php

declare(strict_types=1);

namespace OCA\SurveyCheck\Controller;

use OCA\SurveyCheck\Exception\ValidationException;

/**
 * Request-boundary scalar coercion for API controllers (api-security §2).
 *
 * `(string)["x"]` → "Array" would store junk and `(int)["x"]` → 1 would
 * silently forge an id/revision match, so anything non-scalar is refused
 * through the app's exception taxonomy — the request had a wrong type,
 * it is a validation error on that field, uniformly.
 */
trait ApiTrait
{
	protected function strParam(string $name, string $default = ''): string
	{
		$raw = $this->request->getParam($name, null);
		if ($raw === null) {
			return $default;
		}
		if (!is_string($raw)) {
			throw ValidationException::field($name, 'invalid_type');
		}
		return $raw;
	}

	/**
	 * Strict integer param: `/^\d+$/` or reject — `(int)` silently
	 * truncates "2.9"/"2e3"/" 5" (api-security §7).
	 */
	protected function intParam(string $name, ?int $default = null): ?int
	{
		$raw = $this->request->getParam($name, null);
		if ($raw === null || $raw === '') {
			return $default;
		}
		if (!is_int($raw) && !(is_string($raw) && preg_match('/^\d+$/', $raw) === 1)) {
			throw ValidationException::field($name, 'invalid_int');
		}
		return (int)$raw;
	}

	/**
	 * Boolean param: form-encoded "false"/"0" are strings, not false
	 * (api-security §4) — explicit parse, never truthiness.
	 */
	protected function boolParam(string $name, bool $default = false): bool
	{
		$raw = $this->request->getParam($name, null);
		if ($raw === null) {
			return $default;
		}
		if (is_bool($raw)) {
			return $raw;
		}
		return in_array(strtolower((string)$raw), ['1', 'true', 'yes', 'on'], true);
	}
}
