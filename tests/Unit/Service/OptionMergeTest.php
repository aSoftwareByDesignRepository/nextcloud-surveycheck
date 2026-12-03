<?php

declare(strict_types=1);

namespace OCA\SurveyCheck\Tests\Unit\Service;

use OCA\SurveyCheck\Db\Answer;
use OCA\SurveyCheck\Db\AnswerMapper;
use OCA\SurveyCheck\Db\Question;
use OCA\SurveyCheck\Db\QuestionMapper;
use OCA\SurveyCheck\Db\Survey;
use OCA\SurveyCheck\Db\SurveyMapper;
use OCA\SurveyCheck\Db\SvcOption;
use OCA\SurveyCheck\Db\SvcOptionMapper;
use OCA\SurveyCheck\Service\AuditService;
use OCA\SurveyCheck\Service\OptionService;
use OCA\SurveyCheck\Service\SanitizeService;
use OCP\IDBConnection;
use PHPUnit\Framework\TestCase;

/** §10.8 merge vote-carryover and merge/submission serialization. */
final class OptionMergeTest extends TestCase
{
	private static function option(int $id, string $status): SvcOption
	{
		$o = new SvcOption();
		$o->setId($id);
		$o->setQuestionId(9);
		$o->setSource('suggested');
		$o->setText('option ' . $id);
		$o->setStatus($status);
		return $o;
	}

	private static function answer(int $id, array $value): Answer
	{
		$a = new Answer();
		$a->setId($id);
		$a->setQuestionId(9);
		$a->setResponseId(1000 + $id);
		$a->setValueJson((string)json_encode($value));
		return $a;
	}

	public function testMergeRekeysChoiceAndScheduleVotesAtomically(): void
	{
		$options = $this->createMock(SvcOptionMapper::class);
		$answers = $this->createMock(AnswerMapper::class);
		$db = $this->createMock(IDBConnection::class);
		$surveys = $this->createMock(SurveyMapper::class);
		$questions = $this->createMock(QuestionMapper::class);

		$question = new Question();
		$question->setId(9);
		$question->setSurveyId(7);
		$questions->expects(self::once())->method('find')->with(9)->willReturn($question);

		$survey = new Survey();
		$survey->setId(7);
		$surveys->expects(self::once())->method('findForUpdate')->with(7)->willReturn($survey);

		$db->expects(self::once())->method('beginTransaction');
		$db->expects(self::once())->method('commit');
		$db->expects(self::never())->method('rollBack');

		$target = self::option(100, 'approved');
		$options->expects(self::once())->method('find')->with(100)->willReturn($target);
		$options->expects(self::once())->method('transitionMerged')
			->with(42, 'approved', 100)->willReturn(1);

		$answers->expects(self::once())->method('listAllForQuestion')->with(9)->willReturn([
			self::answer(1, ['option_ids' => ['42', '100', '43'], 'v' => 1]),
			self::answer(2, ['votes' => ['42' => 'yes', '43' => 'no'], 'v' => 1]),
			self::answer(3, ['votes' => ['42' => 'yes', '100' => 'no'], 'v' => 1]),
			self::answer(4, ['text' => 'unrelated', 'v' => 1]),
		]);
		$writes = [];
		$answers->expects(self::exactly(3))->method('updateValue')
			->willReturnCallback(static function (int $id, string $json) use (&$writes): void {
				$writes[$id] = json_decode($json, true);
			});

		$svc = new OptionService($options, $this->createMock(SanitizeService::class),
			$this->createMock(AuditService::class), $answers, $db, $surveys, $questions);
		$source = self::option(42, 'approved');
		$svc->moderate($source, 'merge', 100, 'mod1');

		self::assertSame('merged', $source->getStatus());
		self::assertSame(100, $source->getMergedIntoOptionId());
		self::assertSame(['100', '43'], $writes[1]['option_ids']);
		self::assertSame(['43' => 'no', '100' => 'yes'], $writes[2]['votes']);
		// Collision is deterministic: the surviving canonical target keeps its vote.
		self::assertSame(['100' => 'no'], $writes[3]['votes']);
		self::assertArrayNotHasKey(4, $writes);
	}

	public function testMergeConflictRollsBackWithoutRewritingVotes(): void
	{
		$options = $this->createMock(SvcOptionMapper::class);
		$answers = $this->createMock(AnswerMapper::class);
		$db = $this->createMock(IDBConnection::class);
		$surveys = $this->createMock(SurveyMapper::class);
		$questions = $this->createMock(QuestionMapper::class);

		$question = new Question();
		$question->setId(9);
		$question->setSurveyId(7);
		$questions->method('find')->willReturn($question);
		$survey = new Survey();
		$survey->setId(7);
		$surveys->method('findForUpdate')->willReturn($survey);
		$options->method('find')->willReturn(self::option(100, 'approved'));
		$options->method('transitionMerged')->willReturn(0);
		$answers->expects(self::never())->method('updateValue');
		$db->expects(self::once())->method('beginTransaction');
		$db->expects(self::never())->method('commit');
		$db->expects(self::once())->method('rollBack');

		$svc = new OptionService($options, $this->createMock(SanitizeService::class),
			$this->createMock(AuditService::class), $answers, $db, $surveys, $questions);
		$this->expectException(\OCA\SurveyCheck\Exception\DomainException::class);
		$svc->moderate(self::option(42, 'approved'), 'merge', 100, 'mod1');
	}
}
