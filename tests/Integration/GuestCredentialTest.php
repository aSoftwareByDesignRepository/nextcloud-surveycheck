<?php

declare(strict_types=1);

namespace OCA\SurveyCheck\Tests\Integration;

use OCA\SurveyCheck\Controller\PublicController;
use OCA\SurveyCheck\Db\Invitation;
use OCA\SurveyCheck\Db\InvitationMapper;
use OCA\SurveyCheck\Db\ShareLink;
use OCA\SurveyCheck\Db\ShareLinkMapper;
use OCA\SurveyCheck\Db\Survey;
use OCA\SurveyCheck\Db\SurveyMapper;
use OCA\SurveyCheck\Db\SvcOption;
use OCA\SurveyCheck\Service\ConfigService;
use OCA\SurveyCheck\Service\OptionService;
use OCA\SurveyCheck\Service\OptOutService;
use OCA\SurveyCheck\Service\SubmissionService;
use OCA\SurveyCheck\Service\TokenService;
use PHPUnit\Framework\TestCase;

final class GuestCredentialTest extends TestCase
{
	private array $dependencies = [];
	private PublicController $controller;
	private Survey $survey;
	private Invitation $invitation;

	protected function setUp(): void
	{
		if (!class_exists(\OC::class) || \OC::$server === null) {
			self::markTestSkipped('Requires the Nextcloud template runtime.');
		}
		$args = [];
		foreach ((new \ReflectionClass(PublicController::class))->getConstructor()->getParameters() as $parameter) {
			$type = $parameter->getType()->getName();
			$args[] = $type === 'string' ? 'surveycheck' : $this->dependency($type);
		}
		$this->controller = new PublicController(...$args);
		$this->survey = new Survey();
		$this->survey->setId(7);
		$this->survey->setTitle('Survey');
		$this->survey->setStatus('open');
		$this->survey->setTier('anonymous');
		$this->survey->setAllowChange(0);
		$this->invitation = new Invitation();
		$this->invitation->setId(5);
		$this->invitation->setSurveyId(7);
		$this->invitation->setEmail('recipient@example.invalid');
		$this->invitation->setEmailNorm('recipient@example.invalid');
		$this->invitation->setStatus('sent');
		$this->dependency(TokenService::class)->method('hash')->willReturn('credential');
		$this->dependency(InvitationMapper::class)->method('findByTokenHash')->willReturn($this->invitation);
		$this->dependency(SurveyMapper::class)->method('find')->willReturn($this->survey);
		$this->dependency(SubmissionService::class)->expects(self::never())->method('submit');
	}

	public function testUS050DisabledExternalInvitesRejectPreviouslyIssuedLinks(): void
	{
		$this->dependency(ConfigService::class)->method('getBool')->willReturn(false);
		$response = $this->controller->showInvitation('token');
		self::assertSame(404, $response->getStatus());
		self::assertSame('guest-notfound', $response->getTemplateName());
	}

	public function testRevokedAndDeclinedInvitationsHaveTheSameNotFoundSurface(): void
	{
		$this->dependency(ConfigService::class)->method('getBool')->willReturn(true);
		foreach (['revoked', 'declined', 'skipped_closed', 'send_failed'] as $status) {
			$this->invitation->setStatus($status);
			$response = $this->controller->showInvitation('token');
			self::assertSame(404, $response->getStatus(), $status);
			self::assertSame('guest-notfound', $response->getTemplateName(), $status);
		}
	}

	public function testUS030UsedInvitationWithoutAmendmentRendersAnswered(): void
	{
		$this->dependency(ConfigService::class)->method('getBool')->willReturn(true);
		$this->invitation->setStatus('answered');
		self::assertSame('guest-already', $this->controller->showInvitation('token')->getTemplateName());
	}

	public function testUS062UsedInvitationWithAmendmentRendersTheBallot(): void
	{
		$this->dependency(ConfigService::class)->method('getBool')->willReturn(true);
		$this->invitation->setStatus('answered');
		$this->survey->setAllowChange(1);
		self::assertSame('guest-ballot', $this->controller->showInvitation('token')->getTemplateName());
	}

	public function testUnsubscribeLinkOnlyRendersConfirmation(): void
	{
		$this->dependency(ConfigService::class)->method('getBool')->willReturn(false);
		$this->survey->setStatus('closed');
		// GET must stay inert: mail scanners fetch every link in a message.
		$this->dependency(OptOutService::class)->expects(self::never())->method('suppress');
		self::assertSame('guest-unsubscribe-confirm',
			$this->controller->unsubscribe('token')->getTemplateName());
	}

