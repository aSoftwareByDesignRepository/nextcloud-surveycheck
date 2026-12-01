<?php
declare(strict_types=1);

namespace OCA\SurveyCheck\Tests\Unit\Service;

use OCA\SurveyCheck\Db\InvitationMapper;
use OCA\SurveyCheck\Db\Outbox;
use OCA\SurveyCheck\Service\MailSendService;
use OCA\SurveyCheck\Service\OptOutService;
use OCA\SurveyCheck\Service\OutboxService;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\Mail\IMailer;
use OCP\Mail\IMessage;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Mail pipeline contract: opt-out is honored AGAIN at send time, subjects
 * cannot inject headers, transient failures retry, missing recipients die
 * terminally instead of looping forever.
 */
final class MailSendServiceTest extends TestCase
{
	private function service(array $o): MailSendService
	{
		return new MailSendService(
			$o['mailer'] ?? $this->createMock(IMailer::class),
			$o['userManager'] ?? $this->createMock(IUserManager::class),
			$o['outbox'] ?? $this->createMock(OutboxService::class),
			$o['optOut'] ?? $this->optOut(false),
			$o['url'] ?? $this->createMock(IURLGenerator::class),
			$o['invitations'] ?? $this->createMock(InvitationMapper::class),
			$o['composer'] ?? $this->composer(),
			$o['logger'] ?? $this->createMock(LoggerInterface::class),
		);
	}

	private function composer(): \OCA\SurveyCheck\Service\MailComposerService
	{
		$composer = $this->createMock(\OCA\SurveyCheck\Service\MailComposerService::class);
		$composer->method('compose')->willReturn(['body' => 'body', 'html' => '<p>body</p>']);
		return $composer;
	}

	private function optOut(bool $suppressed): OptOutService
	{
		$optOut = $this->createMock(OptOutService::class);
		$optOut->method('isSuppressed')->willReturn($suppressed);
		return $optOut;
	}

	private function row(array $payload = [], string $email = 'a@x.de', int $attempts = 0): Outbox
	{
		$row = new Outbox();
		$row->setId(11);
		$row->setKind(OutboxService::KIND_INVITE);
		$row->setToEmail($email);
		$row->setPayloadJson((string)json_encode($payload));
		$row->setAttempts($attempts);
		return $row;
	}

	public function testMissingRecipientDiesTerminallyNotEndlessRetry(): void
	{
		$outbox = $this->createMock(OutboxService::class);
		$outbox->expects(self::once())->method('markFailed')
			->with(11, 'no_recipient', 99); // 99 ≥ MAX_ATTEMPTS → terminal
		$outbox->expects(self::never())->method('markSent');
		$result = $this->service(['outbox' => $outbox])->deliver($this->row([], ''));
		self::assertSame('failed', $result);
	}

	public function testOptOutBetweenEnqueueAndSendSuppresses(): void
	{
		// the double check: someone opted out after the mail was queued —
		// the send path must honor that, not just the enqueue path.
		$outbox = $this->createMock(OutboxService::class);
		$outbox->expects(self::once())->method('suppress')->with(11);
		$outbox->expects(self::never())->method('markSent');
		$mailer = $this->createMock(IMailer::class);
		$mailer->method('validateMailAddress')->willReturn(true);
		$mailer->expects(self::never())->method('send');
		$result = $this->service(['outbox' => $outbox, 'optOut' => $this->optOut(true), 'mailer' => $mailer])
			->deliver($this->row());
		self::assertSame('suppressed', $result);
	}

	public function testSubjectCannotInjectHeaders(): void
	{
		$mailer = $this->createMock(IMailer::class);
		$mailer->method('validateMailAddress')->willReturn(true);
		$message = $this->createMock(IMessage::class);
		$message->expects(self::once())->method('setSubject')
			->with(self::callback(static fn (string $s): bool =>
				!str_contains($s, "\r") && !str_contains($s, "\n")));
		$mailer->method('createMessage')->willReturn($message);

		$outbox = $this->createMock(OutboxService::class);
		$this->service(['mailer' => $mailer, 'outbox' => $outbox])
			->deliver($this->row(['subject' => "Hello\r\nBcc: evil@x.de"]));
	}

	public function testTransientFailureRetriesWithIncrementedAttempts(): void
	{
		$mailer = $this->createMock(IMailer::class);
		$mailer->method('validateMailAddress')->willReturn(true);
		$mailer->method('createMessage')->willReturn($this->createMock(IMessage::class));
		$mailer->method('send')->willThrowException(new \RuntimeException('smtp down'));

		$outbox = $this->createMock(OutboxService::class);
		$outbox->expects(self::once())->method('markFailed')
			->with(11, 'smtp down', 2 + 1); // attempts+1 — retry path, not terminal
		$outbox->expects(self::never())->method('markSent');

		$result = $this->service(['mailer' => $mailer, 'outbox' => $outbox])
			->deliver($this->row([], 'a@x.de', 2));
		self::assertSame('failed', $result);
	}

	public function testSuccessfulSendMarksSentAndClaimsInvitation(): void
	{
		$mailer = $this->createMock(IMailer::class);
		$mailer->method('validateMailAddress')->willReturn(true);
		$mailer->method('createMessage')->willReturn($this->createMock(IMessage::class));

		$outbox = $this->createMock(OutboxService::class);
		$outbox->expects(self::once())->method('markSent')->with(11);
		$invitations = $this->createMock(InvitationMapper::class);
		$invitations->expects(self::once())->method('claimSent')->with(42);

		$result = $this->service(['mailer' => $mailer, 'outbox' => $outbox, 'invitations' => $invitations])
			->deliver($this->row(['invitation_id' => 42]));
		self::assertSame('sent', $result);
	}

	public function testNonInviteKindsDoNotTouchInvitationRows(): void
	{
		$mailer = $this->createMock(IMailer::class);
		$mailer->method('validateMailAddress')->willReturn(true);
		$mailer->method('createMessage')->willReturn($this->createMock(IMessage::class));
		$invitations = $this->createMock(InvitationMapper::class);
		$invitations->expects(self::never())->method('claimSent');

		$row = $this->row(['invitation_id' => 42]);
		$row->setKind(OutboxService::KIND_REMINDER);
		$this->service(['mailer' => $mailer, 'invitations' => $invitations])->deliver($row);
	}
}
