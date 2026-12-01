<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\Service;

use OCA\SurveyCheck\Db\QuestionMapper;
use OCA\SurveyCheck\Db\SurveyMapper;
use OCA\SurveyCheck\Db\SvcOptionMapper;

/**
 * Invitation/reminder mail renderer (spec §10.9, US-030/068/069/074).
 *
 * The outbox stores structural payload data only; rendering happens at
 * send time so theme/question edits and remediation fixes apply to queued
 * mail. All user-controlled text is escaped; HTML uses inline colors from
 * the validated theme token set and remains readable when images are
 * blocked (no remote images are emitted at all).
 */
class MailComposerService
{
	public function __construct(
		private readonly SurveyMapper $surveys,
		private readonly QuestionMapper $questions,
		private readonly SvcOptionMapper $options,
		private readonly ThemeService $themes,
		private readonly ConfigService $config,
	) {
	}

	/**
	 * Compose a plaintext + HTML pair for an outbox payload. Non-mail
	 * payloads with an explicit body keep that body but still receive the
	 * themed HTML shell and footer.
	 *
	 * @param array<string,mixed> $payload
	 * @return array{body:string,html:string}
	 */
	public function compose(string $kind, array $payload, string $recipient): array
	{
		$survey = isset($payload['survey_id']) ? $this->surveys->find((int)$payload['survey_id']) : null;
		$title = $survey !== null ? (string)$survey->getTitle() : 'SurveyCheck';
		$org = trim($this->config->get('org_name'));
		$link = trim((string)($payload['link'] ?? ''));
		$unsubscribe = trim((string)($payload['unsubscribe'] ?? ''));
		if ($unsubscribe === '' && $link !== '') {
			$unsubscribe = $this->unsubscribeFromInviteLink($link);
		}

		$isReminder = $kind === OutboxService::KIND_REMINDER;
		$customBody = trim((string)($payload['body'] ?? ''));
		if ($customBody !== '') {
			$textBody = $customBody;
		} elseif ($link !== '') {
			$textBody = ($isReminder ? 'Reminder: ' : 'Invitation: ') . $title . "\n\n";
			if ($org !== '') {
				$textBody .= $org . " invites you to take part in this survey.\n\n";
			} else {
				$textBody .= "You are invited to take part in this survey.\n\n";
			}
			$textBody .= "Open your personal survey link:\n" . $link . "\n\n";
			$textBody .= "This link is personal and single-use. Forwarding it can let someone else answer in your place.\n";
		} else {
			$textBody = $title;
		}

		$tapLinks = [];
		if (in_array($kind, [OutboxService::KIND_INVITE, OutboxService::KIND_REMINDER], true)
			&& $link !== '' && $survey !== null) {
			$tapLinks = $this->oneTapLinks($link, (int)$survey->getId());
			if ($tapLinks !== []) {
				$textBody .= "\nQuick choices (opens a pre-filled ballot for review):\n";
				foreach ($tapLinks as $tap) {
					$textBody .= '- ' . $tap['label'] . ': ' . $tap['url'] . "\n";
				}
			}
		}
		if ($unsubscribe !== '') {
			$textBody .= "\nIf you do not want to receive survey mail from this instance, unsubscribe here:\n"
				. $unsubscribe . "\n";
		}

		$theme = $this->themes->resolve($survey);
		$html = $this->htmlShell($title, $textBody, $link, $tapLinks, $unsubscribe, $theme['tokens'], $org);
		return ['body' => $textBody, 'html' => $html];
	}

	private function unsubscribeFromInviteLink(string $link): string
	{
		$parts = parse_url($link);
		if (!is_array($parts)) {
			return '';
		}
		$path = (string)($parts['path'] ?? '');
		if (!preg_match('#^(.*)/i/([A-Za-z0-9_-]+)$#', $path, $m)) {
			return '';
		}
		$base = ($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? '');
		if (isset($parts['port'])) {
			$base .= ':' . (int)$parts['port'];
		}
		return $base . $m[1] . '/u/' . $m[2];
	}

