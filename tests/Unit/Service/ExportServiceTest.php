<?php

declare(strict_types=1);

namespace OCA\SurveyCheck\Tests\Unit\Service;

use OCA\SurveyCheck\Db\AnswerMapper;
use OCA\SurveyCheck\Db\Question;
use OCA\SurveyCheck\Db\QuestionMapper;
use OCA\SurveyCheck\Db\ResponseMapper;
use OCA\SurveyCheck\Db\Survey;
use OCA\SurveyCheck\Db\SvcOptionMapper;
use OCA\SurveyCheck\Service\AuditService;
use OCA\SurveyCheck\Service\CsvExportBuilder;
use OCA\SurveyCheck\Service\ExportService;
use OCA\SurveyCheck\Service\OdsBuilder;
use OCA\SurveyCheck\Service\QrSheetService;
use OCA\SurveyCheck\Service\QuestionTypeRegistry;
use OCA\SurveyCheck\Service\ResultsService;
use OCA\SurveyCheck\Service\SanitizeService;
use OCA\SurveyCheck\Service\ThemeService;
use PHPUnit\Framework\TestCase;

final class ExportServiceTest extends TestCase
{
	private const NIGHT = [
		'bg' => '#0b1220', 'surface' => '#131c30', 'text' => '#f4f7fb',
		'muted' => '#b8c4d6', 'primary' => '#7ab3ff', 'on_primary' => '#0b1220',
		'border' => '#2a3a57', 'accent' => '#7ab3ff', 'danger' => '#ff8a8a',
		'danger_text' => '#0b1220', 'radius' => '10px', 'font' => 'system',
	];

	private function service(?ResultsService $results = null,
		?QuestionMapper $questions = null,
		?ThemeService $themes = null,
		?AuditService $audit = null): ExportService
	{
		if ($themes === null) {
			$themes = $this->createMock(ThemeService::class);
			$themes->method('resolve')->willReturn(['source' => 'preset:night', 'tokens' => self::NIGHT]);
		}
		return new ExportService(
			$results ?? $this->createMock(ResultsService::class),
			$questions ?? $this->createMock(QuestionMapper::class),
			$this->createMock(ResponseMapper::class),
			$this->createMock(AnswerMapper::class),
			$this->createMock(SvcOptionMapper::class),
			new QuestionTypeRegistry(new SanitizeService()),
			new CsvExportBuilder(new SanitizeService()),
			new OdsBuilder(new SanitizeService()),
			new QrSheetService(),
			$audit ?? $this->createMock(AuditService::class),
			$themes);
	}

	public function testQrPosterEscapesClientSuppliedUrlAndName(): void
	{
		$svg = $this->service()->qrPoster('https://x/"<script>alert(1)</script>', 'Org <b>');
		self::assertStringNotContainsString('<script>', $svg);
		self::assertStringNotContainsString('<b>', $svg);
		self::assertStringContainsString('&lt;script&gt;', $svg);
		self::assertStringStartsWith('<?xml', $svg);
	}

	public function testQrPosterEmbedsTheRealUrlOnce(): void
	{
		$svg = $this->service()->qrPoster('https://example/s/abc', 'X');
		self::assertStringContainsString('https://example/s/abc', $svg);
		self::assertStringContainsString('<svg xmlns=', $svg);
	}

	public function testQrPosterUsesTheSurveyThemeButKeepsTheQrCanvasLight(): void
	{
		$s = new Survey();
		$s->setId(7);
		$svg = $this->service()->qrPoster('https://example/s/abc', 'X', $s);
		self::assertStringContainsString('fill="#0b1220"', $svg, 'theme background');
		self::assertStringContainsString('fill="#f4f7fb"', $svg, 'theme text');
		self::assertStringContainsString('fill="#ffffff"', $svg, 'QR canvas stays light');
	}

	public function testBoardReportRendersWithTheSurveyTheme(): void
	{
		$results = $this->createMock(ResultsService::class);
		$results->method('resultsFor')->willReturn([
			'under_floor' => true, 'n' => null, 'per_question' => [], 'questions' => [],
			'turnout' => ['answered' => 0, 'assigned' => 0, 'participation_pct' => null, 'quorum_met' => null],
		]);
		$questions = $this->createMock(QuestionMapper::class);
		$questions->method('listForSurvey')->willReturn([]);
		$s = new Survey();
		$s->setId(1);
		$s->setTitle('Pulse');
		$pdf = $this->service($results, $questions)->renderBoardReport($s);
		self::assertStringStartsWith('%PDF-', $pdf);
		self::assertStringContainsString('0.957 0.969 0.984 rg', $pdf); // text #f4f7fb
	}

