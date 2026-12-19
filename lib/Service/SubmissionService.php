<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\Service;

use OCA\SurveyCheck\Db\Answer;
use OCA\SurveyCheck\Db\AnswerMapper;
use OCA\SurveyCheck\Db\Invitation;
use OCA\SurveyCheck\Db\InvitationMapper;
use OCA\SurveyCheck\Db\Participation;
use OCA\SurveyCheck\Db\ParticipationMapper;
use OCA\SurveyCheck\Db\Response;
use OCA\SurveyCheck\Db\ResponseMapper;
use OCA\SurveyCheck\Db\Survey;
use OCA\SurveyCheck\Db\SurveyMapper;
use OCA\SurveyCheck\Db\QuestionMapper;
use OCA\SurveyCheck\Db\SvcOptionMapper;
use OCA\SurveyCheck\Exception\DomainException;
use OCA\SurveyCheck\Exception\ValidationException;
use OCA\SurveyCheck\Support\UniqueConflict;
use OCP\IDBConnection;
use OCP\IUserManager;

/**
 * The submit engine — the single most correctness-critical service.
 *
 * Invariants enforced in ONE DB transaction:
 *   NN-03 single submission  → claim CAS on the participation/invitation/code
 *   NN-01 anonymous isolation→ identity_key NULL, amend via respondent-held random key
 *   NN-02 n≥5 floor          → (results side, not here)
 *   US-034 idempotency       → idem_key dedupe BEFORE any write
 *   edge 6 close-mid-draft   → 15-min grace after close_at, then honest closed
 *   edge 15 publish/submit   → survey.recordResponse CAS
 *   allow_change (§10.5e)    → amend = new response + old superseded (append-only)
 *
 * Identity shape is tier-aware and written ONCE here — the response row
 * can never accumulate identity from a caller that forgot the tier.
 */
class SubmissionService
{
	private const CLOSE_GRACE_SECONDS = 900; // edge 6

	public function __construct(
		private readonly IDBConnection $db,
		private readonly SurveyMapper $surveys,
		private readonly QuestionMapper $questions,
		private readonly ResponseMapper $responses,
		private readonly AnswerMapper $answers,
		private readonly ParticipationMapper $participations,
		private readonly InvitationMapper $invitations,
		private readonly SvcOptionMapper $options,
		private readonly QuestionTypeRegistry $types,
		private readonly IdempotencyService $idem,
		private readonly VotingCodeService $codes,
		private readonly AuditService $audit,
		private readonly SurveyService $surveyService,
		private readonly OutboxService $outbox,
		private readonly IUserManager $userManager,
	) {
	}

