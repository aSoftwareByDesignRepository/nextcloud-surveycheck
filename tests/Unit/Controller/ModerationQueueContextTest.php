<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\Tests\Unit\Controller;

use OCA\SurveyCheck\Controller\ModerationApiController;
use OCA\SurveyCheck\Db\Question;
use OCA\SurveyCheck\Db\QuestionMapper;
use OCA\SurveyCheck\Db\Survey;
use OCA\SurveyCheck\Db\SvcOption;
use OCA\SurveyCheck\Db\SvcOptionMapper;
use OCA\SurveyCheck\Service\OptionService;
use OCA\SurveyCheck\Service\SurveyService;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;

/**
 * UXC-4: a queued suggestion is an informed decision surface. The queue
 * carries the question title (context) and never respondent identity
 * (anonymity default, §10.8/NN-13).
 */
final class ModerationQueueContextTest extends TestCase
{
	public function testQueueCarriesQuestionContextAndNoSuggesterIdentity(): void
	{
		$survey = new Survey();
		$survey->setId(3);
		$survey->setTitle('Pulse');

		$question = new Question();
		$question->setId(11);
		$question->setSurveyId(3);
		$question->setTitle('Which improvement matters?');

		$option = new SvcOption();
		$option->setId(99);
		$option->setQuestionId(11);
		$option->setText('Better coffee');
		$option->setStatus('pending');
		$option->setPinned(0);
		$option->setCreatedAt(new \DateTime('2026-12-18 10:00:00', new \DateTimeZone('UTC')));

		$request = $this->createMock(IRequest::class);
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('owner');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$surveys = $this->createMock(SurveyService::class);
		$surveys->method('findForUser')->willReturn($survey);
		$questions = $this->createMock(QuestionMapper::class);
		$questions->method('listForSurvey')->willReturn([$question]);
		$optionMapper = $this->createMock(SvcOptionMapper::class);
		$optionMapper->method('listPendingForSurvey')->willReturn([$option]);
		$optionMapper->method('listApprovedForSurvey')->willReturn([]);

		$controller = new ModerationApiController('surveycheck', $request, $session, $surveys,
			$this->createMock(OptionService::class), $optionMapper, $questions);
		$data = $controller->queue(3)->getData();

		self::assertSame('Which improvement matters?', $data['queue'][0]['question']);
		self::assertArrayNotHasKey('suggester', $data['queue'][0]);
		self::assertArrayNotHasKey('email', $data['queue'][0]);
	}
}
