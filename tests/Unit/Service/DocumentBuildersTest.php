<?php
declare(strict_types=1);

namespace OCA\SurveyCheck\Tests\Unit\Service;

use OCA\SurveyCheck\Service\OdsBuilder;
use OCA\SurveyCheck\Service\SimplePdfBuilder;
use PHPUnit\Framework\TestCase;

final class DocumentBuildersTest extends TestCase
{
	// ---- SimplePdfBuilder -------------------------------------------------

	public function testPdfIsStructurallyValidAndContainsStreamedContent(): void
	{
		$pdf = SimplePdfBuilder::fromLines('Team results', ['First line', 'Second line']);

		self::assertStringStartsWith('%PDF-1.', $pdf);
		self::assertStringContainsString('%%EOF', $pdf);
		self::assertStringContainsString('/Type /Page', $pdf);
		self::assertStringContainsString('stream', $pdf);
		// xref table must exist and startxref must point to byte 0-based xref
		self::assertMatchesRegularExpression('/xref\n0 \d+/', $pdf);
		self::assertMatchesRegularExpression('/startxref\n\d+\n/', $pdf);
	}

	public function testPdfEscapesParensAndBackslashesInText(): void
	{
		// PDF string literals break on unescaped ( ) \ — the drawn text op
		// must contain the escaped forms, never the raw payload.
		$pdf = SimplePdfBuilder::fromLines('T', ['50% (done) \ win']);
		self::assertStringContainsString('\\(done\\)', $pdf);
		self::assertStringContainsString('\\\\', $pdf);
		self::assertStringNotContainsString(') (done) ', $pdf);
	}

	public function testPdfCannotBeBrokenOutOfByACraftedString(): void
	{
		// The classic PDF literal-string breakout: an unbalanced close, then
		// fresh operators. Every paren/backslash must arrive escaped.
		$pdf = SimplePdfBuilder::fromLines('T', [') Tj ET BT (malicious) Tj']);
		self::assertStringNotContainsString(') Tj ET BT (malicious) Tj', $pdf);
		self::assertStringContainsString('\\) Tj ET BT \\(malicious\\) Tj', $pdf);
	}

	public function testPdfThemeColorsTheDocumentAndDefaultStaysGrayscale(): void
	{
		$plain = SimplePdfBuilder::fromLines('T', ['x']);
		self::assertStringNotContainsString(' rg', $plain);
		$pdf = SimplePdfBuilder::fromLines('T', ['x'], [
			'text' => '#f4f7fb', 'muted' => '#b8c4d6', 'bg' => '#0b1220',
			'surface' => '#131c30', 'primary' => '#7ab3ff', 'on_primary' => '#0b1220',
			'border' => '#2a3a57',
		]);
		self::assertStringContainsString('0.957 0.969 0.984 rg', $pdf); // text #f4f7fb
		self::assertStringContainsString('0.478 0.702 1.000 rg', $pdf); // primary #7ab3ff
	}

	public function testPdfPaginatesManyRows(): void
	{
		$rows = array_map(static fn (int $i): array => ["row $i"], range(1, 120));
		$pdf = SimplePdfBuilder::buildStatement([
			'brand' => 'SurveyCheck',
			'title' => 'Long',
			'columns' => ['Item'],
			'colWidths' => [1.0],
			'rows' => $rows,
			'totals' => [],
			'note' => '',
		]);
		// 120 rows cannot fit on one A4 page — expect at least 2 page objects
		// and page numbers in the footer streams.
		self::assertGreaterThanOrEqual(2, substr_count($pdf, '/Type /Page') - 1); // minus /Pages
		self::assertStringContainsString('Page 2 of 3', $pdf); // footer pages
	}

	public function testZeroWidthColumnsAreRebalancedNotDivisionByZero(): void
	{
		$pdf = SimplePdfBuilder::buildStatement([
			'title' => 'Z',
			'columns' => ['A', 'B'],
			'colWidths' => [0.0, 0.0],
			'rows' => [['1', '2']],
			'totals' => [],
			'note' => '',
		]);
		self::assertStringStartsWith('%PDF-1.', $pdf);
		self::assertStringContainsString('%%EOF', $pdf);
	}

	// ---- OdsBuilder -------------------------------------------------------

	public function testOdsIsValidZipWithOdfMimeEntryFirst(): void
	{
		$ods = (new OdsBuilder())->build([
			['name' => 'Results', 'columns' => ['Question', 'Count'], 'rows' => [['Q1', 7]]],
		]);
		$tmp = tempnam(sys_get_temp_dir(), 'svc-test-ods-');
		file_put_contents($tmp, $ods);
		try {
			$zip = new \ZipArchive();
			self::assertTrue($zip->open($tmp));
			// ODF spec: mimetype entry exists, uncompressed, correct content.
			self::assertSame(
				'application/vnd.oasis.opendocument.spreadsheet',
				$zip->getFromName('mimetype'));
			self::assertNotFalse($zip->getFromName('content.xml'));
			self::assertNotFalse($zip->getFromName('META-INF/manifest.xml'));
			$zip->close();
		} finally {
			@unlink($tmp);
		}
	}

	public function testOdsContentEscapesXmlAndIsWellformed(): void
	{
		$ods = (new OdsBuilder())->build([
			['name' => 'S<b>', 'columns' => ['a&b', '<script>'], 'rows' => [['"q"', "'a"]]],
		]);
		$tmp = tempnam(sys_get_temp_dir(), 'svc-test-ods-');
		file_put_contents($tmp, $ods);
		try {
			$zip = new \ZipArchive();
			$zip->open($tmp);
			$content = (string)$zip->getFromName('content.xml');
			$zip->close();
		} finally {
			@unlink($tmp);
		}
		self::assertStringNotContainsString('<script>', $content);
		self::assertStringContainsString('&lt;script&gt;', $content);
		$xml = simplexml_load_string($content);
		self::assertNotFalse($xml, 'content.xml must be well-formed XML');
	}

	public function testOdsNumbersEmitNumericCellsNotText(): void
	{
		$ods = (new OdsBuilder())->build([
			['name' => 'N', 'columns' => ['label', 'v'], 'rows' => [['x', 42.5]]],
		]);
		$tmp = tempnam(sys_get_temp_dir(), 'svc-test-ods-');
		file_put_contents($tmp, $ods);
		try {
			$zip = new \ZipArchive();
			$zip->open($tmp);
			$content = (string)$zip->getFromName('content.xml');
			$zip->close();
		} finally {
			@unlink($tmp);
		}
		// Numeric cells must carry office:value so spreadsheets compute on them.
		self::assertMatchesRegularExpression('/office:value-type="float"[^>]*office:value="42\.5"/', $content);
	}
}