	/**
	 * Submit a ballot.
	 *
	 * @param Survey $survey resolved survey (already 404-collapsed)
	 * @param array<int|string,mixed> $rawAnswers question_id => value map
	 * @param string|null $idemKey client-generated idempotency key
	 * @param SubmissionContext $ctx channel-specific handle
	 * @return array{response_id:int, amended:bool, replayed:bool, amend_key?:string}
	 * @throws DomainException|ValidationException
	 */
	public function submit(
		Survey $survey,
		array $rawAnswers,
		?string $idemKey,
		SubmissionContext $ctx,
	): array {
		if ($idemKey !== null && $idemKey !== '') {
			if ($ctx->credentialHash === null || $ctx->credentialHash === '') {
				throw ValidationException::field('idem_key', 'invalid');
			}
			$idemKey = hash('sha256', json_encode(
				['svc-submit-v1', (int)$survey->getId(), $ctx->credentialHash, $idemKey], JSON_THROW_ON_ERROR));
		}
		// ── idempotency: a retried POST returns the original receipt ──
		if ($idemKey !== null && $idemKey !== '') {
			$existing = $this->idem->lookup($idemKey);
			if ($existing !== null && $existing !== -1) {
				return ['response_id' => $existing, 'amended' => false, 'replayed' => true];
			}
		}

		$handles = (int)($ctx->participation !== null) + (int)($ctx->invitation !== null)
			+ (int)($ctx->voteCode !== null) + (int)($ctx->openLinkKey !== null);
		if ($handles !== 1 || ($ctx->openLinkKey !== null && ($ctx->shareLinkId === null || $ctx->openLinkKey === ''))) {
			throw ValidationException::notFound();
		}

		// ── open/closed state: honest closes, 15-min grace on mid-draft ──
		$resolvedTier = $survey->getTier();
		$this->db->beginTransaction();
		try {
			$survey = $this->surveys->findForUpdate((int)$survey->getId());
			if ($survey === null) {
				throw ValidationException::notFound();
			}
			if ($idemKey !== null && $idemKey !== '') {
				$existing = $this->idem->lookup($idemKey);
				if ($existing !== null && $existing !== -1) {
					$this->db->commit();
					return ['response_id' => $existing, 'amended' => false, 'replayed' => true];
				}
			}
			if ($survey->getTier() !== $resolvedTier) {
				throw new DomainException('state_conflict', 'The survey privacy settings changed — reload and retry.', 409);
			}
			$now = new \DateTime('now', new \DateTimeZone('UTC'));
			$this->assertAccepting($survey, $now);
			// H1/M8: anonymous-tier delivery rows carry day granularity only.
			// An exact answered_at/used_at pair is a re-linkability oracle
			// against response insertion order; the day is the most precise
			// value any anonymous row may persist.
			$deliveryStamp = $survey->getTier() === 'anonymous' ? self::dayStart($now) : $now;

		// ── validate every answer against the type contract ──
			$questionRows = $this->questions->listForSurvey((int)$survey->getId());
			$normalized = $this->normalizeAnswers($questionRows, $rawAnswers);

			// ── single-submission CAS: exactly one concurrent submit claims ──
			$amended = false;
			$priorLive = null;
			$responseAmendHmac = null;
			$issuedAmendKey = null;
			if ($ctx->participation !== null) {
				$p = $this->participations->find((int)$ctx->participation->getId());
				if ($p === null || $p->getSurveyId() !== (int)$survey->getId()
					|| $p->getRespondentKey() !== $ctx->participation->getRespondentKey()) {
					throw ValidationException::notFound();
				}
				if ($p->getStatus() === 'answered') {
					if ($survey->getAllowChange() !== 1 || $survey->getStatus() !== 'open') {
						throw new DomainException('already_answered', 'This ballot was already submitted.', 409);
					}
					$responseAmendHmac = $this->presentedAmendHmac($survey, $ctx);
					if ($survey->getTier() === 'anonymous' && $responseAmendHmac === null) {
						throw new DomainException('amend_key_required', 'Enter the change key shown after your first submission.', 400);
					}
					$priorLive = $this->liveResponseFor($survey, $ctx, $responseAmendHmac);
					if ($survey->getTier() === 'anonymous' && $priorLive === null) {
						throw new DomainException('amend_key_invalid', 'This change key does not match a live ballot.', 400);
					}
					// Amend: reopen the claim CAS-ly before writing the new response.
					if ($this->participations->reopenForAmend((int)$p->getId()) !== 1) {
						throw new DomainException('state_conflict', 'The ballot state changed — reload and retry.', 409);
					}
					$amended = true;
				}
				if ($this->participations->claimAnswered((int)$p->getId(), $deliveryStamp) !== 1) {
					throw new DomainException('already_answered', 'This ballot was already submitted.', 409);
				}
			} elseif ($ctx->invitation !== null) {
				$inv = $this->invitations->find((int)$ctx->invitation->getId());
				if ($inv === null || $inv->getSurveyId() !== (int)$survey->getId()
					|| $inv->getTokenHash() !== $ctx->invitation->getTokenHash()) {
					throw ValidationException::notFound();
				}
				if ($ctx->respondentKey === null || $ctx->respondentKey === '') {
					throw ValidationException::notFound();
				}
				// The invitation credential and the participation spine row are
				// one logical ballot. Ensure/locate the row inside the same TX;
				// legacy invitations without a spine row are backfilled here
				// instead of receiving a parallel duplicate delivery row.
				$spine = $this->invitationParticipationForSubmit($survey, $inv, $ctx->respondentKey, $ctx->source);
				if ($inv->getStatus() === 'answered') {
					if ($survey->getAllowChange() !== 1 || $survey->getStatus() !== 'open') {
						throw new DomainException('already_answered', 'This ballot was already submitted.', 409);
					}
					$responseAmendHmac = $this->presentedAmendHmac($survey, $ctx);
					if ($survey->getTier() === 'anonymous' && $responseAmendHmac === null) {
						throw new DomainException('amend_key_required', 'Enter the change key shown after your first submission.', 400);
					}
					$priorLive = $this->liveResponseForInvitation($survey, $ctx, $responseAmendHmac);
					if ($survey->getTier() === 'anonymous' && $priorLive === null) {
						throw new DomainException('amend_key_invalid', 'This change key does not match a live ballot.', 400);
					}
					if ($this->invitations->reopenForAmend((int)$inv->getId()) !== 1) {
						throw new DomainException('state_conflict', 'The ballot state changed — reload and retry.', 409);
					}
					// A pre-spine legacy invitation can lack the row entirely
					// (helper inserted it pending above). When it exists as
					// answered, reopen it with the same CAS discipline as the
					// invitation credential before the new ballot is written.
					if ($spine->getStatus() === 'answered'
						&& $this->participations->reopenForAmend((int)$spine->getId()) !== 1) {
						throw new DomainException('state_conflict', 'The ballot state changed — reload and retry.', 409);
					}
					$amended = true;
				}
				if ($this->invitations->claimAnswered((int)$inv->getId(), $deliveryStamp) !== 1) {
					throw new DomainException('already_answered', 'This ballot was already submitted.', 409);
				}
				// Both CAS transitions live in this transaction: if the spine
				// claim loses or discovers an inconsistent answered row, the
				// invitation CAS rolls back with it — no half-claimed ballot.
				if ($this->participations->claimAnswered((int)$spine->getId(), $deliveryStamp) !== 1) {
					throw new DomainException('already_answered', 'This ballot was already submitted.', 409);
				}
			} elseif ($ctx->voteCode !== null) {
				if ($ctx->voteCode->getSurveyId() !== (int)$survey->getId()) {
					throw ValidationException::notFound();
				}
				if (!$this->codes->burn((int)$ctx->voteCode->getId(), $deliveryStamp)) {
					// Burn failed: code used (or re-entrant). Anonymous re-entry
					// requires the respondent-held change key; the code itself is not
					// written into the response as a lookup handle.
					if ($survey->getAllowChange() !== 1 || $survey->getStatus() !== 'open') {
						throw new DomainException('code_invalid', VotingCodeService::UNIFORM_MSG, 400);
					}
					$responseAmendHmac = $this->presentedAmendHmac($survey, $ctx);
					if ($survey->getTier() === 'anonymous' && $responseAmendHmac === null) {
						throw new DomainException('amend_key_required', 'Enter the change key shown after your first submission.', 400);
					}
					$hmac = $responseAmendHmac ?? $this->legacyAmendHmacFor($survey, $ctx);
					$priorLive = $hmac !== null
						? $this->responses->findLiveByHandle((int)$survey->getId(), $hmac)
						: null;
					if ($survey->getTier() === 'anonymous' && $priorLive === null) {
						throw new DomainException('amend_key_invalid', 'This change key does not match a live ballot.', 400);
					}
					if (!$this->codes->reopen((int)$ctx->voteCode->getId())) {
						throw new DomainException('code_invalid', VotingCodeService::UNIFORM_MSG, 400);
					}
					$amended = true;
					// Burn again — the code must end 'used' after amend.
					if (!$this->codes->burn((int)$ctx->voteCode->getId(), $deliveryStamp)) {
						throw new DomainException('state_conflict', 'The ballot state changed — reload and retry.', 409);
					}
				}
			}
			// open_link: the participation row is created below — the CAS is
			// the insert itself; uniqueness comes from one row per ballot.

			if ($amended && $priorLive === null) {
				throw new DomainException('state_conflict', 'The prior ballot is unavailable — reload and retry.', 409);
			}

			// ── write the response: tier decides identity shape HERE ──
			if (!$amended && $this->usesRespondentAmendKey($survey, $ctx)) {
				$issuedAmendKey = 'svcak1_' . rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
				$responseAmendHmac = self::amendKeyHash($issuedAmendKey);
			} elseif ($survey->getTier() !== 'anonymous') {
				$responseAmendHmac = $this->legacyAmendHmacFor($survey, $ctx);
			}
			$response = new Response();
			$response->setSurveyId((int)$survey->getId());
			$response->setIdentityKey($this->identityKeyFor($survey, $ctx));
			$response->setAmendHmac($responseAmendHmac);
			$response->setSource($ctx->source);
			// Exact anonymous submission times are a participation/response join
			// oracle. Anonymous ballots therefore do not persist this timestamp at all.
			$response->setSubmittedAt($survey->getTier() === 'anonymous' ? null : $now);
			$response = $this->responses->insert($response);

			foreach ($normalized as $questionId => $value) {
				$answer = new Answer();
				$answer->setResponseId((int)$response->getId());
				$answer->setQuestionId($questionId);
				$answer->setValueJson((string)json_encode($value, JSON_THROW_ON_ERROR));
				$this->answers->insert($answer);
			}

			// Amend: supersede the prior live response (append-only history).
			if ($priorLive !== null
				&& $this->responses->markSuperseded((int)$priorLive->getId(), (int)$response->getId(), $deliveryStamp) !== 1) {
				throw new DomainException('state_conflict', 'The ballot state changed — reload and retry.', 409);
			}

			// Open link / voting code: identity-free ballots. A vote code
			// gets its participation row HERE (per-ballot random key); an
			// open link likewise — NN-06: no identity, status only.
			if ($ctx->voteCode !== null && !$amended) {
				$p = new Participation();
				$p->setSurveyId((int)$survey->getId());
				$p->setRefType('code');
				$p->setRefId((int)$ctx->voteCode->getId());
				$p->setRespondentUid(null);
				$p->setRespondentKey('a:' . bin2hex(random_bytes(16)));
				$p->setStatus('answered');
				$p->setWave('full');
				$p->setAnsweredAt($deliveryStamp);
				$p->setRemindedCount(0);
				$p->setSource($ctx->source);
				$p->setCreatedAt($deliveryStamp);
				$this->participations->insert($p);
			} elseif ($ctx->openLinkKey !== null) {
				$p = new Participation();
				$p->setSurveyId((int)$survey->getId());
				$p->setRefType('open');
				$p->setRefId($ctx->shareLinkId);
				$p->setRespondentUid(null);
				$p->setRespondentKey($ctx->openLinkKey);
				$p->setStatus('answered');
				$p->setWave('full');
				$p->setAnsweredAt($deliveryStamp);
				$p->setRemindedCount(0);
				$p->setSource($ctx->source);
				$p->setCreatedAt($deliveryStamp);
				$this->participations->insert($p);
			}

			// ── counter + quorum auto-close (CAS counter increment) ──
			if (!$amended && $this->surveys->recordResponse((int)$survey->getId()) !== 1) {
				throw new DomainException('state_conflict', 'The survey state changed — reload and retry.', 409);
			}

			if ($idemKey !== null && $idemKey !== '') {
				$this->idem->store($idemKey, 'submit', (int)$response->getId());
			}

			// US-009: optional copy of the respondent's own answers. Queued in
			// the same TX as the ballot so a receipt can never outlive a
			// rolled-back submit; never for anonymous tier (no identity may
			// exist to send to) and never for an amendment (one receipt per
			// completed instrument, not per re-vote).
			$this->enqueueReceiptIfRequested($survey, $ctx, $questionRows, $normalized, (int)$response->getId(), $amended);

			$this->maybeCloseOnQuorum($survey);
			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollBack();
			if ($idemKey !== null && $idemKey !== '' && UniqueConflict::isUniqueConstraintViolation($e)) {
				$existing = $this->idem->lookup($idemKey);
				if ($existing !== null && $existing !== -1) {
					return ['response_id' => $existing, 'amended' => false, 'replayed' => true];
				}
			}
			throw $e;
		}

		// ── audit after the committed ballot and quorum close ──
		// Anonymous per-ballot audit rows are deliberately absent: actor + exact
		// audit time would recreate the correlation this tier exists to prevent.
		if ($survey->getTier() !== 'anonymous') {
			$this->audit->record($amended ? 'submit.amend' : 'submit.ballot',
				$ctx->actorUid, (int)$survey->getId(), ['count' => count($normalized)]);
		}

		$out = ['response_id' => (int)$response->getId(), 'amended' => $amended, 'replayed' => false];
		if ($issuedAmendKey !== null) {
			$out['amend_key'] = $issuedAmendKey;
		}
		return $out;
	}

