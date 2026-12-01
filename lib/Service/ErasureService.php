<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\Service;

use OCA\SurveyCheck\Db\AiJobMapper;
use OCA\SurveyCheck\Db\AnswerMapper;
use OCA\SurveyCheck\Db\AlertRuleMapper;
use OCA\SurveyCheck\Db\AssignmentMapper;
use OCA\SurveyCheck\Db\DraftMapper;
use OCA\SurveyCheck\Db\OutcomeMapper;
use OCA\SurveyCheck\Db\OutboxMapper;
use OCA\SurveyCheck\Db\PanelMapper;
use OCA\SurveyCheck\Db\PanelMemberMapper;
use OCA\SurveyCheck\Db\QuestionMapper;
use OCA\SurveyCheck\Db\ShareLinkMapper;
use OCA\SurveyCheck\Db\Survey;
use OCA\SurveyCheck\Db\SurveyAclMapper;
use OCA\SurveyCheck\Db\SvcOptionMapper;
use OCA\SurveyCheck\Db\TrigEventMapper;
use OCA\SurveyCheck\Db\TriggerMapper;
use OCA\SurveyCheck\Db\VoteCodeMapper;
use OCA\SurveyCheck\Db\InvitationMapper;
use OCA\SurveyCheck\Db\ParticipationMapper;
use OCA\SurveyCheck\Db\ResponseMapper;
use OCA\SurveyCheck\Db\SurveyMapper;
use OCA\SurveyCheck\Exception\ValidationException;
use OCP\IDBConnection;

/**
 * GDPR erasure + retention (spec MH-11, US-052/053, edge 10/11):
 *
 *   identified/confidential → destroy identity joins (participation rows,
 *     invitation rows, response.identity_key); answers survive anonymized.
 *   anonymous → nothing linkable exists by construction; the honest
 *     statement is "nothing to erase" (edge 11) — internal-assignment
 *     participation rows are purged at retention, disclosed in copy.
 *
 * Owner deletion (§11.1): surveys transfer to the admin pool — NEVER
 * cascade-delete someone else's instruments (family owner-deletion lesson).
 */
class ErasureService
{
	/**
	 * Tombstone for operational provenance columns (created_by / granted_by /
	 * published_by). These columns are NOT NULL by schema and are never used
	 * for authorization (access flows through survey.owner_uid +
	 * svc_survey_acl grantee rows, both handled separately), so replacing the
	 * uid with a constant preserves lifecycle/audit shape while erasing the
	 * identifier. A constant is deliberately NOT reversible — no HMAC, no
	 * pseudonymous correlation: erasure means erasure.
	 *
	 * svc_audit (actor_uid, payload) is the one deliberate exception: it is a
	 * hash-chained append-only compliance log whose chain hash covers
	 * actor_uid — rewriting it would silently corrupt verification of the
	 * whole trail, and the trail is the compliance record of the erasures
	 * themselves. Retention is justified under GDPR Art. 6(1)(f) / Art. 5(2)
	 * accountability; payloads are whitelisted scalars (never content).
	 */
	public const TOMBSTONE_UID = 'deleted-user';

	/**
	 * Operational provenance columns to tombstone on user erasure.
	 * table → column. Authorization never reads any of these.
	 */
	private const PROVENANCE_COLUMNS = [
		'svc_assignment' => 'created_by',
		'svc_invitation' => 'created_by',
		'svc_sharelink' => 'created_by',
		'svc_outcome' => 'published_by',
		'svc_theme' => 'created_by',
		'svc_trigger' => 'created_by',
		'svc_aijob' => 'created_by',
		'svc_alert_rule' => 'created_by',
		'svc_survey_acl' => 'granted_by',
	];

	public function __construct(
		private readonly ParticipationMapper $participations,
		private readonly InvitationMapper $invitations,
		private readonly ResponseMapper $responses,
		private readonly AnswerMapper $answers,
		private readonly AiJobMapper $aiJobs,
		private readonly DraftMapper $drafts,
		private readonly SurveyMapper $surveys,
		private readonly QuestionMapper $questions,
		private readonly SvcOptionMapper $options,
		private readonly AssignmentMapper $assignments,
		private readonly SurveyAclMapper $acl,
		private readonly ShareLinkMapper $links,
		private readonly VoteCodeMapper $codes,
		private readonly TriggerMapper $triggers,
		private readonly TrigEventMapper $trigEvents,
		private readonly AlertRuleMapper $alertRules,
		private readonly OutcomeMapper $outcomes,
		private readonly OutboxMapper $outbox,
		private readonly AuditService $audit,
		private readonly ParticipationService $participationKeys,
		private readonly PanelMemberMapper $panelMembers,
		private readonly PanelMapper $panels,
		private readonly IDBConnection $db,
	) {
	}

