<?php

declare(strict_types=1);

namespace OCA\SurveyCheck\Tests\Unit\Service;

use OCA\SurveyCheck\Db\Answer;
use OCA\SurveyCheck\Db\AnswerMapper;
use OCA\SurveyCheck\Db\Invitation;
use OCA\SurveyCheck\Db\Participation;
use OCA\SurveyCheck\Db\InvitationMapper;
use OCA\SurveyCheck\Db\ParticipationMapper;
use OCA\SurveyCheck\Db\Question;
use OCA\SurveyCheck\Db\QuestionMapper;
use OCA\SurveyCheck\Db\Response;
use OCA\SurveyCheck\Db\ResponseMapper;
use OCA\SurveyCheck\Db\Survey;
use OCA\SurveyCheck\Db\SurveyMapper;
use OCA\SurveyCheck\Db\SvcOption;
use OCA\SurveyCheck\Db\SvcOptionMapper;
use OCA\SurveyCheck\Exception\ValidationException;
use OCA\SurveyCheck\Service\AclService;
use OCA\SurveyCheck\Service\QuestionTypeRegistry;
use OCA\SurveyCheck\Service\ResultsService;
use PHPUnit\Framework\TestCase;

final class ResultsServiceTest extends TestCase
{
	private function service(array $rows): ResultsService
	{
		$answers = $this->createMock(AnswerMapper::class);
		$answers->method('listForQuestion')->willReturn($rows);
		return new ResultsService($this->createMock(ResponseMapper::class), $answers,
			$this->createMock(QuestionMapper::class), $this->createMock(ParticipationMapper::class),
			$this->createMock(InvitationMapper::class), $this->createMock(SvcOptionMapper::class), $this->createMock(QuestionTypeRegistry::class),
			$this->createMock(AclService::class), $this->createMock(SurveyMapper::class));
	}

	public function testMalformedJsonCannotSatisfyThePrivacyFloor(): void
	{
		$rows = [];
		for ($id = 1; $id <= 5; $id++) {
			$rows[] = $this->answer($id, $id === 5 ? 'broken' : '{"text":"private"}');
		}
		self::assertSame(['under_floor' => true, 'n' => 4], $this->service($rows)->aggregateQuestion(7, [1, 2, 3, 4, 5]));
	}

	public function testEmptyAndMetadataOnlyJsonCannotSatisfyThePrivacyFloor(): void
	{
		foreach (['[]', '{}', '{"v":1}', '[1,2]'] as $json) {
			$rows = [];
			for ($id = 1; $id <= 5; $id++) {
				$rows[] = $this->answer($id, $id === 5 ? $json : '{"text":"private"}');
			}
			self::assertSame(['under_floor' => true, 'n' => 4], $this->service($rows)->aggregateQuestion(7, [1, 2, 3, 4, 5]), $json);
		}
	}

	public function testDuplicateAnswersCannotImpersonateFiveRespondents(): void
	{
		$rows = array_fill(0, 5, $this->answer(1, '{"text":"private"}'));
		self::assertSame(['under_floor' => true, 'n' => 1], $this->service($rows)->aggregateQuestion(7, [1]));
	}

	public function testRowsOutsideTheCurrentResponseSetCannotCountTowardTheFloor(): void
	{
		$rows = [];
		for ($id = 1; $id <= 5; $id++) {
			$rows[] = $this->answer($id, '{"text":"private"}');
		}
		self::assertSame(['under_floor' => true, 'n' => 4], $this->service($rows)->aggregateQuestion(7, [1, 2, 3, 4]));
	}

	public function testExactlyFiveDistinctValidCurrentAnswersMayBeAggregated(): void
	{
		$rows = [];
		for ($id = 1; $id <= 5; $id++) {
			$rows[] = $this->answer($id, '{"text":"answer-' . $id . '"}');
		}
		$rows[] = $this->answer(1, '{"text":"duplicate"}');
		$result = $this->service($rows)->aggregateQuestion(7, [1, 2, 3, 4, 5]);
		self::assertFalse($result['under_floor']);
		self::assertSame(5, $result['n']);
		self::assertSame([['text' => 'answer-1'], ['text' => 'answer-2'], ['text' => 'answer-3'],
			['text' => 'answer-4'], ['text' => 'answer-5']], $result['values']);
	}