	/**
	 * Queue the "your answers" receipt when the survey asked for one.
	 * Recipient: the invitation address for invited guests, the NC account
	 * e-mail for internal respondents. Every other delivery mode has no
	 * identity to send to by design, so it silently gets no receipt.
	 *
	 * @param list<\OCA\SurveyCheck\Db\Question> $questionRows
	 * @param array<int,array<string,mixed>> $normalized
	 */
	private function enqueueReceiptIfRequested(
		Survey $survey,
		SubmissionContext $ctx,
		array $questionRows,
		array $normalized,
		int $responseId,
		bool $amended,
	): void {
		if ($amended || $survey->getSendCopy() !== 1 || $survey->getTier() === 'anonymous') {
			return;
		}
		$email = '';
		if ($ctx->invitation !== null) {
			$email = (string)$ctx->invitation->getEmail();
		} elseif ($ctx->actorUid !== null && $ctx->actorUid !== '') {
			$user = $this->userManager->get($ctx->actorUid);
			$email = $user !== null ? (string)$user->getEMailAddress() : '';
		}
		if ($email === '') {
			return;
		}
		$lines = [];
		foreach ($questionRows as $q) {
			$qid = (int)$q->getId();
			if (!array_key_exists($qid, $normalized)) {
				continue;
			}
			$lines[] = '- ' . $q->getTitle() . ': ' . $this->receiptAnswerText($q, $normalized[$qid]);
		}
		if ($lines === []) {
			return;
		}
		$title = (string)$survey->getTitle();
		$this->outbox->enqueue(
			OutboxService::KIND_RECEIPT,
			$email,
			[
				'survey_id' => (int)$survey->getId(),
				'subject' => 'Your answers: ' . $title,
				'body' => 'Thank you for taking part in "' . $title . '".' . "\n\n"
					. 'Here is a copy of your answers:' . "\n\n"
					. implode("\n", $lines) . "\n\n"
					. 'If you did not take part, you can ignore this message.',
			],
			'receipt:' . $responseId,
		);
	}

