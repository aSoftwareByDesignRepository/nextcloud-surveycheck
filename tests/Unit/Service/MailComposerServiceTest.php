<?php

declare(strict_types=1);

namespace OCA\SurveyCheck\Tests\Unit\Service;

use OCA\SurveyCheck\Db\Question;
use OCA\SurveyCheck\Db\QuestionMapper;
use OCA\SurveyCheck\Db\Survey;
use OCA\SurveyCheck\Db\SurveyMapper;
use OCA\SurveyCheck\Db\SvcOptionMapper;
use OCA\SurveyCheck\Service\ConfigService;
use OCA\SurveyCheck\Service\MailComposerService;
use OCA\SurveyCheck\Service\OutboxService;
use OCA\SurveyCheck\Service\ThemeService;
use PHPUnit\Framework\TestCase;

final class MailComposerServiceTest extends TestCase
{
	private function service(QuestionMapper $questions, ?ThemeService $themes = null): MailComposerService
	{
		$surveys = $this->createMock(SurveyMapper::class);
		$survey = new Survey();
		$survey->setId(7);
		$survey->setTitle('Works council <vote>');
		$surveys->method('find')->with(7)->willReturn($survey);
		$themes ??= $this->createMock(ThemeService::class);
		$themes->method('resolve')->willReturn(['source' => 'test', 'tokens' => ThemeService::PRESETS['cloud']]);
		$config = $this->createMock(ConfigService::class);
		$config->method('get')->with('org_name')->willReturn('Example Org');
		return new MailComposerService(
			$surveys,
			$questions,
			$this->createMock(SvcOptionMapper::class),
			$themes,
			$config,
		);
	}

	public function testInvitationContainsLinkUnsubscribeAndThemedHtml(): void
	{
		$questions = $this->createMock(QuestionMapper::class);
		$questions->method('listForSurvey')->willReturn([]);
		$out = $this->service($questions)->compose(OutboxService::KIND_INVITE, [
			'survey_id' => 7,
			'link' => 'https://cloud.example/apps/surveycheck/i/abcDEF_123',
		], 'a@example.org');

		self::assertStringContainsString('https://cloud.example/apps/surveycheck/i/abcDEF_123', $out['body']);
		self::assertStringContainsString('https://cloud.example/apps/surveycheck/u/abcDEF_123', $out['body']);
		self::assertStringContainsString('Unsubscribe from survey mail', $out['html']);
		self::assertStringContainsString('Open survey', $out['html']);
		self::assertStringContainsString('Works council &lt;vote&gt;', $out['html']);
		self::assertStringNotContainsString('<vote>', $out['html']);
	}

	public function testChoiceQuestionProducesPrefillLinksNotGetVoteClaims(): void
	{
		$q = new Question();
		$q->setId(3);
		$q->setSurveyId(7);
		$q->setType('single');
		$q->setPayloadJson((string)json_encode(['options' => [
			['id' => 'yes', 'text' => 'Yes'],
			['id' => 'no', 'text' => 'No'],
		]]));
		$questions = $this->createMock(QuestionMapper::class);
		$questions->method('listForSurvey')->willReturn([$q]);

		$out = $this->service($questions)->compose(OutboxService::KIND_INVITE, [
			'survey_id' => 7,
			'link' => 'https://cloud.example/apps/surveycheck/i/token-xyz',
		], 'a@example.org');

		self::assertStringContainsString('/v/token-xyz/yes', $out['body']);
		self::assertStringContainsString('/v/token-xyz/no', $out['body']);
		self::assertStringContainsString('pre-filled ballot', $out['body']);
		self::assertStringContainsString('Review it and press submit', $out['html']);
	}
}