	public function testSliceAppliesTheFloorToTheSubsetAndDropsTheAxis(): void
	{
		$axis = new Question();
		$axis->setId(10);
		$axis->setType('single');
		$axis->setTitle('Team');
		$axis->setDemographic(1);
		$axis->setPayloadJson('{"options":[{"id":"o1","text":"Team A"},{"id":"o2","text":"Team B"}]}');
		$other = new Question();
		$other->setId(20);
		$other->setType('rating');
		$other->setTitle('Mood');
		$other->setDemographic(0);
		$other->setPayloadJson('{"min":1,"max":5}');
		$questions = $this->createMock(QuestionMapper::class);
		$questions->method('listForSurvey')->willReturn([$axis, $other]);

		$rows = [];
		for ($i = 1; $i <= 6; $i++) {
			$r = new Response();
			$r->setId($i);
			$rows[] = $r;
		}
		$responses = $this->createMock(ResponseMapper::class);
		$responses->method('listCurrentForSurvey')->willReturn($rows);

		$answers = $this->createMock(AnswerMapper::class);
		$answers->method('listForQuestion')->willReturnCallback(
			function (int $qid): array {
				if ($qid !== 10) {
					return [];
				}
				$out = [];
				foreach ([1, 2, 3] as $i) { $out[] = $this->answer($i, '{"option_id":"o1"}'); }
				foreach ([4, 5, 6] as $i) { $out[] = $this->answer($i, '{"option_id":"o2"}'); }
				return $out;
			});
		$types = $this->createMock(QuestionTypeRegistry::class);
		$types->method('isAnswered')->willReturn(true);
		$types->method('aggregate')->willReturn(['n' => 0]);
		$svc = new ResultsService($responses, $answers, $questions,
			$this->createMock(ParticipationMapper::class), $this->createMock(InvitationMapper::class),
			$this->createMock(SvcOptionMapper::class),
			$types, $this->createMock(AclService::class), $this->createMock(SurveyMapper::class));

		$survey = new Survey();
		$survey->setId(1);
		$slice = $svc->slicedResultsFor($survey, 10, 'o1');
		self::assertTrue($slice['under_floor']);
		self::assertNull($slice['n']);
		self::assertSame(10, $slice['slice']['question_id']);
		self::assertSame('o1', $slice['slice']['option_id']);
		self::assertSame([20], array_map(static fn(array $q): int => $q['id'], $slice['questions']));
	}

	public function testSliceRejectsNonDemographicAxes(): void
	{
		$other = new Question();
		$other->setId(20);
		$other->setType('single');
		$other->setTitle('Secret');
		$other->setDemographic(0);
		$other->setPayloadJson('{"options":[{"id":"o1","text":"x"}]}');
		$questions = $this->createMock(QuestionMapper::class);
		$questions->method('listForSurvey')->willReturn([$other]);
		$svc = new ResultsService($this->createMock(ResponseMapper::class),
			$this->createMock(AnswerMapper::class), $questions,
			$this->createMock(ParticipationMapper::class), $this->createMock(InvitationMapper::class),
			$this->createMock(SvcOptionMapper::class),
			$this->createMock(QuestionTypeRegistry::class), $this->createMock(AclService::class),
			$this->createMock(SurveyMapper::class));
		$survey = new Survey();
		$survey->setId(1);
		$this->expectException(ValidationException::class);
		$svc->slicedResultsFor($survey, 20, 'o1');
	}