	/**
	 * Human-readable answer text for the receipt mail: option ids resolve to
	 * their labels, matrix answers to "row: step" pairs.
	 *
	 * @param array<string,mixed> $value
	 */
	private function receiptAnswerText(\OCA\SurveyCheck\Db\Question $q, array $value): string
	{
		$payload = json_decode((string)$q->getPayloadJson(), true) ?: [];
		$optionText = static function (string $id) use ($payload): string {
			foreach (($payload['options'] ?? []) as $o) {
				if ((string)($o['id'] ?? '') === $id) {
					return (string)($o['text'] ?? $id);
				}
			}
			return $id;
		};
		if (isset($value['text'])) {
			return (string)$value['text'];
		}
		if (isset($value['other'])) {
			return (string)$value['other'];
		}
		if (isset($value['option_id'])) {
			return $optionText((string)$value['option_id']);
		}
		if (isset($value['option_ids']) && is_array($value['option_ids'])) {
			return implode(', ', array_map(static fn($id): string => $optionText((string)$id), $value['option_ids']));
		}
		if (isset($value['value'])) {
			return (string)$value['value'];
		}
		if (isset($value['date'])) {
			return (string)$value['date'];
		}
		if (array_key_exists('accepted', $value)) {
			return $value['accepted'] ? 'accepted' : 'not accepted';
		}
		if (isset($value['rows']) && is_array($value['rows'])) {
			$rowText = [];
			foreach (($payload['rows'] ?? []) as $r) {
				$rowText[(string)($r['id'] ?? '')] = (string)($r['text'] ?? '');
			}
			$stepText = [];
			foreach (($payload['scale'] ?? []) as $sc) {
				$stepText[(string)($sc['id'] ?? '')] = (string)($sc['text'] ?? '');
			}
			$cells = [];
			foreach ($value['rows'] as $rowId => $stepId) {
				$cells[] = ($rowText[(string)$rowId] ?? $rowId) . ': ' . ($stepText[(string)$stepId] ?? $stepId);
			}
			return implode('; ', $cells);
		}
		if (isset($value['votes']) && is_array($value['votes'])) {
			$votes = [];
			foreach ($value['votes'] as $optionId => $state) {
				$option = $this->options->find((int)$optionId);
				$votes[] = ($option !== null ? (string)($option->getDateValue()?->format('Y-m-d') ?? $option->getText()) : ('#' . $optionId))
					. ': ' . $state;
			}
			return implode('; ', $votes);
		}
		$flat = [];
		foreach ($value as $k => $v) {
			$flat[] = $k . ': ' . (is_array($v) ? implode(', ', array_map('strval', $v)) : (string)$v);
		}
		return implode('; ', $flat);
	}

