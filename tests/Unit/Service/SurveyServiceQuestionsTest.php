<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\Tests\Unit\Service;

use OCA\SurveyCheck\Db\QuestionMapper;
use OCA\SurveyCheck\Db\Survey;
use OCA\SurveyCheck\Db\SurveyMapper;
use OCA\SurveyCheck\Exception\ValidationException;
use OCA\SurveyCheck\Service\AclService;
use OCA\SurveyCheck\Service\AuditService;
use OCA\SurveyCheck\Service\QuestionTypeRegistry;
use OCA\SurveyCheck\Service\RoleService;
use OCA\SurveyCheck\Service\SanitizeService;
use OCA\SurveyCheck\Service\SurveyService;
use OCP\IDBConnection;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Regression: saveQuestions must validate EVERY definition before touching
 * the table — a bad def mid-list previously left a half-written question
 * set (delete-then-validate without transaction).
 */
class SurveyServiceQuestionsTest extends TestCase
{
	private QuestionMapper&MockObject $questions;
	private IDBConnection&MockObject $db;
	private \OCA\SurveyCheck\Db\ThemeMapper&MockObject $themes;
	private SurveyService $svc;
	private SurveyMapper&MockObject $surveys;
	private \OCA\SurveyCheck\Service\ConfigService&MockObject $config;
	private ?Survey $currentSurvey = null;

	protected function setUp(): void
	{
		$this->questions = $this->createMock(QuestionMapper::class);
		$this->db = $this->createMock(IDBConnection::class);
		$this->surveys = $this->createMock(SurveyMapper::class);
		$this->surveys->method('findForUpdate')->willReturnCallback(fn(): ?Survey => $this->currentSurvey);
		$this->config = $this->createMock(\OCA\SurveyCheck\Service\ConfigService::class);
		$this->config->method('getBool')->willReturn(true);
		$this->svc = new SurveyService(
			$this->surveys,
			$this->questions,
			$this->createMock(AclService::class),
			$this->createMock(AuditService::class),
			new SanitizeService(),
			new QuestionTypeRegistry(new SanitizeService()),
			$this->createMock(RoleService::class),
			$this->db,
			$this->createMock(\OCA\SurveyCheck\Service\OptionService::class),
			$this->createMock(\OCA\SurveyCheck\Db\SvcOptionMapper::class),
			$this->themes = $this->createMock(\OCA\SurveyCheck\Db\ThemeMapper::class),
			$this->createMock(\OCA\SurveyCheck\Db\ParticipationMapper::class),
			$this->createMock(\OCA\SurveyCheck\Service\NotifyService::class),
			$this->config,
		);
	}

	private function draftSurvey(): Survey
	{
		$s = new Survey();
		$s->setId(7);
		$s->setStatus('draft');
		$s->setTier('confidential');
		$s->setResponseCount(0);
		$this->currentSurvey = $s;
		return $s;
	}

	public function testBadDefLeavesExistingQuestionsUntouched(): void
	{
		$this->questions->expects($this->never())->method('deleteForSurvey');
		$this->questions->expects($this->never())->method('insert');
		$this->db->expects($this->never())->method('beginTransaction');

		$this->expectException(ValidationException::class);
		$this->svc->saveQuestions($this->draftSurvey(), [
			['type' => 'single', 'title' => 'Q1', 'payload' => ['options' => [['text' => 'A'], ['text' => 'B']]]],
			['type' => 'not_a_type', 'title' => 'bad'],
		], 'owner');
	}

	public function testMissingTitleFailsBeforeAnyWrite(): void
	{
		$this->questions->expects($this->never())->method('deleteForSurvey');
		$this->expectException(ValidationException::class);
		$this->svc->saveQuestions($this->draftSurvey(), [
			['type' => 'single', 'title' => '', 'payload' => ['options' => [['text' => 'A'], ['text' => 'B']]]],
		], 'owner');
	}