	public function testConfirmedUnsubscribeSuppressesEvenWhenDeliveryIsDisabledAndSurveyClosed(): void
	{
		$this->dependency(ConfigService::class)->method('getBool')->willReturn(false);
		$this->survey->setStatus('closed');
		$this->dependency(OptOutService::class)->expects(self::once())->method('suppress')
			->with('recipient@example.invalid', OptOutService::SCOPE_INSTANCE, null, 'unsubscribe');
		self::assertSame('guest-unsubscribed',
			$this->controller->confirmUnsubscribe('token')->getTemplateName());
	}

	public function testExpiredCodeEntryLinkCannotMintABallotForm(): void
	{
		$link = new ShareLink();
		$link->setSurveyId(7);
		$link->setExpiresAt(new \DateTime('yesterday'));
		$this->dependency(ShareLinkMapper::class)->method('findByTokenHash')->willReturn($link);
		$response = $this->controller->codeEntry('token');
		self::assertSame(404, $response->getStatus());
		self::assertSame('guest-notfound', $response->getTemplateName());
	}

	public function testEmailLinkOnlyOpensAPrefilledBallotAndCannotCastAVote(): void
	{
		$this->dependency(ConfigService::class)->method('getBool')->willReturn(true);
		$q = new \OCA\SurveyCheck\Db\Question();
		$q->setId(11);
		$q->setType('single');
		$q->setTitle('Pick one');
		$q->setPayloadJson('{"options":[{"id":"7","text":"Yes"}]}');
		$this->dependency(\OCA\SurveyCheck\Db\QuestionMapper::class)->method('listForSurvey')->willReturn([$q]);
		$this->dependency(\OCA\SurveyCheck\Service\QuestionTypeRegistry::class)->expects(self::once())->method('normalizeAnswer')
			->with('single', ['option_id' => '7'], ['options' => [['id' => '7', 'text' => 'Yes']]], [])
			->willReturn(['option_id' => '7', 'v' => 1]);
		$this->dependency(\OCA\SurveyCheck\Service\FormTokenService::class)->method('mint')->willReturn('confirmation-token');
		$response = $this->controller->voteOneTap('token', '7');
		self::assertSame('guest-ballot', $response->getTemplateName());
		self::assertSame('confirmation-token', $response->getParams()['form_token']);
		self::assertSame('7', $response->getParams()['initial_answers'][11]['option_id']);
		self::assertTrue($response->getParams()['prefilled_vote']);
	}

	public function testSelectedEmailOptionAcceptsTheFormsEmptyOtherTextField(): void
	{
		$registry = new \OCA\SurveyCheck\Service\QuestionTypeRegistry(new \OCA\SurveyCheck\Service\SanitizeService());
		try {
			$answer = $registry->normalizeAnswer('single', ['option_id' => '7', 'other' => ''],
				['options' => [['id' => '7', 'text' => 'Yes']], 'other_free_text' => true]);
		} catch (\OCA\SurveyCheck\Exception\ValidationException $error) {
			self::fail('An empty optional text control must not invalidate a selected choice: ' . $error->getErrorCode());
		}
		self::assertSame(['option_id' => '7', 'v' => 1], $answer);
	}

