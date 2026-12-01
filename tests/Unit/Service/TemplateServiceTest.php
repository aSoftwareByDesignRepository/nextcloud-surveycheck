<?php

declare(strict_types=1);

namespace OCA\SurveyCheck\Tests\Unit\Service;

use OCA\SurveyCheck\Exception\ValidationException;
use OCA\SurveyCheck\Service\QuestionTypeRegistry;
use OCA\SurveyCheck\Service\SanitizeService;
use OCA\SurveyCheck\Service\TemplateService;
use PHPUnit\Framework\TestCase;

final class TemplateServiceTest extends TestCase
{
	private TemplateService $templates;
	private QuestionTypeRegistry $types;

	protected function setUp(): void
	{
		$this->templates = new TemplateService();
		$this->types = new QuestionTypeRegistry(new SanitizeService());
	}

	public function testCatalogCoversEverySeededTemplate(): void
	{
		$keys = array_column($this->templates->catalog(), 'key');
		sort($keys);
		self::assertSame(
			['csat', 'enps', 'event-feedback', 'exit', 'nps',
				'onboarding-pulse', 'scheduling-poll', 'suggestion-box'],
			$keys);
		foreach ($this->templates->catalog() as $tpl) {
			self::assertNotSame('', $tpl['name']);
			self::assertGreaterThanOrEqual(2, $tpl['questions']);
		}
	}

	/** Every seeded def must pass the same normalization authors hit. */
	public function testEveryTemplateQuestionSurvivesSaveQuestionsValidation(): void
	{
		foreach ($this->templates->catalog() as $tpl) {
			$defs = $this->templates->defs($tpl['key']);
			self::assertNotSame('', $defs['title']);
			foreach ($defs['questions'] as $def) {
				$type = (string)$def['type'];
				self::assertTrue($this->types->isType($type), $tpl['key'] . ':' . $type);
				if ($type !== 'info') {
					self::assertNotSame('', (string)$def['title'], $tpl['key'] . ':' . $type);
				}
				// normalizePayload throws ValidationException on a bad shape —
				// a seeded template must never produce one.
				$normalized = $this->types->normalizePayload($type, (array)$def['payload']);
				self::assertIsArray($normalized, $tpl['key'] . ':' . $type);
			}
		}
	}

	public function testUnknownTemplateKeyIsRejected(): void
	{
		$this->expectException(ValidationException::class);
		$this->templates->defs('wordpress-poll');
	}
}
