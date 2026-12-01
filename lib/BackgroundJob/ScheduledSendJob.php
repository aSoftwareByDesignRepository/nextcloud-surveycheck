<?php

declare(strict_types=1);

namespace OCA\SurveyCheck\BackgroundJob;

use OCA\SurveyCheck\Db\InvitationMapper;
use OCA\SurveyCheck\Db\SurveyMapper;
use OCA\SurveyCheck\Service\AuditService;
use OCA\SurveyCheck\Service\OutboxService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use OCP\IURLGenerator;

/**
 * Deferred sendouts (spec §10.5e): invitations with send_after ≤ now are
 * queued into the outbox — claim-after-delivery. A scheduled send
 * arriving on an already-closed survey is a no-op + owner notice
 * (edge 62), never a send into a closed ballot.
 */
class ScheduledSendJob extends TimedJob
{
	public function __construct(
		ITimeFactory $time,
		private readonly InvitationMapper $invitations,
		private readonly SurveyMapper $surveys,
		private readonly OutboxService $outbox,
		private readonly \OCA\SurveyCheck\Db\OutboxMapper $outboxRows,
		private readonly AuditService $audit,
		private readonly IURLGenerator $url,
	) {
		parent::__construct($time);
		$this->setInterval(300);
	}

	protected function run($argument): void
	{
		$now = new \DateTime('now', new \DateTimeZone('UTC'));
		foreach ($this->invitations->listDueToSend($now, 200) as $inv) {
			$survey = $this->surveys->find($inv->getSurveyId());
			if ($survey === null) {
				continue;
			}
			if ($survey->getStatus() !== 'open') {
				// edge 62: closed before the scheduled send — drop the queued
				// mail, mark skipped, tell the owner. No dead links.
				$this->outboxRows->deleteByDedupeKey('invite:' . $inv->getId());
				$this->invitations->setStatus((int)$inv->getId(), 'skipped_closed');
				$this->outbox->enqueue(OutboxService::KIND_NOTIFY, '', [
					'survey_id' => (int)$survey->getId(),
					'to_uid' => $survey->getOwnerUid(),
					'subject' => 'Scheduled send skipped — survey closed: ' . $survey->getTitle(),
				], 'schedskip:' . $inv->getId());
				continue;
			}
			if ($this->outboxRows->existsByDedupeKey('invite:' . $inv->getId())) {
				continue; // mail already queued — nothing to do
			}
			// Crash-gap: due invitation, open survey, but the invite mail is
			// missing (enqueue died between insert and queue). The raw token
			// is unrecoverable by design — fail loudly to the owner instead of
			// mailing a dead link built from token_hash.
			if ($this->invitations->claimSent((int)$inv->getId(), $now) !== 1) {
				continue;
			}
			$this->invitations->setStatus((int)$inv->getId(), 'send_failed');
			$this->outbox->enqueue(OutboxService::KIND_NOTIFY, '', [
				'survey_id' => (int)$survey->getId(),
				'to_uid' => $survey->getOwnerUid(),
				'subject' => 'Invitation could not be sent: ' . $inv->getEmail(),
				'body' => 'The invitation for ' . $inv->getEmail()
					. ' could not be queued. Please re-invite this recipient.',
			], 'sendfail:' . $inv->getId());
		}
	}
}
