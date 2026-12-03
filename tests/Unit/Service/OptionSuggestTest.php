<?php

declare(strict_types=1);

namespace OCA\SurveyCheck\Tests\Unit\Service;

use OCA\SurveyCheck\Db\AnswerMapper;
use OCA\SurveyCheck\Db\Question;
use OCA\SurveyCheck\Db\QuestionMapper;
use OCA\SurveyCheck\Db\Survey;
use OCA\SurveyCheck\Db\SurveyMapper;
use OCA\SurveyCheck\Db\SvcOption;
use OCA\SurveyCheck\Db\SvcOptionMapper;
use OCA\SurveyCheck\Exception\ValidationException;
use OCA\SurveyCheck\Service\AuditService;
use OCA\SurveyCheck\Service\OptionService;
use OCA\SurveyCheck\Service\SanitizeService;
use OCP\IDBConnection;
use PHPUnit\Framework\TestCase;

final class OptionSuggestTest extends TestCase
{
	private function service(?SvcOptionMapper &$options = null): OptionService
	{
		$options = $this->createMock(SvcOptionMapper::class);
		$sanitize = $this->createMock(SanitizeService::class);
		$sanitize->method('suggestionText')->willReturnCallback(
			static fn(string $text, int $max): string => trim(mb_substr($text, 0, $max)));
		return new OptionService(
			$options,
			$sanitize,
			$this->createMock(AuditService::class),
			$this->createMock(AnswerMapper::class),
			$this->createMock(IDBConnection::class),
			$this->createMock(SurveyMapper::class),
			$this->createMock(QuestionMapper::class));
	}

	private static function question(string $type): Question
	{
		$q = new Question();
		$q->setId(9);
		$q->setType($type);
		return $q;
	}

	private static function survey(): Survey
	{
		$s = new Survey();
		$s->setId(7);
		$s->setTier('confidential');
		return $s;
	}

	public function testScheduleSuggestionRequiresADate(): void
	{
		$this->expectException(ValidationException::class);
		$this->expectExceptionMessage('required');
		$this->service()->suggest(self::question('suggest_schedule'), self::survey(),
			['who' => 'open'], 'Friday afternoon', true, null);
	}

	public function testScheduleSuggestionPersistsTheDate(): void
	{
		$options = null;
		$service = $this->service($options);
		$options->expects(self::once())->method('insert')->willReturnCallback(
			static function (SvcOption $row): SvcOption {
				$row->setId(55);
				return $row;
			});
		$date = new \DateTime('2027-01-15', new \DateTimeZone('UTC'));
		$out = $service->suggest(self::question('suggest_schedule'), self::survey(),
			['who' => 'open'], 'Workshop slot', true, null, $date);
		self::assertSame(55, $out->getId());
		self::assertSame('2027-01-15', $out->getDateValue()?->format('Y-m-d'));
		self::assertSame('pending', $out->getStatus());
	}
}