	/**
	 * Anonymous delivery rows deliberately keep day granularity only. Exact
	 * timestamps would let an operator correlate audit/outbox/response insertion
	 * order back to a ballot; truncating here keeps the anonymity boundary in
	 * one place for every write inside the submit transaction.
	 */
	private static function dayStart(\DateTime $moment): \DateTime
	{
		$day = clone $moment;
		$day->setTimezone(new \DateTimeZone('UTC'));
		$day->setTime(0, 0, 0);
		return $day;
	}

	private function assertAccepting(Survey $survey, \DateTime $now): void
	{
		if ($survey->getOpensAt() !== null && $now < $survey->getOpensAt()) {
			throw new DomainException('not_open', 'This survey is not open yet.', 410);
		}
		if ($survey->getStatus() === 'open') {
			if ($survey->getClosesAt() !== null
				&& $now->getTimestamp() - $survey->getClosesAt()->getTimestamp() > self::CLOSE_GRACE_SECONDS) {
				throw new DomainException('closed', 'This survey has closed.', 410);
			}
			return;
		}
		// Edge 6/42: a ballot already in flight when the lifecycle close wins
		// may commit for fifteen minutes. New renders are blocked by the closed
		// status, so this grace cannot be used to start a fresh ballot normally.
		if ($survey->getStatus() === 'closed') {
			$closeInstant = $survey->getClosedAt() ?? $survey->getClosesAt();
			if ($closeInstant !== null
				&& $now->getTimestamp() - $closeInstant->getTimestamp() <= self::CLOSE_GRACE_SECONDS) {
				return;
			}
		}
		throw new DomainException('closed', 'This survey is not accepting responses.', 410);
	}