	public function testValidBatchSwapsInsideTransaction(): void
	{
		$order = [];
		$this->db->expects($this->once())->method('beginTransaction')
			->willReturnCallback(static function () use (&$order): void {
				$order[] = 'begin';
			});
		$this->questions->expects($this->never())->method('deleteForSurvey');
		$this->questions->expects($this->exactly(2))->method('insert')
			->willReturnCallback(static function ($q) use (&$order) {
				$order[] = 'insert:' . $q->getType();
				return $q;
			});
		$this->db->expects($this->once())->method('commit')
			->willReturnCallback(static function () use (&$order): void {
				$order[] = 'commit';
			});
		$this->db->expects($this->never())->method('rollBack');

		$this->svc->saveQuestions($this->draftSurvey(), [
			['type' => 'single', 'title' => 'Q1', 'required' => true,
				'payload' => ['options' => [['text' => 'A'], ['text' => 'B']]]],
			['type' => 'text_short', 'title' => 'Q2', 'payload' => ['max_len' => 200]],
		], 'owner');

		// Writes happen inside the transaction, never before validation.
		$this->assertSame(['begin', 'insert:single', 'insert:text_short', 'commit'], $order);
	}

	public function testQuestionCountIsCappedBeforeAnyWrite(): void
	{
		$this->db->expects(self::never())->method('beginTransaction');
		$defs = array_fill(0, \OCA\SurveyCheck\Service\SurveyService::MAX_QUESTIONS_PER_SURVEY + 1,
			['type' => 'text_short', 'title' => 'Q', 'payload' => []]);
		try {
			$this->svc->saveQuestions($this->draftSurvey(), $defs, 'owner');
			self::fail('an oversized survey must be refused');
		} catch (ValidationException $e) {
			self::assertSame(['questions' => 'too_many'], $e->getFields());
		}
	}

	public function testInsertFailureRollsBack(): void
	{
		$this->questions->method('deleteForSurvey');
		$this->questions->method('insert')->willThrowException(new \RuntimeException('db gone'));
		$this->db->expects($this->once())->method('rollBack');
		$this->db->expects($this->never())->method('commit');

		$this->expectException(\RuntimeException::class);
		$this->svc->saveQuestions($this->draftSurvey(), [
			['type' => 'text_short', 'title' => 'Q', 'payload' => []],
		], 'owner');
	}

	public function testPublishingChecksQuestionsOnlyWhileHoldingTheSurveyLock(): void
	{
		$survey = $this->draftSurvey();
		$inTransaction = false;
		$this->db->expects(self::once())->method('beginTransaction')->willReturnCallback(static function () use (&$inTransaction): void {
			$inTransaction = true;
		});
		$this->questions->expects(self::once())->method('countForSurvey')->with(7)->willReturnCallback(static function () use (&$inTransaction): int {
			self::assertTrue($inTransaction);
			return 1;
		});
		$this->surveys->expects(self::once())->method('transitionStatus')->with(7, ['draft', 'scheduled'], 'open')->willReturn(1);
		$this->db->expects(self::once())->method('commit');
		$this->db->expects(self::never())->method('rollBack');
		$this->svc->publish($survey, 'owner');
	}

	public function testQuestionSaveCannotModifyASurveyAnsweredAfterResolution(): void
	{
		$stale = $this->draftSurvey();
		$fresh = clone $stale;
		$fresh->setStatus('open');
		$fresh->setResponseCount(1);
		$this->currentSurvey = $fresh;
		$this->db->expects(self::once())->method('rollBack');
		$this->db->expects(self::never())->method('commit');
		$this->questions->expects(self::never())->method('deleteForSurvey');
		$this->expectException(\OCA\SurveyCheck\Exception\DomainException::class);
		$this->svc->saveQuestions($stale, [['type' => 'text_short', 'title' => 'Changed']], 'owner');
	}

	public function testZeroResponseSurveyStaysEditableInPlaceWhileOpen(): void
	{
		// US-007 AC-2: zero responses ⇒ in-place edit, even while open.
		// US-003 AC-2: the row id is stable, so an in-flight draft stays mapped.
		$survey = $this->draftSurvey();
		$survey->setStatus('open');
		$existing = new \OCA\SurveyCheck\Db\Question();
		$existing->setId(99);
		$existing->setSurveyId(7);
		$existing->setType('text_short');
		$existing->setTitle('Before');
		$existing->setPayloadJson('{}');
		$this->questions->method('listForSurvey')->with(7)->willReturn([$existing]);
		$this->db->expects(self::once())->method('commit');
		$this->db->expects(self::never())->method('rollBack');
		$this->questions->expects(self::never())->method('deleteForSurvey');
		$this->questions->expects(self::never())->method('insert');
		$this->questions->expects(self::once())->method('update')
			->willReturnCallback(static function ($q) {
				self::assertSame(99, (int)$q->getId(), 'same row id');
				self::assertSame('Edited while open', $q->getTitle());
				return $q;
			});
		$saved = $this->svc->saveQuestions($survey,
			[['id' => 99, 'type' => 'text_short', 'title' => 'Edited while open']], 'owner');
		self::assertSame(7, (int)$saved->getId(), 'no clone is created without responses');
	}

