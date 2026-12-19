<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\Service;

use OCA\SurveyCheck\Db\AnswerMapper;
use OCA\SurveyCheck\Db\QuestionMapper;
use OCA\SurveyCheck\Db\ResponseMapper;
use OCA\SurveyCheck\Db\Survey;
use OCA\SurveyCheck\Db\SvcOptionMapper;
use OCA\SurveyCheck\Exception\DomainException;

/**
 * Exports (spec US-043, MH-08): CSV (formula-injection-safe per family
 * contract), ODS, board-report PDF, QR poster.
 *
 * The n≥5 floor gates EVERY artifact: a sub-5 survey produces a report
 * that says "insufficient responses" — never a partial data leak (NN-02).
 * All exports are audit-logged (edge 14: identified-tier exports get an
 * actor row).
 */
class ExportService
{
	public function __construct(
		private readonly ResultsService $results,
		private readonly QuestionMapper $questions,
		private readonly ResponseMapper $responses,
		private readonly AnswerMapper $answers,
		private readonly SvcOptionMapper $options,
		private readonly QuestionTypeRegistry $types,
		private readonly CsvExportBuilder $csv,
		private readonly OdsBuilder $ods,
		private readonly QrSheetService $qr,
		private readonly AuditService $audit,
		private readonly ThemeService $themes,
	) {
	}

	/**
	 * CSV results export — aggregated only, formula-neutralized.
	 */
	public function resultsCsv(Survey $survey, string $actorUid): string
	{
		$this->audit->record('export.csv', $actorUid, (int)$survey->getId(), []);
		$data = $this->results->resultsFor($survey);
		if ($data['under_floor']) {
			return $this->csv::build(
				['Survey', 'Status'],
				[[$survey->getTitle(), 'Insufficient responses (n<' . QuestionTypeRegistry::AGGREGATION_FLOOR . ')']]);
		}
		$headers = ['Question', 'Type', 'Answer/Option', 'Count', 'Percent'];
		$rows = [];
		foreach ($this->questions->listForSurvey((int)$survey->getId()) as $q) {
			$agg = $data['per_question'][(int)$q->getId()] ?? null;
			if ($agg === null || ($agg['under_floor'] ?? false)) {
				$rows[] = [$q->getTitle(), $q->getType(), 'insufficient data', '', ''];
				continue;
			}
			foreach ($this->exportRows($q->getType(), $agg, $q->getPayloadJson()) as $r) {
				$rows[] = array_merge([$q->getTitle(), $q->getType()], $r);
			}
		}
		return $this->csv::build($headers, $rows, [
			['SurveyCheck results export'],
			['Survey', $survey->getTitle()],
			['Exported (UTC)', gmdate('Y-m-d H:i')],
			['Responses', $data['n'] === null ? '<5' : (string)$data['n']],
		]);
	}

	/**
	 * ODS workbook — summary + per-question sheets.
	 */
	public function resultsOds(Survey $survey, string $actorUid): string
	{
		$this->audit->record('export.ods', $actorUid, (int)$survey->getId(), []);
		$data = $this->results->resultsFor($survey);
		$sheets = [];
		$sheets[] = [
			'name' => 'Summary',
			'columns' => ['Metric', 'Value'],
			'rows' => [
				['Survey', $survey->getTitle()],
				['Responses', $data['n'] ?? '<5'],
				['Under floor (n<5)', $data['under_floor'] ? 'yes' : 'no'],
			],
		];
		foreach ($this->questions->listForSurvey((int)$survey->getId()) as $q) {
			$agg = $data['per_question'][(int)$q->getId()] ?? null;
			if ($agg === null || ($agg['under_floor'] ?? false)) {
				continue;
			}
			$sheets[] = [
				'name' => mb_substr('Q' . $q->getOrd() . ' ' . $q->getTitle(), 0, 28),
				'columns' => ['Option', 'Count', 'Percent'],
				'rows' => $this->exportRows($q->getType(), $agg, $q->getPayloadJson()),
			];
		}
		return $this->ods->build($sheets, 'SurveyCheck');
	}