	/**
	 * Erase a respondent's identifiable footprint for one e-mail/uid.
	 * Returns what was erased per surface (for the erasure report).
	 *
	 * @return array<string,int>
	 */
	public function eraseIdentity(string $identity, ?string $kind = null): array
	{
		$identity = trim($identity);
		if ($identity === '') {
			throw ValidationException::field('identity', 'required');
		}
		$types = match ($kind) {
			null, '' => ['uid', 'em'],
			'uid' => ['uid'],
			'em', 'email' => ['em'],
			default => throw ValidationException::field('kind', 'invalid'),
		};
		$uid = in_array('uid', $types, true) ? $identity : null;
		$emailNorm = in_array('em', $types, true) ? mb_strtolower($identity) : null;
		$out = [
			'participations' => 0,
			'invitations' => 0,
			'response_keys' => 0,
			'drafts' => 0,
			'outbox' => 0,
			'panel_members' => 0,
		];

		$processedParticipations = [];
		$participationIds = [];
		$invitationIds = [];
		$keysBySurvey = [];
		$allKeys = [];

		$eraseParticipation = function (\OCA\SurveyCheck\Db\Participation $p) use (
			&$out, &$processedParticipations, &$participationIds
		): void {
			$id = (int)$p->getId();
			if (isset($processedParticipations[$id])) {
				return;
			}
			$processedParticipations[$id] = true;
			$participationIds[] = $id;
			$out['drafts'] += $this->drafts->deleteByKey((int)$p->getSurveyId(), (string)$p->getRespondentKey());
			if ($p->getStatus() === 'answered') {
				// Turnout must survive; identity must not. The replacement key is
				// random rather than derived from the erased identity.
				$p->setRespondentUid(null);
				$p->setRespondentKey('e:' . bin2hex(random_bytes(16)));
				$this->participations->update($p);
			} else {
				$this->participations->deleteById($id);
			}
			$out['participations']++;
		};

		try {
			$this->db->beginTransaction();

			// Internal assignments are directly indexed by uid. Other delivery
			// channels are found through their tier-aware derived keys below.
			if ($uid !== null) {
				foreach ($this->participations->listForRespondent($uid, null) as $p) {
					$eraseParticipation($p);
				}
			}

			// Confidential and anonymous delivery rows intentionally do not store
			// raw identity. Erasure therefore recomputes the same tier-aware keys
			// the participation spine uses. This is an administrative sweep, not a
			// request hot path; correctness beats survey-count scaling here.
			foreach ($this->surveys->listAll() as $survey) {
				$sid = (int)$survey->getId();
				foreach ($types as $type) {
					$key = $this->participationKeys->respondentKey($survey, $type, $identity);
					$keysBySurvey[$sid][$key] = true;
					$allKeys[$key] = true;
				}
			}

			foreach ($keysBySurvey as $sid => $keys) {
				foreach (array_keys($keys) as $key) {
					$p = $this->participations->findByKey((int)$sid, $key);
					if ($p !== null) {
						$eraseParticipation($p);
					}
				}
			}

			foreach (array_keys($allKeys) as $key) {
				foreach ($this->responses->listForIdentityKey($key) as $r) {
					$r->setIdentityKey(null);
					$this->responses->update($r);
					$out['response_keys']++;
				}
			}

			if ($emailNorm !== null) {
				foreach ($this->invitations->listForEmail($emailNorm) as $inv) {
					$invitationIds[] = (int)$inv->getId();
					$this->invitations->deleteById((int)$inv->getId());
					$out['invitations']++;
				}
			}

			// Queued and historical mail rows carry addresses/uids and payload
			// fragments. Reference ids close the mixed-case legacy hole.
			$out['outbox'] = $this->outbox->deleteForErasure(
				$emailNorm, $uid, $participationIds, $invitationIds);

			// Audience panel memberships are direct PII rows (uid / normalized
			// e-mail / display name) — they leave with the person (US-052).
			if ($uid !== null) {
				$out['panel_members'] += $this->panelMembers->deleteForUid($uid);
			}
			if ($emailNorm !== null) {
				$out['panel_members'] += $this->panelMembers->deleteForEmail($emailNorm);
			}

			$this->audit->record('erasure.identity', 'system', null, [
				'count' => $out['participations'] + $out['invitations']
					+ $out['response_keys'] + $out['drafts'] + $out['outbox']
					+ $out['panel_members'],
			]);
			$this->db->commit();
		} catch (\Throwable $e) {
			if ($this->db->inTransaction()) {
				$this->db->rollBack();
			}
			throw $e;
		}
		return $out;
	}