	public function testEmailSelectionsRenderAsNativeCheckedControlsWithoutJavaScript(): void
	{
		if (!function_exists('p')) {
			require_once dirname(__DIR__) . '/Support/template-functions.php';
		}
		$l = $this->dependency(\OCP\IL10N::class);
		$l->method('t')->willReturnCallback(static fn(string $text): string => $text);
		$options = [['id' => '7', 'text' => 'Yes'], ['id' => '8', 'text' => 'No']];
		foreach ([['single', 'radio'], ['single', 'dropdown'], ['suggest_choice', 'checkbox']] as [$type, $render]) {
			$_ = ['questions' => [['id' => 11, 'type' => $type, 'title' => 'A <test>', 'required' => true,
				'payload' => ['options' => $options, 'render' => $render], 'approved_options' => $options]],
				'initial_answers' => [11 => $type === 'single' ? ['option_id' => '7'] : ['option_ids' => ['7']]]];
			ob_start();
			try {
				include dirname(__DIR__, 2) . '/templates/guest-questions.php';
				$html = (string)ob_get_contents();
			} finally {
				ob_end_clean();
			}
			$dom = new \DOMDocument();
			$dom->loadHTML($html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
			$nodes = (new \DOMXPath($dom))->query('//*[@checked or @selected]');
			self::assertSame(1, $nodes->length, $type . ':' . $render);
			self::assertSame('7', $nodes->item(0)->getAttribute('value'));
			self::assertStringContainsString('A &lt;test&gt;', $html);
		}
	}

	public function testInvitationBallotUsesCredentialScopedBallotOrder(): void
	{
		$this->dependency(ConfigService::class)->method('getBool')->willReturn(true);
		$q = new \OCA\SurveyCheck\Db\Question();
		$q->setId(11);
		$q->setSurveyId(7);
		$q->setType('suggest_choice');
		$q->setTitle('Ideas');
		$q->setRequired(1);
		$q->setPayloadJson('{"suggest":{"vote_mode":"single","pin_seed":true}}');
		$this->dependency(\OCA\SurveyCheck\Db\QuestionMapper::class)->method('listForSurvey')->willReturn([$q]);

		$seed = new SvcOption();
		$seed->setId(7);
		$seed->setQuestionId(11);
		$seed->setSource('seed');
		$seed->setText('Organizer seed');
		$seed->setStatus('approved');
		$seed->setPinned(0);
		$seed->setOrd(0);
		$suggested = new SvcOption();
		$suggested->setId(8);
		$suggested->setQuestionId(11);
		$suggested->setSource('suggested');
		$suggested->setText('Respondent idea');
		$suggested->setStatus('approved');
		$suggested->setPinned(0);
		$suggested->setOrd(0);
		$this->dependency(OptionService::class)->expects(self::once())->method('ballotOrder')
			->with($q, 'invite|credential', true)
			->willReturn([$seed, $suggested]);
		$this->dependency(\OCA\SurveyCheck\Service\FormTokenService::class)->method('mint')->willReturn('form-token');

		$response = $this->controller->showInvitation('token');
		$options = $response->getParams()['questions'][0]['approved_options'];
		self::assertSame([7, 8], array_column($options, 'id'));
		self::assertTrue($options[0]['organizer_set']);
		self::assertTrue($options[0]['pinned']); // effective pin, including legacy pinned=0 seed rows
		self::assertFalse($options[1]['organizer_set']);
		self::assertFalse($options[1]['pinned']);
	}

	public function testSuggestChoiceSingleRendersRadioAndDeclaresOrganizerSeedsWithoutJavaScript(): void
	{
		if (!function_exists('p')) {
			require_once dirname(__DIR__) . '/Support/template-functions.php';
		}
		$l = $this->dependency(\OCP\IL10N::class);
		$l->method('t')->willReturnCallback(static fn(string $text): string => $text);
		$_ = ['questions' => [[
			'id' => 11,
			'type' => 'suggest_choice',
			'title' => 'Ideas',
			'required' => true,
			'payload' => ['suggest' => ['vote_mode' => 'single']],
			'approved_options' => [
				['id' => '7', 'text' => 'https://example.invalid/<b>seed</b>', 'organizer_set' => true],
				['id' => '8', 'text' => 'Respondent idea', 'organizer_set' => false],
			],
		]], 'initial_answers' => []];
		ob_start();
		try {
			include dirname(__DIR__, 2) . '/templates/guest-questions.php';
			$html = (string)ob_get_contents();
		} finally {
			ob_end_clean();
		}

		$dom = new \DOMDocument();
		$dom->loadHTML($html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
		$xpath = new \DOMXPath($dom);
		$radios = $xpath->query('//input[@type="radio"]');
		self::assertSame(2, $radios->length);
		self::assertSame(0, $xpath->query('//input[@type="checkbox"]')->length);
		self::assertSame('answers[11][option_ids][]', $radios->item(0)->getAttribute('name'));
		self::assertTrue($radios->item(0)->hasAttribute('required'));
		self::assertStringContainsString('Set by the organizer', $html);
		self::assertStringContainsString('https://example.invalid/&lt;b&gt;seed&lt;/b&gt;', $html);
		self::assertStringNotContainsString('<a ', $html);
	}

	private function dependency(string $class): \PHPUnit\Framework\MockObject\MockObject
	{
		return $this->dependencies[$class] ??= $this->createMock($class);
	}
}