	public function testCrossAggregateAppliesTheFloorToTheUnionOnly(): void
	{
		$mkQ = static function (int $id): Question {
			$q = new Question();
			$q->setId($id);
			$q->setType('rating');
			$q->setTitle('Mood');
			$q->setDemographic(0);
			$q->setPayloadJson('{"min":1,"max":5}');
			return $q;
		};
		$questions = $this->createMock(QuestionMapper::class);
		$questions->method('listForSurvey')->willReturnCallback(
			static fn(int $sid): array => [$mkQ($sid === 1 ? 10 : 50)]);
		$responses = $this->createMock(ResponseMapper::class);
		$responses->method('listCurrentForSurvey')->willReturnCallback(
			function (int $sid): array {
				return array_map(static function (int $id): Response {
					$r = new Response();
					$r->setId($id);
					return $r;
				}, $sid === 1 ? [1, 2, 3] : [4, 5, 6]);
			});
		$answers = $this->createMock(AnswerMapper::class);
		$answers->method('listForQuestion')->willReturnCallback(
			function (int $qid, array $ids): array {
				return array_map(fn(int $i): Answer => $this->answer($i, '{"value":4}'), $ids);
			});
		$types = $this->createMock(QuestionTypeRegistry::class);
		$types->method('isAnswered')->willReturn(true);
		$types->method('aggregate')->willReturnCallback(
			static fn(string $t, array $vals): array => ['n' => count($vals)]);
		$svc = new ResultsService($responses, $answers, $questions,
			$this->createMock(ParticipationMapper::class), $this->createMock(InvitationMapper::class),
			$this->createMock(SvcOptionMapper::class),
			$types, $this->createMock(AclService::class), $this->createMock(SurveyMapper::class));
		$s1 = new Survey();
		$s1->setId(1);
		$s2 = new Survey();
		$s2->setId(2);

		$alone = $svc->crossAggregate([$s1]);
		self::assertTrue($alone['questions'][0]['suppressed']);
		self::assertNull($alone['questions'][0]['n']);

		$union = $svc->crossAggregate([$s1, $s2]);
		self::assertFalse($union['questions'][0]['suppressed']);
		self::assertSame(6, $union['questions'][0]['n']);
		self::assertSame(['n' => 6], $union['questions'][0]['aggregate']);
	}

	private function answer(int $responseId, string $json): Answer
	{
		$answer = new Answer();
		$answer->setQuestionId(7);
		$answer->setResponseId($responseId);
		$answer->setValueJson($json);
		return $answer;
	}

	public function testPoolSummarySuppressesPerOptionVotesBelowTheFloor(): void
	{
		$svc = $this->poolService(4);
		$survey = new Survey();
		$survey->setId(1);
		$survey->setTier('anonymous');
		$pool = $svc->poolSummary($survey);
		self::assertTrue($pool['questions'][0]['votes_suppressed']);
		self::assertNull($pool['questions'][0]['options'][0]['votes']);
	}

	public function testPoolSummaryRevealsPerOptionVotesAtTheFloor(): void
	{
		$svc = $this->poolService(5);
		$survey = new Survey();
		$survey->setId(1);
		$survey->setTier('anonymous');
		$pool = $svc->poolSummary($survey);
		self::assertFalse($pool['questions'][0]['votes_suppressed']);
		self::assertSame(5, $pool['questions'][0]['options'][0]['votes']);
	}

