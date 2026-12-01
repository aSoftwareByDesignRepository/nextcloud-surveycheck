<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\Service;

use OCA\SurveyCheck\Db\Outbox;
use OCP\IUserManager;
use OCP\Mail\IMailer;
use OCP\Mail\IMessage;
use OCP\IURLGenerator;
use OCA\SurveyCheck\Db\InvitationMapper;
use Psr\Log\LoggerInterface;

/**
 * Sends claimed outbox rows via IMailer (spec §11.5). Opt-out is checked
 * AGAIN at send time — suppression between enqueue and send still wins.
 * All outgoing bodies render escaped (mail-escaping lesson).
 */
class MailSendService
{
	public function __construct(
		private readonly IMailer $mailer,
		private readonly IUserManager $userManager,
		private readonly OutboxService $outbox,
		private readonly OptOutService $optOut,
		private readonly IURLGenerator $urlGenerator,
		private readonly InvitationMapper $invitations,
		private readonly MailComposerService $composer,
		private readonly LoggerInterface $logger,
	) {
	}

	/**
	 * Deliver one claimed row. Returns 'sent'|'suppressed'|'failed'.
	 */
	public function deliver(Outbox $row): string
	{
		$payload = json_decode((string)$row->getPayloadJson(), true) ?: [];
		$email = $row->getToEmail() ?? '';
		if ($email === '' && $row->getToUid() !== null) {
			$user = $this->userManager->get($row->getToUid());
			$email = $user !== null ? (string)$user->getEMailAddress() : '';
		}
		if ($email === '' || !$this->mailer->validateMailAddress($email)) {
			$this->outbox->markFailed((int)$row->getId(), 'no_recipient', 99);
			return 'failed';
		}
		$surveyId = $row->getSurveyId() ?? 0;
		if ($this->optOut->isSuppressed($email, $surveyId)) {
			$this->outbox->suppress((int)$row->getId());
			return 'suppressed';
		}
		try {
			$message = $this->mailer->createMessage();
			$message->setTo([$email => $email]);
			// Subject must be a single line — strip CR/LF (header injection).
			$message->setSubject(str_replace(["\r", "\n"], ' ',
				(string)($payload['subject'] ?? 'SurveyCheck')));
			$message->setFrom(['surveycheck@' . $this->instanceHost() => 'SurveyCheck']);
			$composed = $this->composer->compose((string)$row->getKind(), $payload, $email);
			$message->setPlainBody($composed['body']);
			$message->setHtmlBody($composed['html']);
			$this->mailer->send($message);
		} catch (\Throwable $e) {
			$this->logger->warning('surveycheck mail failed', ['error' => $e->getMessage()]);
			$this->outbox->markFailed((int)$row->getId(), $e->getMessage(), $row->getAttempts() + 1);
			return 'failed';
		}
		$this->outbox->markSent((int)$row->getId());
		$invId = (int)($payload['invitation_id'] ?? 0);
		if ($row->getKind() === OutboxService::KIND_INVITE && $invId > 0) {
			$this->invitations->claimSent($invId, new \DateTime('now', new \DateTimeZone('UTC')));
		}
		return 'sent';
	}

	private function instanceHost(): string
	{
		$host = parse_url($this->urlGenerator->getAbsoluteURL('/'), PHP_URL_HOST);
		return is_string($host) && $host !== '' ? $host : 'localhost';
	}
}