	public function testPreviewReportRenderWritesNoAuditRow(): void
	{
		$results = $this->createMock(ResultsService::class);
		$results->method('resultsFor')->willReturn([
			'under_floor' => true, 'n' => null, 'per_question' => [], 'questions' => [],
			'turnout' => ['answered' => 0, 'assigned' => 0, 'participation_pct' => null, 'quorum_met' => null],
		]);
		$questions = $this->createMock(QuestionMapper::class);
		$questions->method('listForSurvey')->willReturn([]);
		$audit = $this->createMock(AuditService::class);
		$audit->expects($this->never())->method('record');
		$s = new Survey();
		$s->setId(1);
		$s->setTitle('Pulse');
		$this->service($results, $questions, null, $audit)->renderBoardReport($s);
	}

	public function testRealExportStillWritesTheAuditRow(): void
	{
		$results = $this->createMock(ResultsService::class);
		$results->method('resultsFor')->willReturn([
			'under_floor' => true, 'n' => null, 'per_question' => [], 'questions' => [],
			'turnout' => ['answered' => 0, 'assigned' => 0, 'participation_pct' => null, 'quorum_met' => null],
		]);
		$questions = $this->createMock(QuestionMapper::class);
		$questions->method('listForSurvey')->willReturn([]);
		$audit = $this->createMock(AuditService::class);
		$audit->expects($this->once())->method('record')->with('export.pdf', 'owner', 1, []);
		$s = new Survey();
		$s->setId(1);
		$s->setTitle('Pulse');
		$this->service($results, $questions, null, $audit)->boardReportPdf($s, 'owner');
	}

	public function testUnderFloorCsvNeverListsQuestions(): void
	{
		$results = $this->createMock(ResultsService::class);
		$results->method('resultsFor')->willReturn([
			'under_floor' => true, 'n' => 3, 'per_question' => [], 'questions' => [],
		]);
		$questions = $this->createMock(QuestionMapper::class);
		$questions->expects($this->never())->method('listForSurvey');
		$s = new Survey();
		$s->setId(1);
		$s->setTitle('Pulse');
		$csv = $this->service($results, $questions)->resultsCsv($s, 'owner');
		self::assertStringContainsString('Insufficient responses', $csv);
	}

	public function testCsvUsesBallotVisibleLabelsForDynamicSuggestionOptions(): void
	{
		$results = $this->createMock(ResultsService::class);
		$results->method('resultsFor')->willReturn([
			'under_floor' => false, 'n' => 5,
			'per_question' => [11 => [
				'under_floor' => false, 'n' => 5, 'type' => 'suggest_choice',
				'counts' => ['42' => 5], 'pct' => ['42' => 100],
				'option_labels' => ['42' => 'Bowling night'],
			]],
			'questions' => [],
		]);
		$q = new Question();
		$q->setId(11);
		$q->setType('suggest_choice');
		$q->setTitle('Ideas');
		$q->setOrd(0);
		$q->setPayloadJson('{}');
		$questions = $this->createMock(QuestionMapper::class);
		$questions->method('listForSurvey')->willReturn([$q]);
		$s = new Survey();
		$s->setId(1);
		$s->setTitle('Pulse');
		$csv = $this->service($results, $questions)->resultsCsv($s, 'owner');
		self::assertStringContainsString('Bowling night', $csv);
		self::assertStringNotContainsString('Ideas;suggest_choice;42;', $csv);
	}

	public function testCsvMarksPerQuestionFloorWithoutLeakingCounts(): void
	{
		$results = $this->createMock(ResultsService::class);
		$results->method('resultsFor')->willReturn([
			'under_floor' => false, 'n' => 9,
			'per_question' => [11 => ['under_floor' => true, 'n' => 3, 'type' => 'single']],
			'questions' => [],
		]);
		$q = new Question();
		$q->setId(11);
		$q->setType('single');
		$q->setTitle('Pick one');
		$q->setOrd(0);
		$q->setPayloadJson('{"options":[{"id":"o1","text":"Yes"}]}');
		$questions = $this->createMock(QuestionMapper::class);
		$questions->method('listForSurvey')->willReturn([$q]);
		$s = new Survey();
		$s->setId(1);
		$s->setTitle('Pulse');
		$csv = $this->service($results, $questions)->resultsCsv($s, 'owner');
		self::assertStringContainsString('insufficient data', $csv);
		// the partial count 3 must not appear next to the question
		self::assertDoesNotMatchRegularExpression('/Pick one.*3/', $csv);
	}
}
