<?php

declare(strict_types=1);

namespace OCA\SurveyCheck\Tests\Integration;

use OCA\SurveyCheck\Controller\AnswerApiController;
use OCA\SurveyCheck\Db\DraftMapper;
use OCA\SurveyCheck\Db\Participation;
use OCA\SurveyCheck\Db\ParticipationMapper;
use OCA\SurveyCheck\Db\Survey;
use OCA\SurveyCheck\Db\SurveyMapper;
use OCA\SurveyCheck\Service\ParticipationService;
use OCA\SurveyCheck\Service\RoleService;
use OCA\SurveyCheck\Service\SurveyService;
use OCP\IDBConnection;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;

final class AnswerDraftPrivacyTest extends TestCase
{
	private array $dependencies = [];
	private AnswerApiController $controller;
	private Survey $survey;
	private Participation $participation;

	protected function setUp(): void
	{
		if (!class_exists(\OC::class) || \OC::$server === null) {
			self::markTestSkipped('Requires the Nextcloud template runtime.');
		}
		$args = [];
		foreach ((new \ReflectionClass(AnswerApiController::class))->getConstructor()->getParameters() as $parameter) {
			$type = $parameter->getType()->getName();
			$args[] = $type === 'string' ? 'surveycheck' : $this->dependency($type);
		}
		$this->controller = new AnswerApiController(...$args);
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('u1');
		$this->dependency(IUserSession::class)->method('getUser')->willReturn($user);
		$this->dependency(RoleService::class)->method('mayEnter')->willReturn(true);
		$this->dependency(ParticipationService::class)->method('respondentKey')->willReturn('key');
		$this->survey = new Survey();
		$this->survey->setId(7);
		$this->survey->setTier('identified');
		$this->participation = new Participation();
		$this->participation->setId(5);
		$this->participation->setSurveyId(7);
		$this->participation->setRespondentUid('u1');
		$this->participation->setRespondentKey('key');
		$this->participation->setStatus('pending');
		$this->dependency(ParticipationMapper::class)->method('find')->with(5)->willReturn($this->participation);
		$this->dependency(SurveyService::class)->method('findOrFail')->willReturn($this->survey);
	}

	public function testAnonymousDraftSaveIsRejectedBeforeAnyDraftRowExists(): void
	{
		$this->survey->setTier('anonymous');
		$this->dependency(DraftMapper::class)->expects(self::never())->method('findByKey');
		$this->dependency(IDBConnection::class)->expects(self::never())->method('beginTransaction');
		$response = $this->controller->saveDraft(5);
		self::assertSame(409, $response->getStatus());
		self::assertSame('draft_not_available', $response->getData()['error']);
	}

	public function testAnonymousShowNeverReadsADraftRow(): void
	{
		$this->survey->setTier('anonymous');
		$this->dependency(DraftMapper::class)->expects(self::never())->method('findByKey');
		$this->dependency(\OCA\SurveyCheck\Db\QuestionMapper::class)->method('listForSurvey')->willReturn([]);
		$response = $this->controller->show(5);
		self::assertTrue($response->getData()['success']);
		self::assertNull($response->getData()['answer']['draft']);
	}

	public function testLateAutosaveAfterASubmitCannotResurrectTheDraft(): void
	{
		$db = $this->dependency(IDBConnection::class);
		$db->expects(self::once())->method('beginTransaction');
		$db->expects(self::once())->method('rollBack');
		$db->expects(self::never())->method('commit');
		$this->dependency(IRequest::class)->method('getParam')->willReturn(['11' => 'x']);
		$this->dependency(SurveyMapper::class)->expects(self::once())->method('findForUpdate')->with(7)->willReturn($this->survey);
		$answered = clone $this->participation;
		$answered->setStatus('answered');
		$this->dependency(ParticipationMapper::class)->expects(self::once())->method('findForUpdate')->with(5)->willReturn($answered);
		$this->dependency(DraftMapper::class)->expects(self::never())->method('insert');
		$response = $this->controller->saveDraft(5);
		self::assertSame(409, $response->getStatus());
		self::assertSame('already_answered', $response->getData()['error']);
	}

	public function testDeclineDeletesTheDraftInsideOneLockedTransaction(): void
	{
		$db = $this->dependency(IDBConnection::class);
		$db->expects(self::once())->method('beginTransaction');
		$db->expects(self::once())->method('commit');
		$order = [];
		$this->dependency(SurveyMapper::class)->expects(self::once())->method('findForUpdate')
			->willReturnCallback(function () use (&$order) { $order[] = 'survey'; return $this->survey; });
		$this->dependency(ParticipationMapper::class)->expects(self::once())->method('findForUpdate')
			->willReturnCallback(function () use (&$order) { $order[] = 'participation'; return $this->participation; });
		$this->dependency(ParticipationMapper::class)->expects(self::once())->method('markDeclined')->willReturn(1);
		$this->dependency(DraftMapper::class)->expects(self::once())->method('deleteByKey')->with(7, 'key');
		$response = $this->controller->decline(5);
		self::assertTrue($response->getData()['declined']);
		self::assertSame(['survey', 'participation'], $order);
	}

	private function dependency(string $class): \PHPUnit\Framework\MockObject\MockObject
	{
		return $this->dependencies[$class] ??= $this->createMock($class);
	}
}
