<?php

declare(strict_types=1);

/**
 * Minimal host-run stand-ins for Nextcloud's template escaping helpers.
 * Integration runs inside Nextcloud use the real functions because they are
 * already loaded; these exist only so template contract tests can also run
 * against the host OCP stub runtime.
 */

if (!function_exists('p')) {
	function p(mixed $value): void
	{
		echo htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
	}
}

if (!function_exists('print_unescaped')) {
	function print_unescaped(mixed $value): void
	{
		echo (string)$value;
	}
}