	/**
	 * Per-option links for simple choice ballots. They intentionally open a
	 * pre-filled ballot instead of casting a vote in GET: mail scanners
	 * follow links, so a vote-changing GET would be unsafe and dishonest.
	 *
	 * @return list<array{label:string,url:string}>
	 */
	private function oneTapLinks(string $inviteLink, int $surveyId): array
	{
		if (!preg_match('#^(.*)/i/([A-Za-z0-9_-]+)$#', parse_url($inviteLink, PHP_URL_PATH) ?: '', $m)) {
			return [];
		}
		$token = $m[2];
		$prefix = substr($inviteLink, 0, strlen($inviteLink) - strlen('/i/' . $token));
		foreach ($this->questions->listForSurvey($surveyId) as $question) {
			$type = $question->getType();
			if ($type !== 'single' && $type !== 'suggest_choice') {
				continue;
			}
			$out = [];
			if ($type === 'single') {
				$payload = json_decode((string)$question->getPayloadJson(), true) ?: [];
				foreach ((array)($payload['options'] ?? []) as $opt) {
					$id = (string)($opt['id'] ?? '');
					$label = trim((string)($opt['text'] ?? ''));
					if ($id !== '' && $label !== '') {
						$out[] = ['label' => $label, 'url' => $prefix . '/v/' . rawurlencode($token) . '/' . rawurlencode($id)];
					}
				}
			} else {
				foreach ($this->options->listApproved((int)$question->getId()) as $opt) {
					$label = trim((string)$opt->getText());
					if ($label !== '') {
						$out[] = ['label' => $label, 'url' => $prefix . '/v/' . rawurlencode($token) . '/' . (int)$opt->getId()];
					}
				}
			}
			return array_slice($out, 0, 8);
		}
		return [];
	}

	/**
	 * @param list<array{label:string,url:string}> $tapLinks
	 * @param array<string,string> $tokens
	 */
	private function htmlShell(
		string $title,
		string $textBody,
		string $link,
		array $tapLinks,
		string $unsubscribe,
		array $tokens,
		string $org,
	): string {
		$color = static fn(string $key, string $fallback): string =>
			preg_match('/^#[0-9a-fA-F]{6}$/', (string)($tokens[$key] ?? ''))
				? (string)$tokens[$key] : $fallback;
		$bg = $color('bg', '#f5f7fa');
		$surface = $color('surface', '#ffffff');
		$text = $color('text', '#1f2937');
		$muted = $color('muted', '#57606a');
		$primary = $color('primary', '#00679e');
		$onPrimary = $color('on_primary', '#ffffff');
		$border = $color('border', '#d0d7de');
		$e = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

		$paragraphs = '';
		foreach (preg_split("/\n{2,}/", trim($textBody)) ?: [] as $para) {
			// The plaintext body already contains machine-generated quick-choice
			// lines; the HTML renders those as buttons below, so omit that block.
			if (str_starts_with($para, 'Quick choices')) {
				continue;
			}
			$paragraphs .= '<p style="margin:0 0 16px;line-height:1.55;color:' . $text . '">'
				. nl2br($e($para), false) . '</p>';
		}
		$buttons = '';
		if ($link !== '') {
			$buttons .= '<p style="margin:24px 0"><a href="' . $e($link) . '" style="display:inline-block;background:' . $primary
				. ';color:' . $onPrimary . ';text-decoration:none;font-weight:600;padding:13px 20px;border-radius:10px">Open survey</a></p>';
		}
		if ($tapLinks !== []) {
			$buttons .= '<div style="margin:20px 0 4px"><p style="margin:0 0 10px;font-weight:600;color:' . $text . '">Quick choices</p>';
			foreach ($tapLinks as $tap) {
				$buttons .= '<a href="' . $e($tap['url']) . '" style="display:inline-block;margin:0 8px 8px 0;border:1px solid ' . $border
					. ';color:' . $primary . ';background:' . $surface . ';text-decoration:none;padding:10px 14px;border-radius:999px">'
					. $e($tap['label']) . '</a>';
			}
			$buttons .= '<p style="margin:4px 0 0;font-size:13px;line-height:1.4;color:' . $muted . '">A quick choice opens a pre-filled ballot. Review it and press submit to cast your answer.</p></div>';
		}
		$orgLine = $org !== '' ? '<div style="margin-bottom:18px;font-size:13px;letter-spacing:.02em;color:' . $muted . '">' . $e($org) . '</div>' : '';
		$footer = '<p style="margin:24px 0 0;padding-top:16px;border-top:1px solid ' . $border . ';font-size:12px;line-height:1.5;color:' . $muted . '">'
			. 'Sent by SurveyCheck on your Nextcloud instance. Do not forward personal survey links.';
		if ($unsubscribe !== '') {
			$footer .= '<br><a href="' . $e($unsubscribe) . '" style="color:' . $primary . '">Unsubscribe from survey mail</a>';
		}
		$footer .= '</p>';

		return '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>'
			. $e($title) . '</title></head><body style="margin:0;padding:0;background:' . $bg . ';font-family:-apple-system,BlinkMacSystemFont,Segoe UI,sans-serif">'
			. '<div role="article" aria-label="' . $e($title) . '" style="max-width:640px;margin:0 auto;padding:28px 16px">'
			. '<div style="background:' . $surface . ';border:1px solid ' . $border . ';border-radius:14px;padding:28px;color:' . $text . '">'
			. $orgLine
			. '<h1 style="margin:0 0 18px;font-size:24px;line-height:1.25;color:' . $text . '">' . $e($title) . '</h1>'
			. $paragraphs . $buttons . $footer
			. '</div></div></body></html>';
	}
}