	/**
	 * Board-report PDF (NH-18): branded summary + per-question bars +
	 * turnout funnel — theme tokens color the report.
	 */
	public function boardReportPdf(Survey $survey, string $actorUid): string
	{
		$this->audit->record('export.pdf', $actorUid, (int)$survey->getId(), []);
		return $this->renderBoardReport($survey);
	}

	/**
	 * Pure board-report render (no audit, no persistence) shared by the export
	 * and the read-only preview pipeline (US-072 AC-2). Theme tokens color the
	 * report (§10.9); the n≥5 floor still gates every figure.
	 */
	public function renderBoardReport(Survey $survey): string
	{
		$data = $this->results->resultsFor($survey);
		$lines = [];
		$lines[] = 'Survey: ' . $survey->getTitle();
		$lines[] = 'Responses: ' . ($data['n'] ?? '<5') . ($data['under_floor'] ? ' — below reporting floor (n<5)' : '');
		$t = $data['turnout'];
		$lines[] = sprintf('Participation: %s of %s (%s%%)',
			$t['answered'], $t['assigned'], $t['participation_pct'] ?? 'n/a');
		if ($t['quorum_met'] !== null) {
			$lines[] = 'Quorum: ' . ($t['quorum_met'] ? 'met' : 'not met');
		}
		foreach ($this->questions->listForSurvey((int)$survey->getId()) as $q) {
			$lines[] = '';
			$lines[] = 'Q' . ($q->getOrd() + 1) . ' — ' . $q->getTitle();
			$agg = $data['per_question'][(int)$q->getId()] ?? null;
			if ($agg === null || ($agg['under_floor'] ?? false)) {
				$lines[] = '   insufficient data (n<5)';
				continue;
			}
			foreach ($this->exportRows($q->getType(), $agg, $q->getPayloadJson()) as $r) {
				$lines[] = '   ' . implode('  ', array_map('strval', $r));
			}
		}
		return SimplePdfBuilder::fromLines('SurveyCheck board report', $lines,
			$this->themes->resolve($survey)['tokens']);
	}

