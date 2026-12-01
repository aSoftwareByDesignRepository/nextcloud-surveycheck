<?php

declare(strict_types=1);

namespace OCA\SurveyCheck\Tests\Unit\Service;

use OCA\SurveyCheck\Service\SanitizeService;
use PHPUnit\Framework\TestCase;

class SanitizeServiceTest extends TestCase
{
	private SanitizeService $s;

	protected function setUp(): void
	{
		$this->s = new SanitizeService();
	}

	public function testMarkdownSubsetStripsRawHtml(): void
	{
		$out = $this->s->markdownSubset('<script>alert(1)</script><b>hi</b>');
		$this->assertStringNotContainsString('<script>', $out);
		$this->assertStringContainsString('hi', $out);
	}

	public function testMarkdownSubsetAllowsBasicFormatting(): void
	{
		$out = $this->s->markdownSubset("# Title\n\n**bold** and *italic*\n\n- one\n- two");
		$this->assertStringContainsString('<h3>', $out);
		$this->assertStringContainsString('<strong>', $out);
		$this->assertStringContainsString('<em>', $out);
		$this->assertStringContainsString('<li>', $out);
	}

	public function testMarkdownSubsetEscapesInlineHtml(): void
	{
		$out = $this->s->markdownSubset('text <img src=x onerror=alert(1)> end');
		$this->assertStringNotContainsString('<img', $out);
		$this->assertStringContainsString('&lt;img', $out);
	}

	public function testPlainTextStripsControlChars(): void
	{
		$this->assertSame('abc', $this->s->plainText("a\x00b\x07c"));
	}

	public function testPlainTextTruncates(): void
	{
		$this->assertSame(10, mb_strlen($this->s->plainText(str_repeat('x', 50), 10)));
	}

	public function testEmailNorm(): void
	{
		$this->assertSame('a@b.de', $this->s->emailNorm('  A@B.DE  '));
	}

	public function testValidEmail(): void
	{
		$this->assertTrue($this->s->validEmail('a@b.de'));
		$this->assertFalse($this->s->validEmail('not-an-email'));
		$this->assertFalse($this->s->validEmail('a@'));
		$this->assertFalse($this->s->validEmail(''));
	}

	public function testCsvCellNeutralizesFormula(): void
	{
		foreach (['=cmd', '+1+1', '-2+2', '@SUM(1)', "\t=x", "\r=1", "\x0B=x"] as $evil) {
			$cell = $this->s->csvCell($evil);
			$this->assertStringStartsNotWith(ltrim($evil, "=+-@\t\r\x0B"), $cell);
		}
	}
}