	/**
	 * @param list<\OCA\SurveyCheck\Db\Question> $questionRows
	 * @param array<int|string,mixed> $rawAnswers
	 * @return array<int,array<string,mixed>> question_id → normalized value
	 */
	private function normalizeAnswers(array $questionRows, array $rawAnswers): array
	{
		$approvedCache = [];
		$out = [];
		foreach ($questionRows as $q) {
			$type = $q->getType();
			if (!$this->types->isAnswered($type)) {
				continue; // info: no answer row, ever
			}
			$payload = json_decode((string)$q->getPayloadJson(), true) ?: [];
			$raw = $rawAnswers[$q->getId()] ?? $rawAnswers[(string)$q->getId()] ?? null;

			// A skipped optional control still posts its empty shell
			// (text: '', date: '', dropdown: '', unchecked groups: []).
			// That is "not answered", not an invalid answer.
			if (is_array($raw)) {
				$onlyEmpty = true;
				foreach ($raw as $part) {
					if ($part !== '' && $part !== null && $part !== [] && $part !== false) {
						$onlyEmpty = false;
						break;
					}
				}
				if ($onlyEmpty) {
					$raw = null;
				}
			} elseif ($raw === '') {
				$raw = null;
			}

			if ($raw === null) {
				if ($q->getRequired() === 1) {
					throw ValidationException::field('q_' . $q->getId(), 'required');
				}
				continue;
			}
			$approvedIds = [];
			if (in_array($type, ['suggest_choice', 'suggest_schedule'], true)) {
				if (!isset($approvedCache[$q->getId()])) {
					$approvedCache[$q->getId()] = array_map(
						static fn($o): string => (string)$o->getId(),
						$this->options->listApproved((int)$q->getId()));
				}
				$approvedIds = $approvedCache[$q->getId()];
			}
			$out[(int)$q->getId()] = $this->types->normalizeAnswer(
				$type, (array)$raw, $payload, $approvedIds);
		}
		return $out;
	}

