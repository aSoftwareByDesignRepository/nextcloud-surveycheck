<?php

declare(strict_types=1);

namespace OCA\SurveyCheck\Tests\Unit\Service;

use OCA\SurveyCheck\Db\ShareLink;
use OCA\SurveyCheck\Service\EmbedService;
use PHPUnit\Framework\TestCase;

class EmbedServiceTest extends TestCase
{
	private EmbedService $s;

	protected function setUp(): void
	{
		$this->s = new EmbedService();
	}

	private function link(?array $domains): ShareLink
	{
		$l = new ShareLink();
		$l->setAllowedDomains($domains === null ? null : json_encode($domains));
		return $l;
	}

	public function testValidDomainAcceptsPlainHosts(): void
	{
		$this->assertTrue($this->s->validDomain('school.example.org'));
		$this->assertTrue($this->s->validDomain('example.org'));
	}

	public function testValidDomainRejectsEvil(): void
	{
		foreach (['https://x.org', 'x.org/path', 'x.org:8443', 'x_org', '*.x.org',
			'evil.org@x.org', 'x.org#f', 'x.org?y=1', ''] as $bad) {
			$this->assertFalse($this->s->validDomain($bad), $bad);
		}
	}

	public function testDotBoundaryIsEnforced(): void
	{
		$allowed = ['example.org'];
		$this->assertTrue($this->s->hostAllowed('example.org', $allowed));
		$this->assertTrue($this->s->hostAllowed('sub.example.org', $allowed));
		$this->assertTrue($this->s->hostAllowed('deep.sub.example.org', $allowed));
		// the dot boundary is the whole point (NN-22)
		$this->assertFalse($this->s->hostAllowed('notexample.org', $allowed));
		$this->assertFalse($this->s->hostAllowed('example.org.evil.io', $allowed));
		$this->assertFalse($this->s->hostAllowed('evil-example.org', $allowed));
		$this->assertFalse($this->s->hostAllowed('', $allowed));
		$this->assertFalse($this->s->hostAllowed('example.org', []));
	}

	public function testOriginAllowedUsesHostOnly(): void
	{
		$link = $this->link(['example.org']);
		$this->assertTrue($this->s->originAllowed($link, 'https://sub.example.org/page?x=1'));
		$this->assertFalse($this->s->originAllowed($link, 'https://notexample.org/'));
		$this->assertFalse($this->s->originAllowed($link, null));
		$this->assertFalse($this->s->originAllowed($link, 'not a url'));
		$this->assertFalse($this->s->originAllowed($this->link(null), 'https://example.org/'));
	}

	public function testNormalizeDomainsStripsSchemeAndPath(): void
	{
		$this->assertSame(['a.org'], $this->s->normalizeDomains(['https://A.ORG/x']));
		$this->expectException(\InvalidArgumentException::class);
		$this->s->normalizeDomains(['ok.org', 'bad_domain']);
	}

	public function testFrameAncestorsIncludesDeclaredDomains(): void
	{
		$fa = $this->s->frameAncestors($this->link(['example.org']));
		$this->assertStringContainsString("'self'", $fa);
		$this->assertStringContainsString('https://example.org', $fa);
		$this->assertStringContainsString('https://*.example.org', $fa);
		$this->assertStringNotContainsString('* ', $fa);
	}

	public function testNoDomainsMeansNoEmbedding(): void
	{
		$this->assertNull($this->s->frameAncestors($this->link(null)));
		$this->assertFalse($this->s->isEmbeddable($this->link([])));
	}
}