	/**
	 * Transfer ownership of a deleted user's surveys to the admin pool —
	 * instruments outlive their owner (§11.1, family lesson).
	 *
	 * @param list<string> $adminUids
	 * @return int transferred count
	 */
	public function transferOwnerlessSurveys(string $deletedUid, array $adminUids): int
	{
		// Skip the deleted uid itself — a transfer onto the ghost identity
		// would silently preserve the ownership hole.
		$target = null;
		foreach ($adminUids as $candidate) {
			if ($candidate !== $deletedUid) {
				$target = $candidate;
				break;
			}
		}
		if ($target === null) {
			return 0;
		}
		$n = 0;
		foreach ($this->surveys->listForOwner($deletedUid) as $survey) {
			$survey->setOwnerUid($target);
			$this->surveys->update($survey);
			$n++;
			$this->audit->record('survey.owner_transfer', 'system', (int)$survey->getId(),
				['from' => $deletedUid, 'to' => $target]);
		}
		return $n;
	}

	/**
	 * GDPR survey erasure — the full owned-data cascade plus the survey
	 * row itself. Order: children first (no FKs in NC schema convention —
	 * correctness is by deletion order, not constraint). Audit events are
	 * deliberately NOT purged — the append-only trail is the compliance
	 * record of the erasure itself.
	 */
	public function eraseSurvey(Survey $survey, string $actorUid): void
	{
		$id = (int)$survey->getId();
		$this->db->beginTransaction();
		try {
			foreach ($this->questions->listForSurvey($id) as $q) {
				$this->options->deleteForQuestion((int)$q->getId());
			}
			$this->questions->deleteForSurvey($id);
			$this->invitations->deleteForSurvey($id);
			$this->participations->deleteForSurvey($id);
			// answers BEFORE responses — they hold the actual response content
			// and join through response_id.
			$this->answers->deleteForSurvey($id);
			$this->responses->deleteForSurvey($id);
			$this->drafts->deleteForSurvey($id);
			$this->assignments->deleteForSurvey($id);
			$this->acl->deleteForSurvey($id);
			$this->links->deleteForSurvey($id);
			$this->codes->deleteForSurvey($id);
			$triggerIds = array_map(
				static fn(\OCA\SurveyCheck\Db\Trigger $t): int => (int)$t->getId(),
				$this->triggers->listForSurvey($id));
			$this->trigEvents->deleteForTriggers($triggerIds);
			$this->triggers->deleteForSurvey($id);
			$this->alertRules->deleteForSurvey($id);
			$this->outcomes->deleteForSurvey($id);
			$this->outbox->deleteForSurvey($id);
			// AI job payloads embed raw response texts — respondent content.
			$this->aiJobs->deleteForSurvey($id);
			$this->surveys->delete($survey);
			$this->audit->record('erasure.survey', $actorUid, $id, []);
			$this->db->commit();
		} catch (\Throwable $e) {
			if ($this->db->inTransaction()) {
				$this->db->rollBack();
			}
			throw $e;
		}
	}

	/**
	 * Transfer audience panels owned by the deleted user to the admin pool —
	 * same ownerless-instrument rule as surveys: never orphan or silently
	 * drop a cohort other respondents' delivery depends on.
	 *
	 * @param list<string> $adminUids
	 */
	public function transferOwnerlessPanels(string $deletedUid, array $adminUids): int
	{
		$target = null;
		foreach ($adminUids as $candidate) {
			if ($candidate !== $deletedUid) {
				$target = $candidate;
				break;
			}
		}
		if ($target === null) {
			return 0;
		}
		$qb = $this->db->getQueryBuilder();
		$qb->update('svc_panel')
			->set('created_by', $qb->createNamedParameter($target))
			->where($qb->expr()->eq('created_by', $qb->createNamedParameter($deletedUid)));
		$n = $qb->executeStatement();
		if ($n > 0) {
			$this->audit->record('panel.owner_transfer', 'system', null, ['count' => $n]);
		}
		return $n;
	}