	private function poolService(int $answererCount): ResultsService
	{
		$question = new Question();
		$question->setId(10);
		$question->setType('suggest_choice');
		$question->setTitle('Ideas');
		$question->setPayloadJson('{}');
		$questions = $this->createMock(QuestionMapper::class);
		$questions->method('listForSurvey')->willReturn([$question]);

		$responses = $this->createMock(ResponseMapper::class);
		$responses->method('listCurrentForSurvey')->willReturnCallback(
			static function () use ($answererCount): array {
				$out = [];
				for ($i = 1; $i <= $answererCount; $i++) {
					$r = new Response();
					$r->setId($i);
					$out[] = $r;
				}
				return $out;
			});

		$answers = $this->createMock(AnswerMapper::class);
		$answers->method('listForQuestion')->willReturnCallback(
			function (int $qid, array $ids) use ($answererCount): array {
				return array_map(fn(int $i): Answer => $this->answer($i, '{"option_ids":["20"]}'),
					range(1, $answererCount));
			});

		$option = new SvcOption();
		$option->setId(20);
		$option->setQuestionId(10);
		$option->setSource('seed');
		$option->setText('Bowling');
		$option->setStatus('approved');
		$option->setPinned(0);
		$options = $this->createMock(SvcOptionMapper::class);
		$options->method('listForQuestion')->willReturn([$option]);

		$types = $this->createMock(QuestionTypeRegistry::class);
		$types->method('isAnswered')->willReturn(true);
		$types->method('aggregate')->willReturn(['counts' => ['20' => $answererCount], 'n' => $answererCount]);

		return new ResultsService($responses, $answers, $questions,
			$this->createMock(ParticipationMapper::class), $this->createMock(InvitationMapper::class), $options,
			$types, $this->createMock(AclService::class),
			$this->createMock(SurveyMapper::class));
	}

	public function testResultsExposeBallotVisibleSuggestionOptionLabels(): void
	{
		$svc = $this->poolService(5);
		$survey = new Survey();
		$survey->setId(1);
		$result = $svc->resultsFor($survey);
		self::assertSame(['20' => 'Bowling'], $result['questions'][0]['option_labels']);
	}

	public function testTrendForResolvesSeriesRootFromParentId(): void
	{
		$surveys = $this->createMock(SurveyMapper::class);
		$surveys->expects($this->once())->method('listRuns')->with(7, 3)->willReturn([]);
		$svc = new ResultsService($this->createMock(ResponseMapper::class),
			$this->createMock(AnswerMapper::class), $this->createMock(QuestionMapper::class),
			$this->createMock(ParticipationMapper::class), $this->createMock(InvitationMapper::class),
			$this->createMock(SvcOptionMapper::class),
			$this->createMock(QuestionTypeRegistry::class), $this->createMock(AclService::class), $surveys);
		$survey = new Survey();
		$survey->setId(3);
		$survey->setParentSurveyId(7);
		self::assertSame(['root' => 7, 'runs' => []], $svc->trendFor($survey));
	}

	public function testTrendForUsesOwnIdAsRootWithoutParent(): void
	{
		$surveys = $this->createMock(SurveyMapper::class);
		$surveys->expects($this->once())->method('listRuns')->with(3, 3)->willReturn([]);
		$svc = new ResultsService($this->createMock(ResponseMapper::class),
			$this->createMock(AnswerMapper::class), $this->createMock(QuestionMapper::class),
			$this->createMock(ParticipationMapper::class), $this->createMock(InvitationMapper::class),
			$this->createMock(SvcOptionMapper::class),
			$this->createMock(QuestionTypeRegistry::class), $this->createMock(AclService::class), $surveys);
		$survey = new Survey();
		$survey->setId(3);
		self::assertSame(['root' => 3, 'runs' => []], $svc->trendFor($survey));
	}

	public function testAnonymousParticipationMatrixHidesExternalInvitationRows(): void
	{
		$invitePart = new Participation();
		$invitePart->setId(51);
		$invitePart->setRefType('invite');
		$invitePart->setRefId(91);
		$invitePart->setRespondentUid(null);
		$invitePart->setStatus('answered');
		$assignPart = new Participation();
		$assignPart->setId(52);
		$assignPart->setRefType('assign');
		$assignPart->setRespondentUid('alice');
		$assignPart->setStatus('pending');
		$participations = $this->createMock(ParticipationMapper::class);
		$participations->method('listForSurvey')->willReturn([$invitePart, $assignPart]);
		$invitation = new Invitation();
		$invitation->setId(91);
		$invitation->setEmail('external@example.org');
		$invitation->setStatus('answered');
		$invitations = $this->createMock(InvitationMapper::class);
		$invitations->method('listForIds')->willReturn([$invitation]);
		$svc = new ResultsService($this->createMock(ResponseMapper::class),
			$this->createMock(AnswerMapper::class), $this->createMock(QuestionMapper::class),
			$participations, $invitations, $this->createMock(SvcOptionMapper::class),
			$this->createMock(QuestionTypeRegistry::class), $this->createMock(AclService::class),
			$this->createMock(SurveyMapper::class));
		$survey = new Survey();
		$survey->setId(7);
		$survey->setTier('anonymous');

		$matrix = $svc->participationMatrix($survey);

		self::assertCount(1, $matrix);
		self::assertSame('assign', $matrix[0]['channel']);
		self::assertSame('alice', $matrix[0]['uid']);
		self::assertStringNotContainsString('external@example.org', (string)json_encode($matrix));
	}