	public function testUpdateRejectsDanglingThemeId(): void
	{
		$this->themes->method('find')->with(9999)->willReturn(null);
		try {
			$this->svc->update($this->draftSurvey(), ['theme_id' => 9999], 'owner');
			$this->fail('expected ValidationException');
		} catch (ValidationException $e) {
			$this->assertSame('theme_unknown', $e->getFields()['theme_id'] ?? null);
		}
	}

	public function testWidenVisibilityOnRespondedSurveyNeedsAck(): void
	{
		$survey = $this->draftSurvey();
		$survey->setResultsVisibility('owner');
		$survey->setResponseCount(3); // frozen

		$parts = $this->createMock(\OCA\SurveyCheck\Db\ParticipationMapper::class);
		$notify = $this->createMock(\OCA\SurveyCheck\Service\NotifyService::class);
		$svc = new SurveyService(
			$this->surveys, $this->questions,
			$this->createMock(AclService::class), $this->createMock(AuditService::class),
			new SanitizeService(), new QuestionTypeRegistry(new SanitizeService()),
			$this->createMock(RoleService::class), $this->db,
			$this->createMock(\OCA\SurveyCheck\Service\OptionService::class),
			$this->createMock(\OCA\SurveyCheck\Db\SvcOptionMapper::class),
			$this->themes, $parts, $notify, $this->config);

		// silent widen → refused (NN-07 "never silently", §3.2b re-announcement)
		try {
			$svc->update($survey, ['results_visibility' => 'managers'], 'owner');
			$this->fail('expected DomainException');
		} catch (\OCA\SurveyCheck\Exception\DomainException $e) {
			$this->assertSame('widen_requires_reannounce', $e->errorCode);
		}

		// explicit ack → widened + participants notified
		$parts->method('listForSurvey')->willReturn([]);
		$notify->expects($this->once())->method('pushMany')
			->with([], 'visibility_widened');
		$svc->update($survey, ['results_visibility' => 'managers', 'widen_ack' => true], 'owner');
		$this->assertSame('managers', $survey->getResultsVisibility());

		// narrowing always refused, even with ack
		try {
			$svc->update($survey, ['results_visibility' => 'owner', 'widen_ack' => true], 'owner');
			$this->fail('expected DomainException');
		} catch (\OCA\SurveyCheck\Exception\DomainException $e) {
			$this->assertSame('immutable_after_responses', $e->errorCode);
		}
	}

	public function testIdentifiedTierIsRefusedWhenInstanceModeIsDisabled(): void
	{
		$config = $this->createMock(\OCA\SurveyCheck\Service\ConfigService::class);
		$config->method('getBool')->with('identified_mode')->willReturn(false);
		$svc = new SurveyService(
			$this->surveys, $this->questions,
			$this->createMock(AclService::class), $this->createMock(AuditService::class),
			new SanitizeService(), new QuestionTypeRegistry(new SanitizeService()),
			$this->createMock(RoleService::class), $this->db,
			$this->createMock(\OCA\SurveyCheck\Service\OptionService::class),
			$this->createMock(\OCA\SurveyCheck\Db\SvcOptionMapper::class),
			$this->themes,
			$this->createMock(\OCA\SurveyCheck\Db\ParticipationMapper::class),
			$this->createMock(\OCA\SurveyCheck\Service\NotifyService::class), $config);

		$survey = $this->draftSurvey();
		try {
			$svc->update($survey, ['tier' => 'identified'], 'owner');
			self::fail('identified tier must be refused when disabled');
		} catch (ValidationException $e) {
			self::assertSame('identified_mode_disabled', $e->getErrorCode());
			self::assertSame(['tier' => 'identified_mode_disabled'], $e->getFields());
		}

		$survey->setTier('identified');
		$this->questions->method('countForSurvey')->willReturn(1);
		try {
			$svc->publish($survey, 'owner');
			self::fail('publishing an identified survey must be refused when disabled');
		} catch (ValidationException $e) {
			self::assertSame('identified_mode_disabled', $e->getErrorCode());
		}
	}

	public function testFormEncodedFalseDoesNotEnableSettings(): void
	{
		$survey = $this->draftSurvey();
		$saved = $this->svc->update($survey, ['allow_change' => 'false', 'one_response' => '0',
			'send_copy' => 'false', 'ai_allowed' => 'false'], 'owner');
		self::assertSame(0, $saved->getAllowChange());
		self::assertSame(0, $saved->getOneResponse());
		self::assertSame(0, $saved->getSendCopy());
		self::assertSame(0, $saved->getAiAllowed());
		self::assertNull($saved->getAiAckAt());
	}