	/**
	 * QR poster SVG for a share link (NH-19, US-066): real URL + app name,
	 * print-ready A4-ish viewBox. All text escaped — the URL is client input.
	 * The survey's theme colors the poster chrome (§10.9); the QR canvas
	 * itself stays light in every theme for scannability.
	 */
	public function qrPoster(string $url, string $instanceName = 'SurveyCheck', ?Survey $survey = null): string
	{
		$tokens = $survey !== null ? $this->themes->resolve($survey)['tokens'] : null;
		$t = static function (string $key, string $fallback) use ($tokens): string {
			$v = is_array($tokens) ? (string)($tokens[$key] ?? '') : '';
			return preg_match('/^#[0-9a-fA-F]{6}$/', $v) === 1 ? $v : $fallback;
		};
		$bg = $t('bg', '#ffffff');
		$text = $t('text', '#1a1a1a');
		$muted = $t('muted', '#555f6d');
		$accent = $t('primary', '#1a1a1a');
		$qr = $this->qr->svg($url);
		// reuse the QR lib's own coordinate space — nested <svg> scales it
		$vb = '0 0 100 100';
		if (preg_match('/viewBox="([^"]+)"/', $qr, $m)) {
			$vb = $m[1];
		}
		$qrInner = preg_replace('/^<\?xml[^>]*>\s*/', '', $qr);
		$qrInner = preg_replace('/^<svg[^>]*>/', '', $qrInner);
		$qrInner = str_replace('</svg>', '', (string)$qrInner);
		$e = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_XML1, 'UTF-8');
		return '<?xml version="1.0" encoding="UTF-8"?>'
			. '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 595 842" '
			. 'font-family="system-ui,-apple-system,sans-serif">'
			. '<rect width="595" height="842" fill="' . $e($bg) . '"/>'
			. '<rect width="595" height="10" fill="' . $e($accent) . '"/>'
			. '<text x="297" y="90" text-anchor="middle" font-size="34" font-weight="700" fill="' . $e($text) . '">'
			. $e($instanceName) . '</text>'
			. '<text x="297" y="124" text-anchor="middle" font-size="16" fill="' . $e($muted) . '">'
			. $e('Scan to open the survey') . '</text>'
			. '<svg x="97" y="160" width="400" height="400" viewBox="' . $e($vb) . '" preserveAspectRatio="xMidYMid meet">'
			// The QR canvas stays light in every theme: scannability is functional.
			. '<rect x="0" y="0" width="100%" height="100%" fill="#ffffff"/>'
			. $qrInner . '</svg>'
			. '<foreignObject x="47" y="600" width="500" height="60">'
			. '<p xmlns="http://www.w3.org/1999/xhtml" style="text-align:center;font-size:13px;color:' . $e($text) . ';word-break:break-all;margin:0">'
			. $e($url) . '</p></foreignObject>'
			. '<text x="297" y="800" text-anchor="middle" font-size="11" fill="' . $e($muted) . '">'
			. $e('Powered by SurveyCheck for Nextcloud') . '</text>'
			. '</svg>';
	}

	/**
	 * Render one question's aggregation into export rows [label,count,pct].
	 *
	 * @return list<list<string>>
	 */
	private function exportRows(string $type, array $agg, ?string $payloadJson): array
	{
		$payload = json_decode((string)$payloadJson, true) ?: [];
		$optionText = [];
		foreach (($payload['options'] ?? []) as $o) {
			$optionText[(string)$o['id']] = (string)$o['text'];
		}
		foreach (($agg['option_labels'] ?? []) as $id => $text) {
			$optionText[(string)$id] = (string)$text;
		}
		$rows = [];
		switch ($type) {
			case 'single':
			case 'multi':
			case 'suggest_choice':
				foreach (($agg['counts'] ?? []) as $id => $c) {
					$rows[] = [$optionText[$id] ?? $id, (string)$c, (string)($agg['pct'][$id] ?? '')];
				}
				foreach (($agg['others'] ?? []) as $other) {
					$rows[] = ['(other) ' . $other, '1', ''];
				}
				break;
			case 'rating':
			case 'nps':
				foreach (($agg['histogram'] ?? []) as $v => $c) {
					$rows[] = [(string)$v, (string)$c, ''];
				}
				if (isset($agg['mean'])) {
					$rows[] = ['mean', (string)$agg['mean'], ''];
				}
				if (isset($agg['nps'])) {
					$rows[] = ['NPS', (string)$agg['nps'], ''];
				}
				break;
			case 'likert':
				$rowTexts = array_column($payload['rows'] ?? [], 'text', 'id');
				foreach (($agg['matrix'] ?? []) as $rowId => $m) {
					foreach (($m['counts'] ?? []) as $scale => $c) {
						$rows[] = [($rowTexts[$rowId] ?? $rowId) . ' / ' . $scale, (string)$c, ''];
					}
					if ($m['mean'] !== null) {
						$rows[] = [($rowTexts[$rowId] ?? $rowId) . ' mean', (string)$m['mean'], ''];
					}
				}
				break;
			case 'text_short':
			case 'text_long':
				foreach (($agg['texts'] ?? []) as $text) {
					$rows[] = [$text, '', ''];
				}
				break;
			case 'date':
				foreach (($agg['histogram'] ?? []) as $d => $c) {
					$rows[] = [$d, (string)$c, ''];
				}
				break;
			case 'suggest_schedule':
				foreach (($agg['tally'] ?? []) as $optId => $states) {
					$rows[] = [
						$optionText[(string)$optId] ?? (string)$optId,
						'yes:' . ($states['yes'] ?? 0) . ' if-needed:' . ($states['ifneeded'] ?? 0) . ' no:' . ($states['no'] ?? 0),
						'score ' . ($agg['scores'][$optId] ?? 0),
					];
				}
				if (isset($agg['winner_option_id'])) {
					$rows[] = ['WINNER', (string)$agg['winner_option_id'], (string)$agg['winner_score']];
				}
				break;
			case 'consent':
				$rows[] = ['granted', (string)($agg['granted'] ?? 0), ''];
				break;
		}
		return $rows;
	}
}
