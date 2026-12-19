<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\Tests\Unit\Controller;

use OCA\SurveyCheck\Controller\PreviewApiController;
use OCA\SurveyCheck\Db\QuestionMapper;
use OCA\SurveyCheck\Db\Survey;
use OCA\SurveyCheck\Db\SvcOptionMapper;
use OCA\SurveyCheck\Service\ConfigService;
use OCA\SurveyCheck\Service\ExportService;
use OCA\SurveyCheck\Service\LicenseService;
use OCA\SurveyCheck\Service\MailComposerService;
use OCA\SurveyCheck\Service\SurveyService;
use OCA\SurveyCheck\Service\ThemeService;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;

/**
 * US-072 AC-2: the preview pipeline resolves the real theme, renders the real
 * mail, and never bypasses the board-report license gate (the export's gate).
 */
final class PreviewApiControllerTest extends TestCase
{
	private const TOKENS = [
		'bg' => '#0b1220', 'surface' => '#131c30', 'text' => '#f4f7fb',
		'muted' => '#b8c4d6', 'primary' => '#7ab3ff', 'on_primary' => '#0b1220',
		'border' => '#2a3a57', 'accent' => '#7ab3ff', 'danger' => '#ff8a8a',
		'danger_text' => '#0b1220', 'radius' => '10px', 'font' => 'system',
	];

	private function survey(): Survey
	{
		$s = new Survey();
		$s->setId(5);
		$s->setTitle('Theme preview');
		$s->setTier('identified');
		return $s;
	}

	/**
	 * @param array<string,bool> $modes
	 */
	private function controller(string $mode, bool $reportLicensed,
		bool $withMail = true, ?ExportService $exports = null): PreviewApiController
	{
		$survey = $this->survey();
		$request = $this->createMock(IRequest::class);
		$request->method('getParam')->willReturnCallback(
			static fn (string $name, mixed $default = null): mixed => $name === 'mode' ? $mode : $default);
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('manager');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$surveys = $this->createMock(SurveyService::class);
		$surveys->method('findForUser')->willReturn($survey);
		$questions = $this->createMock(QuestionMapper::class);
		$questions->method('listForSurvey')->willReturn([]);
		$config = $this->createMock(ConfigService::class);
		$config->method('getBool')->willReturn(true);
		$themes = $this->createMock(ThemeService::class);
		$themes->method('resolve')->willReturn(['source' => 'survey:3', 'tokens' => self::TOKENS]);
		$mail = $this->createMock(MailComposerService::class);
		if ($withMail) {
			$mail->method('compose')->willReturn([
				'body' => 'Invitation: Theme preview',
				'html' => '<!doctype html><html><body><h1>Theme preview</h1><a href="https://nc/i/X">Open survey</a></body></html>',
			]);
		}
		$exports = $exports ?? $this->createMock(ExportService::class);
		$license = $this->createMock(LicenseService::class);
		$license->method('allows')
			->willReturnCallback(static fn (string $cap): bool => $reportLicensed && $cap === LicenseService::CAP_REPORTS);
		$url = $this->createMock(IURLGenerator::class);
		$url->method('linkToRouteAbsolute')->willReturn('https://nc/index.php/apps/surveycheck/i/PREVIEW');
		return new PreviewApiController('surveycheck', $request, $session, $surveys, $questions,
			$this->createMock(SvcOptionMapper::class), $config, $themes, $mail, $exports, $license, $url);
	}

	public function testUnlicensedPreviewNeverRendersTheBoardReport(): void
	{
		$exports = $this->createMock(ExportService::class);
		$exports->expects($this->never())->method('renderBoardReport');
		$data = $this->controller('invited', false, true, $exports)->show(5)->getData();
		self::assertSame(['available' => false, 'reason' => 'license_required'], $data['preview']['report']);
	}

	public function testLicensedPreviewRendersTheRealPdf(): void
	{
		$exports = $this->createMock(ExportService::class);
		$exports->expects($this->once())->method('renderBoardReport')
			->willReturn("%PDF-1.4 preview");
		$data = $this->controller('invited', true, true, $exports)->show(5)->getData();
		$report = $data['preview']['report'];
		self::assertTrue($report['available']);
		self::assertSame('%PDF-1.4 preview', base64_decode($report['pdf_base64'], true));
	}

	public function testInvitedPreviewCarriesTheThemedMailAndResolvedTheme(): void
	{
		$data = $this->controller('invited', false)->show(5)->getData();
		self::assertSame('#7ab3ff', $data['preview']['theme']['tokens']['primary']);
		self::assertStringContainsString('Open survey', $data['preview']['mail']['html']);
	}

	public function testInternalPreviewStaysUnthemedAndHasNoMail(): void
	{
		$data = $this->controller('internal', false)->show(5)->getData();
		self::assertSame([], $data['preview']['theme']['tokens'], 'in-app chrome is never themed');
		self::assertNull($data['preview']['mail']);
	}
}
