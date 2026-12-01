<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\Service;

/**
 * Text handling for author- and respondent-supplied content (spec §11.2).
 *
 * plainText: normalizer producing display-safe text when escaped (templates
 * always escape anyway — belt for suspenders).
 * suggestionText: stricter — plain text only, no markup surface at all
 * (NN-15), shorter cap.
 * markdownSubset: whitelisted mini-markdown for `info` questions only —
 * headings, bold, italic, lists, paragraphs. No links, no images, no raw
 * HTML (an `info` block is a display element, not a content surface).
 */
class SanitizeService
{
	public const MAX_TEXT = 200_000;
	public const MAX_TITLE = 255;
	public const MAX_SUGGESTION = 255;

	public function plainText(string $input, int $max = self::MAX_TEXT): string
	{
		$input = str_replace("\0", '', $input);
		$input = (string)preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F-\x9F]/u', '', $input);
		$input = (string)preg_replace('/[\x{202A}-\x{202E}\x{2066}-\x{2069}\x{200B}-\x{200F}\x{FEFF}]/u', '', $input);
		$input = str_replace("\r", "\n", str_replace("\r\n", "\n", $input));
		$input = (string)preg_replace('/\n{3,}/', "\n\n", $input);
		if (mb_strlen($input) > $max) {
			$input = mb_substr($input, 0, $max);
		}
		return trim($input);
	}

	/**
	 * Suggestion text (NN-15): plain text, single line-ish, capped. URLs are
	 * NOT stripped (respondents may legitimately paste one) but they are
	 * never rendered clickable — that happens in the template layer, which
	 * emits text nodes only.
	 */
	public function suggestionText(string $input, int $max = self::MAX_SUGGESTION): string
	{
		$input = $this->plainText($input, $max);
		// Collapse newlines — a suggestion is a label, not prose.
		$input = (string)preg_replace('/\s*\n\s*/', ' ', $input);
		return trim($input);
	}

	/**
	 * Title/short-label normalize for author fields (survey title, question
	 * titles, section names).
	 */
	public function title(string $input, int $max = self::MAX_TITLE): string
	{
		$input = $this->plainText($input, $max);
		return trim((string)preg_replace('/\s*\n\s*/', ' ', $input));
	}

	/**
	 * E-mail normalization for dedupe + opt-out hashing: case-folded, trimmed
	 * (§11.6 edge 68). Not a validator — validate separately.
	 */
	public function emailNorm(string $email): string
	{
		return mb_strtolower(trim($email));
	}

	public function validEmail(string $email): bool
	{
		return filter_var($email, FILTER_VALIDATE_EMAIL) !== false
			&& mb_strlen($email) <= 255;
	}

	/**
	 * CSV formula-injection neutralization (spec US-043, family CsvExporter
	 * contract): a leading = + - @ or tab forces the cell to text.
	 */
	public function csvCell(string $value): string
	{
		$first = mb_substr(ltrim($value), 0, 1);
		if (in_array($first, ['=', '+', '-', '@', "\t", "\r"], true)) {
			return "'" . $value;
		}
		return $value;
	}

	/**
	 * Whitelisted mini-markdown for `info` questions (§10.2): headings,
	 * bold/italic, lists, paragraphs. Everything else falls back to escaped
	 * text — no links, no images, no HTML pass-through ever.
	 */
	public function markdownSubset(string $markdown): string
	{
		$esc = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
		$inline = static function (string $s) use ($esc): string {
			$s = $esc($s);
			$s = (string)preg_replace('/\*\*([^*]+)\*\*/', '<strong>$1</strong>', $s);
			$s = (string)preg_replace('/\*([^*]+)\*/', '<em>$1</em>', $s);
			return $s;
		};
		$out = [];
		$inList = false;
		foreach (explode("\n", $this->plainText($markdown, 20_000)) as $line) {
			$trim = trim($line);
			if (preg_match('/^#{1,3}\s+(.+)$/', $trim, $m)) {
				if ($inList) { $out[] = '</ul>'; $inList = false; }
				$level = min(3, strlen($trim) - strlen(ltrim($trim, '#')));
				$out[] = '<h' . ($level + 2) . '>' . $inline($m[1]) . '</h' . ($level + 2) . '>';
			} elseif (preg_match('/^[-*]\s+(.+)$/', $trim, $m)) {
				if (!$inList) { $out[] = '<ul>'; $inList = true; }
				$out[] = '<li>' . $inline($m[1]) . '</li>';
			} else {
				if ($inList) { $out[] = '</ul>'; $inList = false; }
				$out[] = $trim === '' ? '' : '<p>' . $inline($trim) . '</p>';
			}
		}
		if ($inList) {
			$out[] = '</ul>';
		}
		return implode("\n", array_filter($out, static fn($l) => $l !== ''));
	}
}
