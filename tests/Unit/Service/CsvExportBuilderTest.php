<?php

declare(strict_types=1);

namespace OCA\SurveyCheck\Tests\Unit\Service;

use OCA\SurveyCheck\Service\CsvExportBuilder;
use PHPUnit\Framework\TestCase;

class CsvExportBuilderTest extends TestCase
{
	public function testBomAndDelimiter(): void
	{
		$csv = CsvExportBuilder::build(['a', 'b'], [['1', '2']]);
		$this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
		$this->assertStringContainsString('a;b', $csv);
	}

	public function testFormulaInjectionNeutralized(): void
	{
		$csv = CsvExportBuilder::build(['x'], [['=1+1'], ['+2+2'], ['-3'], ['@SUM(A1)']]);
		$lines = array_values(array_filter(array_map('trim', preg_split("/\r?\n/", $csv))));
		foreach (array_slice($lines, 1) as $line) {
			$this->assertStringStartsWith('\'', $line);
		}
	}

	public function testSemicolonAndQuotesEscaped(): void
	{
		$csv = CsvExportBuilder::build(['x'], [['a;b'], ['say "hi"']]);
		$this->assertStringContainsString('"a;b"', $csv);
		$this->assertStringContainsString('"say ""hi"""', $csv);
	}
}