	// ---- mayViewResults: visibility ladder with populated submission probe --

	private function surveyWithVisibility(string $visibility): Survey
	{
		$s = new Survey();
		$s->setId(42);
		$s->setResultsVisibility($visibility);
		return $s;
	}

	private function viewService(array $aclRanks, bool $hasAnswered): array
	{
		// $aclRanks: level → bool returned by atLeast() for that level
		$acl = $this->createMock(AclService::class);
		$acl->method('atLeast')->willReturnCallback(
			static fn (Survey $s, string $uid, string $level): bool => $aclRanks[$level] ?? false);
		$participations = $this->createMock(ParticipationMapper::class);
		$participations->method('hasAnsweredForUser')->willReturn($hasAnswered);
		$svc = new ResultsService($this->createMock(ResponseMapper::class),
			$this->createMock(AnswerMapper::class), $this->createMock(QuestionMapper::class),
			$participations, $this->createMock(InvitationMapper::class),
			$this->createMock(SvcOptionMapper::class),
			$this->createMock(QuestionTypeRegistry::class), $acl, $this->createMock(SurveyMapper::class));
		return [$svc, $participations];
	}

	public function testParticipantsVisibilityLetsSubmittedUserInWithoutAclGrant(): void
	{
		[$svc] = $this->viewService([], true);
		self::assertTrue($svc->mayViewResults($this->surveyWithVisibility('participants'), 'alice'));
	}

	public function testParticipantsVisibilityRejectsUserWhoNeverSubmitted(): void
	{
		[$svc] = $this->viewService([], false);
		self::assertFalse($svc->mayViewResults($this->surveyWithVisibility('participants'), 'alice'));
	}

	public function testParticipantsVisibilityAclViewerPassesWithoutSubmissionProbe(): void
	{
		[$svc, $participations] = $this->viewService(['viewer' => true], false);
		// probe must stay lazy — an ACL pass never scans participation rows
		self::assertTrue($svc->mayViewResults($this->surveyWithVisibility('participants'), 'alice'));
	}

	public function testInstanceVisibilityPassesAnyDoorPassedUser(): void
	{
		[$svc] = $this->viewService([], false);
		self::assertTrue($svc->mayViewResults($this->surveyWithVisibility('instance'), 'alice'));
	}

	public function testOwnerVisibilityIgnoresSubmissionEntirely(): void
	{
		[$svc] = $this->viewService([], true);
		self::assertFalse($svc->mayViewResults($this->surveyWithVisibility('owner'), 'alice'),
			'a submitted participant is NOT a results viewer when visibility is owner-only');
	}

	public function testManagersVisibilityRequiresManagerLevelEvenWhenSubmitted(): void
	{
		[$svc] = $this->viewService(['viewer' => true, 'analyst' => true], true);
		self::assertFalse($svc->mayViewResults($this->surveyWithVisibility('managers'), 'alice'));
		[$svc2] = $this->viewService(['viewer' => true, 'analyst' => true, 'moderator' => true, 'manager' => true], false);
		self::assertTrue($svc2->mayViewResults($this->surveyWithVisibility('managers'), 'alice'));
	}
}