	/**
	 * Delete direct user ACL grant rows for the uid. Group rows stay — the
	 * group outlives the user and membership resolution dies with the
	 * account anyway.
	 */
	public function deleteDirectUserAclGrants(string $uid): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->delete('svc_survey_acl')
			->where($qb->expr()->eq('grantee_type', $qb->createNamedParameter('user')))
			->andWhere($qb->expr()->eq('grantee_id', $qb->createNamedParameter($uid)));
		return $qb->executeStatement();
	}

	/**
	 * Tombstone operational provenance columns (see TOMBSTONE_UID) and null
	 * the nullable per-survey AI acknowledgement uid. One transaction: the
	 * scrub is idempotent, so a retried sweep converges.
	 *
	 * @return array<string,int> per-table affected row counts
	 */
	public function scrubOperationalUidReferences(string $uid): array
	{
		$out = ['acl_grants' => 0, 'ai_ack' => 0];
		foreach (self::PROVENANCE_COLUMNS as $table => $column) {
			$out[$table] = 0;
		}
		$this->db->beginTransaction();
		try {
			// Grant rows owned by the deleted user vanish BEFORE the granted_by
			// tombstone — different columns, same table, order irrelevant, but
			// both belong in the same atomic scrub.
			$out['acl_grants'] = $this->deleteDirectUserAclGrants($uid);

			foreach (self::PROVENANCE_COLUMNS as $table => $column) {
				$qb = $this->db->getQueryBuilder();
				$qb->update($table)
					->set($column, $qb->createNamedParameter(self::TOMBSTONE_UID))
					->where($qb->expr()->eq($column, $qb->createNamedParameter($uid)));
				$out[$table] = $qb->executeStatement();
			}

			// ai_ack_uid is nullable: the acknowledgement fact + timestamp is
			// lifecycle metadata, the uid is the identifier — NULL it.
			$qb = $this->db->getQueryBuilder();
			$qb->update('svc_survey')
				->set('ai_ack_uid', $qb->createNamedParameter(null))
				->where($qb->expr()->eq('ai_ack_uid', $qb->createNamedParameter($uid)));
			$out['ai_ack'] = $qb->executeStatement();

			$this->db->commit();
		} catch (\Throwable $e) {
			if ($this->db->inTransaction()) {
				$this->db->rollBack();
			}
			throw $e;
		}
		return $out;
	}

	/**
	 * GDPR user erasure (US-052/053, spec MH-11) — scrub the uid's footprint
	 * everywhere, hand ownerless instruments to the admin pool, tombstone
	 * operational provenance. Steps are isolated: a failure in one must not
	 * skip the remaining scrubs, because the triggering event (user deletion)
	 * cannot be repeated or blocked. Failures surface in the report's
	 * `errors` list for the caller to log — erasure stays best-effort-complete
	 * and every step is idempotent, so an admin re-run converges.
	 *
	 * @param list<string> $adminUids transfer targets (adminList())
	 * @return array<string,int|list<string>>
	 */
	public function eraseUser(string $uid, array $adminUids, string $actorUid, ?string $email = null): array
	{
		$out = [
			'participations' => 0,
			'invitations' => 0,
			'response_keys' => 0,
			'drafts' => 0,
			'outbox' => 0,
			'panel_members' => 0,
			'transferred' => 0,
			'panels_transferred' => 0,
			'acl_grants' => 0,
			'ai_ack' => 0,
			'provenance_rows' => 0,
		];
		$errors = [];
		$merge = static function (array $report) use (&$out): void {
			foreach ($report as $k => $v) {
				if (is_int($v) && array_key_exists($k, $out) && is_int($out[$k])) {
					$out[$k] += $v;
				}
			}
		};

		// 1. Respondent footprint (uid-keyed; e-mail-keyed when known).
		try {
			$merge($this->eraseIdentity($uid));
		} catch (\Throwable $e) {
			$errors[] = 'identity: ' . $e->getMessage();
		}
		if ($email !== null && trim($email) !== ''
			&& mb_strtolower($email) !== mb_strtolower($uid)) {
			try {
				$merge($this->eraseIdentity($email, 'em'));
			} catch (\Throwable $e) {
				$errors[] = 'identity_email: ' . $e->getMessage();
			}
		}

		// 2. Ownerless instruments transfer to the admin pool — never
		//    cascade-delete someone else's data (family lesson).
		try {
			$out['transferred'] = $this->transferOwnerlessSurveys($uid, $adminUids);
		} catch (\Throwable $e) {
			$errors[] = 'transfer_surveys: ' . $e->getMessage();
		}
		try {
			$out['panels_transferred'] = $this->transferOwnerlessPanels($uid, $adminUids);
		} catch (\Throwable $e) {
			$errors[] = 'transfer_panels: ' . $e->getMessage();
		}

		// 3. Live authorization + operational provenance scrub.
		try {
			$scrub = $this->scrubOperationalUidReferences($uid);
			$out['acl_grants'] = $scrub['acl_grants'];
			$out['ai_ack'] = $scrub['ai_ack'];
			foreach (self::PROVENANCE_COLUMNS as $table => $column) {
				$out['provenance_rows'] += $scrub[$table];
			}
		} catch (\Throwable $e) {
			$errors[] = 'operational: ' . $e->getMessage();
		}

		$out['errors'] = $errors;
		try {
			$this->audit->record('erasure.user', $actorUid, null, [
				'count' => (int)$out['participations'] + (int)$out['invitations']
					+ (int)$out['response_keys'] + (int)$out['drafts'] + (int)$out['outbox']
					+ (int)$out['panel_members'] + (int)$out['acl_grants']
					+ (int)$out['provenance_rows'],
			]);
		} catch (\Throwable) {
			// Audit append failure must not undo completed erasure work.
		}
		return $out;
	}
}