	/**
	 * NN-01: the tier decides the identity column — a caller cannot smuggle
	 * identity into an anonymous response, because anonymous has no path.
	 */
	private function identityKeyFor(Survey $survey, SubmissionContext $ctx): ?string
	{
		if ($ctx->voteCode !== null || $ctx->openLinkKey !== null) {
			return null;
		}
		return match ($survey->getTier()) {
			'identified' => $ctx->respondentKey,
			'confidential' => $ctx->respondentKey, // already 'h:'+hmac
			default => null, // anonymous — always NULL, structurally
		};
	}

	/**
	 * Anonymous amendment capability hash. The raw key is generated per ballot,
	 * shown to the respondent once, and never persisted. Because the key has
	 * 256 bits of entropy, this hash is not a practical oracle into uid/e-mail/
	 * invitation/token space — unlike the legacy credential-derived handle.
	 */
	private static function amendKeyHash(string $rawKey): string
	{
		return hash('sha256', 'svc-amend-key-v1|' . trim($rawKey));
	}

	private function usesRespondentAmendKey(Survey $survey, SubmissionContext $ctx): bool
	{
		return $survey->getTier() === 'anonymous'
			&& $survey->getAllowChange() === 1
			&& $ctx->openLinkKey === null;
	}

	private function presentedAmendHmac(Survey $survey, SubmissionContext $ctx): ?string
	{
		if (!$this->usesRespondentAmendKey($survey, $ctx)
			|| $ctx->amendKey === null || trim($ctx->amendKey) === '') {
			return null;
		}
		return self::amendKeyHash($ctx->amendKey);
	}

	/**
	 * Legacy non-anonymous vote-code amendment handle. Vote codes are already
	 * identity-free capabilities; identified/confidential internal/invitation
	 * ballots use identity_key instead.
	 */
	private function legacyAmendHmacFor(Survey $survey, SubmissionContext $ctx): ?string
	{
		if ($ctx->voteCode !== null && $ctx->credentialHash !== null) {
			return hash('sha256', 'svc-amend-v1|' . $ctx->credentialHash);
		}
		return null;
	}

	private function liveResponseFor(Survey $survey, SubmissionContext $ctx, ?string $presentedHmac = null): ?Response
	{
		if ($survey->getTier() === 'anonymous') {
			return $presentedHmac === null ? null
				: $this->responses->findLiveByHandle((int)$survey->getId(), $presentedHmac);
		}
		return $this->responses->findLiveByIdentity((int)$survey->getId(), (string)$ctx->respondentKey);
	}