	public function testFormEncodedTrueEnablesSettingsAndRecordsAiAcknowledgement(): void
	{
		$saved = $this->svc->update($this->draftSurvey(), ['allow_change' => 'true', 'one_response' => '1',
			'send_copy' => 'true', 'ai_allowed' => 'true'], 'owner');
		self::assertSame(1, $saved->getAllowChange());
		self::assertSame(1, $saved->getOneResponse());
		self::assertSame(1, $saved->getSendCopy());
		self::assertSame(1, $saved->getAiAllowed());
		self::assertSame('owner', $saved->getAiAckUid());
		self::assertInstanceOf(\DateTime::class, $saved->getAiAckAt());
	}

	public function testAnonymousTierCannotKeepCopyOfAnswersEnabled(): void
	{
		// US-009 AC-2: no identity exists to send a copy to under anonymous.
		$survey = $this->draftSurvey();
		$survey->setTier('anonymous');
		$saved = $this->svc->update($survey, ['tier' => 'anonymous', 'send_copy' => 'true'], 'owner');
		self::assertSame(0, $saved->getSendCopy());
	}

	public function testInvalidBooleanFailsBeforeStartingATransaction(): void
	{
		$this->db->expects(self::never())->method('beginTransaction');
		$this->surveys->expects(self::never())->method('update');
		$this->expectException(ValidationException::class);
		$this->svc->update($this->draftSurvey(), ['send_copy' => 'sometimes'], 'owner');
	}

	public function testFirstResponseRefusesTierRelaxationEvenWhenTheCallerHasAStaleSurvey(): void
	{
		$stale = $this->draftSurvey();
		$stale->setTier('anonymous');
		$fresh = clone $stale;
		$fresh->setResponseCount(1);
		$this->currentSurvey = $fresh;
		$this->db->expects(self::once())->method('beginTransaction');
		$this->db->expects(self::once())->method('rollBack');
		$this->db->expects(self::never())->method('commit');
		$this->surveys->expects(self::never())->method('update');
		try {
			$this->svc->update($stale, ['tier' => 'identified'], 'owner');
			self::fail('A stale zero-response snapshot must not bypass the tier freeze.');
		} catch (\OCA\SurveyCheck\Exception\DomainException $error) {
			self::assertSame('immutable_after_responses', $error->errorCode);
		}
	}

	public function testFirstResponseStillAllowsTierTighteningForNewJoins(): void
	{
		$stale = $this->draftSurvey();
		$stale->setTier('identified');
		$fresh = clone $stale;
		$fresh->setResponseCount(1);
		$this->currentSurvey = $fresh;
		$this->surveys->expects(self::once())->method('update')->with($fresh)->willReturn($fresh);
		$this->db->expects(self::once())->method('commit');
		$this->db->expects(self::never())->method('rollBack');

		$saved = $this->svc->update($stale, ['tier' => 'anonymous'], 'owner');
		self::assertSame('anonymous', $saved->getTier());
	}

	public function testUpdatingTitlePreservesConcurrentSettingsChanges(): void
	{
		$stale = $this->draftSurvey();
		$stale->setAllowChange(0);
		$fresh = clone $stale;
		$fresh->setAllowChange(1);
		$this->currentSurvey = $fresh;
		$this->surveys->expects(self::once())->method('update')->with($fresh)->willReturn($fresh);
		$this->db->expects(self::once())->method('commit');
		$this->db->expects(self::never())->method('rollBack');
		$saved = $this->svc->update($stale, ['title' => 'Updated'], 'owner');
		self::assertSame(1, $saved->getAllowChange());
		self::assertSame('Updated', $saved->getTitle());
	}

	public function testUpdateAcceptsExistingThemeAndClearsOnNull(): void
	{
		$theme = new \OCA\SurveyCheck\Db\Theme();
		$theme->setId(3);
		$this->themes->method('find')->willReturnMap([[3, $theme]]);

		$survey = $this->draftSurvey();
		$this->svc->update($survey, ['theme_id' => 3], 'owner');
		$this->assertSame(3, $survey->getThemeId());

		$this->svc->update($survey, ['theme_id' => null], 'owner');
		$this->assertNull($survey->getThemeId());
	}
}