	/**
	 * Locate or create the invitation's one spine row inside the submit TX.
	 * Canonical order: ref link, canonical respondent key, then pre-spine
	 * legacy key shapes. Unknown key mismatches fail closed instead of letting
	 * a caller rewrite identity linkage; known legacy keys are normalized once.
	 */
	private function invitationParticipationForSubmit(
		Survey $survey,
		Invitation $inv,
		string $canonicalKey,
		string $source,
	): Participation {
		$surveyId = (int)$survey->getId();
		$invitationId = (int)$inv->getId();
		$p = $this->participations->findByRef($surveyId, 'invite', $invitationId);
		$legacyKeys = array_unique([
			'em:' . $inv->getEmailNorm(),
			'email:' . $inv->getEmailNorm(),
			'i:' . $invitationId,
		]);
		if ($p === null) {
			$p = $this->participations->findByKey($surveyId, $canonicalKey);
		}
		if ($p === null) {
			foreach ($legacyKeys as $key) {
				$p = $this->participations->findByKey($surveyId, $key);
				if ($p !== null) {
					break;
				}
			}
		}

		if ($p !== null) {
			$dirty = false;
			if ($p->getRespondentKey() !== $canonicalKey) {
				if (!in_array((string)$p->getRespondentKey(), $legacyKeys, true)) {
					throw ValidationException::notFound();
				}
				$p->setRespondentKey($canonicalKey);
				$dirty = true;
			}
			if ($p->getRefType() !== 'invite' || $p->getRefId() !== $invitationId) {
				$p->setRefType('invite');
				$p->setRefId($invitationId);
				$dirty = true;
			}
			if ($dirty) {
				$this->participations->update($p);
			}
			return $p;
		}

		// Pre-spine invitation fallback. The invitation CAS remains the
		// single-use authority; this insert only materializes its missing spine.
		$now = new \DateTime('now', new \DateTimeZone('UTC'));
		$p = new Participation();
		$p->setSurveyId($surveyId);
		$p->setRefType('invite');
		$p->setRefId($invitationId);
		$p->setRespondentUid(null);
		$p->setRespondentKey($canonicalKey);
		$p->setStatus('pending');
		$p->setWave($inv->getWave() ?: 'full');
		$p->setInvitedAt($inv->getCreatedAt() ?? $now);
		$p->setRemindedCount($inv->getRemindedCount());
		$p->setLastRemindedAt($inv->getLastRemindedAt());
		$p->setSource($source);
		$p->setCreatedAt($inv->getCreatedAt() ?? $now);
		try {
			return $this->participations->insert($p);
		} catch (\Throwable $e) {
			if (!UniqueConflict::isUniqueConstraintViolation($e)) {
				throw $e;
			}
			$winner = $this->participations->findByRef($surveyId, 'invite', $invitationId)
				?? $this->participations->findByKey($surveyId, $canonicalKey);
			if ($winner === null) {
				throw $e;
			}
			return $winner;
		}
	}

	private function liveResponseForInvitation(Survey $survey, SubmissionContext $ctx, ?string $presentedHmac = null): ?Response
	{
		if ($survey->getTier() === 'anonymous') {
			return $presentedHmac === null ? null
				: $this->responses->findLiveByHandle((int)$survey->getId(), $presentedHmac);
		}
		return $this->responses->findLiveByIdentity((int)$survey->getId(), (string)$ctx->respondentKey);
	}

	private function maybeCloseOnQuorum(Survey $survey): void
	{
		$count = $survey->getQuorumCount();
		$pct = $survey->getQuorumPct();
		if ($count === null && $pct === null) {
			return;
		}
		$fresh = $this->surveys->find((int)$survey->getId());
		if ($fresh === null || $fresh->getStatus() !== 'open') {
			return;
		}
		$hit = false;
		if ($count !== null && $fresh->getResponseCount() >= $count) {
			$hit = true;
		}
		if (!$hit && $pct !== null) {
			$assigned = $this->participations->statusCounts((int)$fresh->getId());
			$total = array_sum($assigned);
			if ($total > 0 && (($assigned['answered'] ?? 0) / $total) * 100 >= $pct) {
				$hit = true;
			}
		}
		if ($hit) {
			try {
				$this->surveyService->transition($fresh, ['open'], 'closed', 'system');
			} catch (DomainException $error) {
				if ($error->errorCode !== 'state_conflict'
					|| $this->surveys->find((int)$fresh->getId())?->getStatus() !== 'closed') {
					throw $error;
				}
				// A concurrent close already landed — fine.
			}
		}
	}
}
