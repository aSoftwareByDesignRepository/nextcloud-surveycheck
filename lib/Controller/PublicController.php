<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\Controller;

use OCA\SurveyCheck\Db\InvitationMapper;
use OCA\SurveyCheck\Db\ShareLinkMapper;
use OCA\SurveyCheck\Db\SvcOptionMapper;
use OCA\SurveyCheck\Db\Survey;
use OCA\SurveyCheck\Db\SurveyMapper;
use OCA\SurveyCheck\Db\QuestionMapper;
use OCA\SurveyCheck\Exception\DomainException;
use OCA\SurveyCheck\Exception\ValidationException;
use OCA\SurveyCheck\Service\ConfigService;
use OCA\SurveyCheck\Service\EmbedService;
use OCA\SurveyCheck\Service\FormTokenService;
use OCA\SurveyCheck\Service\OptionService;
use OCA\SurveyCheck\Service\OptOutService;
use OCA\SurveyCheck\Service\ParticipationService;
use OCA\SurveyCheck\Service\QuestionTypeRegistry;
use OCA\SurveyCheck\Service\RateLimitService;
use OCA\SurveyCheck\Service\SanitizeService;
use OCA\SurveyCheck\Service\SubmissionContext;
use OCA\SurveyCheck\Service\SubmissionService;
use OCA\SurveyCheck\Service\ThemeService;
use OCA\SurveyCheck\Service\TokenService;
use OCA\SurveyCheck\Service\VotingCodeService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\ContentSecurityPolicy;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IL10N;
use OCP\Util;

/**
 * Guest surfaces — token-scoped, NEVER session-scoped (spec §11.1/§11.5).
 *
 * Uniform-404 contract: an invalid / revoked / expired / consumed /
 * mismatched token renders the SAME page — the surface is an existence
 * oracle to nobody (NN-06, api-security §1).
 *
 * Every response: no-store cache, strict self-only CSP, frame-ancestors
 * per embed contract (NN-22 — never `*`), form tokens bound to the
 * credential hash, honeypot + min-delay on POSTs.
 */
class PublicController extends Controller
{
	public function __construct(
		string $appName,
		IRequest $request,
		private readonly ShareLinkMapper $links,
		private readonly InvitationMapper $invitations,
		private readonly SurveyMapper $surveys,
		private readonly QuestionMapper $questions,
		private readonly TokenService $tokens,
		private readonly SubmissionService $submission,
		private readonly ParticipationService $participation,
		private readonly VotingCodeService $codes,
		private readonly FormTokenService $formTokens,
		private readonly RateLimitService $rate,
		private readonly ConfigService $config,
		private readonly ThemeService $themes,
		private readonly EmbedService $embeds,
		private readonly OptionService $options,
		private readonly OptOutService $optOut,
		private readonly SvcOptionMapper $optionMapper,
		private readonly SanitizeService $sanitize,
		private readonly QuestionTypeRegistry $types,
		private readonly IURLGenerator $urlGenerator,
		private readonly IL10N $l,
	) {
		parent::__construct($appName, $request);
	}

	// ── /s/{token} — open share link ────────────────────────────────

	#[PublicPage]
	#[NoCSRFRequired]
	public function showLink(string $token): TemplateResponse
	{
		try {
			$this->rate->check($this->ip(), RateLimitService::KIND_PROBE);
			[$link, $survey] = $this->resolveLink($token);
			$embed = $this->request->getParam('embed') === '1';
			if ($embed && !$this->embeds->isEmbeddable($link)) {
				throw ValidationException::notFound(); // ?embed=1 on undeclared link → 404
			}
			$ancestors = $this->embeds->frameAncestors($link) ?? "'self'";
			return $this->ballotPage($survey, $this->credential($link), 'link', $embed, $link->getKiosk() === 1, $ancestors, $token);
		} catch (DomainException $e) {
			return $this->limited($e);
		} catch (ValidationException) {
			return $this->notFound();
		}
	}

	#[PublicPage]
	#[NoCSRFRequired]
	public function submitLink(string $token): TemplateResponse
	{
		try {
			$this->rate->check($this->ip(), RateLimitService::KIND_SUBMIT);
			[$link, $survey] = $this->resolveLink($token);
			$this->honeypot();
			$credential = $this->credential($link);
			$this->formTokens->consume($this->param('form_token'), FormTokenService::KIND_SUBMIT, $credential);
			$ctx = new SubmissionContext(
				openLinkKey: 'a:' . bin2hex(random_bytes(16)),
				shareLinkId: (int)$link->getId(),
				credentialHash: $credential,
				source: 'web');
			$result = $this->submission->submit($survey, $this->answersParam(), $this->param('idem_key'), $ctx);
			// NH-21 kiosk: the thanks page hands the device back to the next
			// respondent — auto-reset to a fresh ballot.
			$resetUrl = $link->getKiosk() === 1
				? $this->urlGenerator->linkToRouteAbsolute('surveycheck.public.showLink', ['token' => $token])
				: null;
			return $this->thanksPage($survey, $result['amended'], $resetUrl, $result['amend_key'] ?? null);
		} catch (DomainException $e) {
			return $this->submitError($e, 'link');
		} catch (ValidationException) {
			return $this->notFound();
		}
	}

	// ── /i/{token} — e-mail invitation ──────────────────────────────

	#[PublicPage]
	#[NoCSRFRequired]
	public function showInvitation(string $token): TemplateResponse
	{
		try {
			$this->rate->check($this->ip(), RateLimitService::KIND_PROBE);
			[$inv, $survey] = $this->resolveInvitation($token);
			if ($inv->getStatus() === 'answered' && ($survey->getAllowChange() !== 1 || $survey->getStatus() !== 'open')) {
				return $this->alreadyPage($survey);
			}
			return $this->ballotPage($survey, $this->tokens->hash($token), 'invite', false, false, null, $token, [], $inv->getStatus() === 'answered');
		} catch (DomainException $e) {
			return $this->limited($e);
		} catch (ValidationException) {
			return $this->notFound();
		}
	}

	#[PublicPage]
	#[NoCSRFRequired]
	public function submitInvitation(string $token): TemplateResponse
	{
		try {
			$this->rate->check($this->ip(), RateLimitService::KIND_SUBMIT);
			[$inv, $survey] = $this->resolveInvitation($token);
			$this->honeypot();
			$this->formTokens->consume($this->param('form_token'), FormTokenService::KIND_SUBMIT, $this->tokens->hash($token));
			$ctx = new SubmissionContext(
				invitation: $inv,
				respondentKey: $this->participation->respondentKey($survey, 'em', $inv->getEmailNorm()),
				credentialHash: $this->tokens->hash($token),
				amendKey: $this->param('amend_key'),
				source: 'web');
			$result = $this->submission->submit($survey, $this->answersParam(), $this->param('idem_key'), $ctx);
			return $this->thanksPage($survey, $result['amended'], null, $result['amend_key'] ?? null);
		} catch (DomainException $e) {
			return $this->submitError($e, 'invite');
		} catch (ValidationException) {
			return $this->notFound();
		}
	}

	// ── /c/{token} — voting-code entry ──────────────────────────────

	#[PublicPage]
	#[NoCSRFRequired]
	public function codeEntry(string $token): TemplateResponse
	{
		try {
			$this->rate->check($this->ip(), RateLimitService::KIND_PROBE);
			$survey = $this->resolveCodeSurvey($token);
			return $this->standalone('guest-code', $this->boot($survey) + [
				'form_token' => $this->formTokens->mint(FormTokenService::KIND_CODE_ENTRY, $this->ip(), $this->tokens->hash($token)),
				'submit_url' => $this->urlGenerator->linkToRoute('surveycheck.public.codeSubmit', ['token' => $token]),
				'questions' => $this->questionDefsFor($survey,
					$this->ballotOrderKey($this->tokens->hash($token), 'code')),
			]);
		} catch (DomainException $e) {
			return $this->limited($e);
		} catch (ValidationException) {
			return $this->notFound();
		}
	}

	#[PublicPage]
	#[NoCSRFRequired]
	public function codeSubmit(string $token): TemplateResponse
	{
		try {
			$this->rate->check($this->ip(), RateLimitService::KIND_SUBMIT);
			$survey = $this->resolveCodeSurvey($token);
			$this->honeypot();
			$this->formTokens->consume($this->param('form_token'), FormTokenService::KIND_CODE_ENTRY, $this->tokens->hash($token));
			$code = $this->codes->resolveForEntry((int)$survey->getId(), $this->param('code'), $this->ip(), $survey->getAllowChange() === 1);
			$ctx = new SubmissionContext(
				voteCode: $code,
				credentialHash: $code->getCodeHash(),
				amendKey: $this->param('amend_key'),
				source: 'web');
			$result = $this->submission->submit($survey, $this->answersParam(), $this->param('idem_key'), $ctx);
			return $this->thanksPage($survey, $result['amended'], null, $result['amend_key'] ?? null);
		} catch (DomainException $e) {
			return $this->submitError($e, 'code');
		} catch (ValidationException) {
			return $this->notFound();
		}
	}

	// ── /s/{token}/suggest — suggestion poll add ────────────────────

	#[PublicPage]
	#[NoCSRFRequired]
	public function suggest(string $token): TemplateResponse
	{
		try {
			$this->rate->check($this->ip(), RateLimitService::KIND_SUGGEST);
			[$link, $survey] = $this->resolveLink($token);
			$this->honeypot();
			$this->formTokens->consume($this->param('form_token'), FormTokenService::KIND_SUGGEST, $this->credential($link));
			$questionId = (int)$this->param('question_id');
			$question = $this->questions->find($questionId);
			if ($question === null || $question->getSurveyId() !== (int)$survey->getId()
				|| !in_array($question->getType(), ['suggest_choice', 'suggest_schedule'], true)) {
				throw ValidationException::notFound();
			}
			$cfg = json_decode((string)$question->getPayloadJson(), true) ?: [];
			$this->options->suggest(
				$question, $survey, (array)($cfg['suggest'] ?? []),
				$this->param('text'), /* openSurface */ true, null,
				$this->suggestionDate($question));
			return $this->thanksPage($survey, false);
		} catch (DomainException $e) {
			return $this->submitError($e, 'link');
		} catch (ValidationException) {
			return $this->notFound();
		}
	}

	#[PublicPage]
	#[NoCSRFRequired]
	public function suggestInvitation(string $token): TemplateResponse
	{
		try {
			$this->rate->check($this->ip(), RateLimitService::KIND_SUGGEST);
			[$inv, $survey] = $this->resolveInvitation($token);
			$this->honeypot();
			$tokenHash = $this->tokens->hash($token);
			$this->formTokens->consume($this->param('form_token'), FormTokenService::KIND_SUGGEST, $tokenHash);
			$questionId = (int)$this->param('question_id');
			$question = $this->questions->find($questionId);
			if ($question === null || $question->getSurveyId() !== (int)$survey->getId()
				|| !in_array($question->getType(), ['suggest_choice', 'suggest_schedule'], true)) {
				throw ValidationException::notFound();
			}
			$respondentKey = $this->participation->respondentKey($survey, 'em', $inv->getEmailNorm());
			$participation = $this->participation->findInvitationParticipation(
				(int)$survey->getId(), (int)$inv->getId(), $respondentKey, $inv->getEmailNorm());
			$cfg = json_decode((string)$question->getPayloadJson(), true) ?: [];
			$this->options->suggest(
				$question, $survey, (array)($cfg['suggest'] ?? []),
				$this->param('text'), /* openSurface */ false,
				$participation !== null ? (int)$participation->getId() : null,
				$this->suggestionDate($question), 'invited');
			return $this->thanksPage($survey, false);
		} catch (DomainException $e) {
			return $this->submitError($e, 'invite');
		} catch (ValidationException) {
			return $this->notFound();
		}
	}

	// ── /v/{token}/{optionId} — one-tap e-mail vote ─────────────────

	#[PublicPage]
	#[NoCSRFRequired]
	public function voteOneTap(string $token, string $optionId): TemplateResponse
	{
		try {
			$this->rate->check($this->ip(), RateLimitService::KIND_SUBMIT);
			[$inv, $survey] = $this->resolveInvitation($token);
			// One-tap links prefill a ballot; GET must never cast a vote.
			// Confirmation uses the normal single-use invitation form token.
			$question = null;
			foreach ($this->questions->listForSurvey((int)$survey->getId()) as $q) {
				if ($q->getType() === 'suggest_choice' || $q->getType() === 'single') {
					$question = $q;
					break;
				}
			}
			if ($question === null) {
				throw ValidationException::notFound();
			}
			if ($inv->getStatus() === 'answered' && ($survey->getAllowChange() !== 1 || $survey->getStatus() !== 'open')) {
				return $this->alreadyPage($survey);
			}
			$approved = $question->getType() === 'suggest_choice'
				? array_map(static fn($o): string => (string)$o->getId(), $this->optionMapper->listApproved((int)$question->getId())) : [];
			$answer = $this->types->normalizeAnswer($question->getType(),
				$question->getType() === 'single' ? ['option_id' => $optionId] : ['option_ids' => [$optionId]],
				json_decode((string)$question->getPayloadJson(), true) ?: [], $approved);
			return $this->ballotPage($survey, $this->tokens->hash($token), 'invite', false, false, null, $token,
				[(int)$question->getId() => $answer], $inv->getStatus() === 'answered');
		} catch (DomainException $e) {
			return $this->submitError($e, 'invite');
		} catch (ValidationException) {
			return $this->notFound();
		}
	}

	// ── /u/{token} — unsubscribe ────────────────────────────────────

	#[PublicPage]
	#[NoCSRFRequired]
	public function unsubscribe(string $token): TemplateResponse
	{
		// GET never mutates: mail security scanners and previewers fetch every
		// URL in a message, so a GET that unsubscribes would silently opt people
		// out. The confirm page is uniform for valid and invalid tokens (no
		// unsubscribe oracle); the POST below is the only writer.
		return $this->standalone('guest-unsubscribe-confirm', [
			'token' => $token,
			'theme' => ['source' => 'plain', 'tokens' => ThemeService::PRESETS['cloud']],
		]);
	}

	#[PublicPage]
	#[NoCSRFRequired]
	public function confirmUnsubscribe(string $token): TemplateResponse
	{
		// Uniform response whether the token resolves or not — an
		// unsubscribe oracle must not confirm an address exists.
		try {
			$inv = $this->invitations->findByTokenHash($this->tokens->hash($token));
			if ($inv !== null) {
				$this->optOut->suppress($inv->getEmail(), OptOutService::SCOPE_INSTANCE, null, 'unsubscribe');
			}
		} catch (ValidationException) {
			// fall through — same page
		}
		return $this->standalone('guest-unsubscribed', [
			'theme' => ['source' => 'plain', 'tokens' => ThemeService::PRESETS['cloud']],
		]);
	}

	// ── /embed.js — embed loader script ─────────────────────────────

	#[PublicPage]
	#[NoCSRFRequired]
	public function embedJs(): TemplateResponse
	{
		$res = new TemplateResponse('surveycheck', 'embed-js', [], 'blank');
		$res->addHeader('Content-Type', 'text/javascript; charset=utf-8');
		$res->addHeader('Cache-Control', 'public, max-age=3600');
		return $res;
	}

	// ── resolution helpers ──────────────────────────────────────────

	/**
	 * Uniform-404 link resolution (NN-06): wrong token, revoked, expired,
	 * closed survey, links disabled — all the same not-found throw.
	 *
	 * @return array{0:\OCA\SurveyCheck\Db\ShareLink,1:Survey}
	 * @throws ValidationException
	 */
	private function resolveLink(string $token): array
	{
		if (!$this->config->getBool('public_links')) {
			throw ValidationException::notFound();
		}
		$link = $this->links->findByTokenHash($this->tokens->hash($token));
		$now = new \DateTime('now', new \DateTimeZone('UTC'));
		if ($link === null
			|| $link->getRevokedAt() !== null
			|| ($link->getExpiresAt() !== null && $link->getExpiresAt() < $now)) {
			throw ValidationException::notFound();
		}
		$survey = $this->surveys->find($link->getSurveyId());
		if ($survey === null || !in_array($survey->getStatus(), ['open'], true)
			|| ($survey->getClosesAt() !== null && $survey->getClosesAt() <= $now)) {
			throw ValidationException::notFound();
		}
		return [$link, $survey];
	}

	/**
	 * @return array{0:\OCA\SurveyCheck\Db\Invitation,1:Survey}
	 * @throws ValidationException
	 */
	private function resolveInvitation(string $token): array
	{
		if (!$this->config->getBool('external_invites')) {
			throw ValidationException::notFound();
		}
		$inv = $this->invitations->findByTokenHash($this->tokens->hash($token));
		if ($inv === null || !in_array($inv->getStatus(), ['pending', 'sent', 'bounced', 'answered'], true)) {
			throw ValidationException::notFound();
		}
		$survey = $this->surveys->find($inv->getSurveyId());
		if ($survey === null || !in_array($survey->getStatus(), ['open', 'closed'], true)
			|| ($survey->getStatus() !== 'open' && $inv->getStatus() !== 'answered')
			|| ($survey->getStatus() === 'open' && $survey->getClosesAt() !== null && $survey->getClosesAt() <= $now)) {
			throw ValidationException::notFound();
		}
		return [$inv, $survey];
	}

	/**
	 * The code-entry route token resolves the SURVEY (a survey-scoped
	 * public handle), not a code. Code entry itself is NN-17-uniform.
	 *
	 * @throws ValidationException
	 */
	private function resolveCodeSurvey(string $token): Survey
	{
		// Code-entry URLs use the survey's code-entry share link.
		$link = $this->links->findByTokenHash($this->tokens->hash($token));
		$now = new \DateTime('now', new \DateTimeZone('UTC'));
		if ($link === null || $link->getRevokedAt() !== null
			|| ($link->getExpiresAt() !== null && $link->getExpiresAt() <= $now)) {
			throw ValidationException::notFound();
		}
		$survey = $this->surveys->find($link->getSurveyId());
		if ($survey === null || $survey->getStatus() !== 'open'
			|| ($survey->getClosesAt() !== null && $survey->getClosesAt() <= $now)) {
			throw ValidationException::notFound();
		}
		return $survey;
	}

	private function credential(object $link): string
	{
		return (string)$link->getTokenHash();
	}

	private function ip(): string
	{
		return (string)$this->request->getRemoteAddress();
	}

	private function param(string $name): string
	{
		$v = $this->request->getParam($name, '');
		return is_string($v) ? $v : '';
	}

	/**
	 * @return array<int|string,mixed>
	 */
	private function answersParam(): array
	{
		$v = $this->request->getParam('answers', []);
		return is_array($v) ? $v : [];
	}

	/** Honeypot — a filled hidden field = bot, uniform rejection. */
	private function honeypot(): void
	{
		if ($this->param('website') !== '') {
			throw ValidationException::notFound();
		}
	}

	// ── renderers ───────────────────────────────────────────────────

	/**
	 * Deterministic shuffle identity for respondent-facing ballots.
	 *
	 * Invitation credentials are respondent-scoped, so they give the full NN-14
	 * guarantee: stable for this invitee, different from other invitees. Open
	 * links and code-entry pages deliberately have no storable respondent
	 * identity before the ballot is cast; their credential is channel-scoped.
	 * Using it is the privacy-preserving approximation: the order is stable and
	 * no longer global insertion order, while we do not invent or store an IP,
	 * browser-fingerprint, user-agent, or pseudonymous respondent key merely to
	 * shuffle a ballot. The documented limitation is that respondents entering
	 * through the same anonymous channel share that channel rotation.
	 */
	private function ballotOrderKey(string $credentialHash, string $channel): string
	{
		return $channel . '|' . $credentialHash;
	}

	private function questionDefsFor(Survey $survey, string $ballotOrderKey): array
	{
		$questionDefs = [];
		foreach ($this->questions->listForSurvey((int)$survey->getId()) as $q) {
			$type = $q->getType();
			$payload = json_decode((string)$q->getPayloadJson(), true) ?: [];
			$approved = null;
			if (in_array($type, ['suggest_choice', 'suggest_schedule'], true)) {
				$approved = [];
				$pinSeeds = (($payload['suggest'] ?? [])['pin_seed'] ?? true) === true;
				foreach ($this->options->ballotOrder($q, $ballotOrderKey, $pinSeeds) as $o) {
					$isSeed = $o->getSource() === 'seed';
					$approved[] = [
						'id' => (int)$o->getId(),
						'text' => $o->getText(),
						'date' => $o->getDateValue()?->format('Y-m-d'),
						'pinned' => $pinSeeds && ($o->getPinned() === 1 || $isSeed),
						'organizer_set' => $isSeed,
					];
				}
			}
			$questionDefs[] = [
				'id' => (int)$q->getId(),
				'ord' => $q->getOrd(),
				'type' => $type,
				'section' => $q->getSection(),
				'section_title' => $q->getSectionTitle(),
				'title' => $q->getTitle(),
				'help' => $q->getHelpText(),
				'required' => $q->getRequired() === 1,
				'payload' => $payload,
				'approved_options' => $approved,
				'info_html' => $type === 'info'
					? $this->infoHtml((string)($q->getPayloadJson() ?? '')) : null,
			];
		}
		return $questionDefs;
	}

	private function ballotPage(Survey $survey, string $credentialHash, string $channel, bool $embed, bool $kiosk, ?string $frameAncestors = null, ?string $token = null, array $initialAnswers = [], bool $needsAmendKey = false): TemplateResponse
	{
		$questionDefs = $this->questionDefsFor($survey, $this->ballotOrderKey($credentialHash, $channel));
		return $this->standalone('guest-ballot', $this->boot($survey) + [
			'questions' => $questionDefs,
			'initial_answers' => $initialAnswers,
			'prefilled_vote' => $initialAnswers !== [],
			'form_token' => $this->formTokens->mint(FormTokenService::KIND_SUBMIT, $this->ip(), $credentialHash),
			'suggest_token' => $this->formTokens->mint(FormTokenService::KIND_SUGGEST, $this->ip(), $credentialHash),
			'submit_url' => $token !== null ? $this->urlGenerator->linkToRoute(
				'surveycheck.public.' . ($channel === 'invite' ? 'submitInvitation' : 'submitLink'),
				['token' => $token]) : '',
			'suggest_url' => $token !== null && in_array($channel, ['link', 'invite'], true)
				? $this->urlGenerator->linkToRoute(
					$channel === 'link' ? 'surveycheck.public.suggest' : 'surveycheck.public.suggestInvitation',
					['token' => $token])
				: '',
			'channel' => $channel,
			'embed' => $embed,
			'kiosk' => $kiosk,
			'needs_amend_key' => $needsAmendKey,
		], $survey, $frameAncestors);
	}

	private function suggestionDate(\OCA\SurveyCheck\Db\Question $question): ?\DateTime
	{
		$raw = trim($this->param('date'));
		if ($raw === '') {
			return null;
		}
		$date = \DateTime::createFromFormat('!Y-m-d', $raw, new \DateTimeZone('UTC'));
		if ($date === false || $date->format('Y-m-d') !== $raw) {
			throw ValidationException::field('date', 'date_invalid');
		}
		return $date;
	}

	private function infoHtml(string $payloadJson): string
	{
		$payload = json_decode($payloadJson, true);
		return $this->sanitize->markdownSubset((string)($payload['markdown'] ?? ''));
	}

	private function boot(Survey $survey): array
	{
		return [
			'theme' => $this->themes->resolve($survey),
			'survey_title' => $survey->getTitle(),
			'survey_description' => $survey->getDescription(),
			'thank_you' => $survey->getThankYouText(),
			'allow_change' => $survey->getAllowChange() === 1,
			'branding' => $this->config->getBool('guest_page_branding'),
			'org_name' => $this->config->get('org_name'),
			'tier' => $survey->getTier(),
		];
	}

	private function thanksPage(Survey $survey, bool $amended, ?string $resetUrl = null, ?string $amendKey = null): TemplateResponse
	{
		return $this->standalone('guest-thanks', $this->boot($survey) + [
			'amended' => $amended,
			'redirect_url' => $survey->getRedirectUrl(),
			'reset_url' => $resetUrl,
			'amend_key' => $amendKey,
		], $survey);
	}

	private function alreadyPage(Survey $survey): TemplateResponse
	{
		return $this->standalone('guest-already', $this->boot($survey), $survey);
	}

	private function submitError(DomainException $e, string $channel): TemplateResponse
	{
		if ($e->httpStatus === 404) {
			return $this->notFound();
		}
		if ($e->httpStatus === 429) {
			return $this->limited($e);
		}
		// Every non-429 submit failure lands on the honest state page —
		// already_answered / closed / code_invalid all get the uniform
		// "can't take your answer" page; a token oracle learns nothing.
		$res = $this->standalone('guest-error', [
			'error_code' => $e->errorCode,
			'theme' => ['source' => 'plain', 'tokens' => ThemeService::PRESETS['cloud']],
		]);
		$res->setStatus($e->httpStatus);
		return $res;
	}

	private function limited(DomainException $e): TemplateResponse
	{
		if ($e->httpStatus === 404) {
			return $this->notFound();
		}
		$res = $this->standalone('guest-limited', [
			'retry_after' => $e->retryAfterSeconds,
			'theme' => ['source' => 'plain', 'tokens' => ThemeService::PRESETS['cloud']],
		]);
		$res->setStatus($e->httpStatus);
		if ($e->retryAfterSeconds !== null && $e->retryAfterSeconds > 0) {
			$res->addHeader('Retry-After', (string)$e->retryAfterSeconds);
		}
		return $res;
	}

	private function notFound(): TemplateResponse
	{
		$res = $this->standalone('guest-notfound', [
			'theme' => ['source' => 'plain', 'tokens' => ThemeService::PRESETS['cloud']],
		]);
		$res->setStatus(404);
		return $res;
	}

	private function standalone(string $template, array $params, ?Survey $survey = null, ?string $frameAncestors = null): TemplateResponse
	{
		Util::addStyle('surveycheck', 'common/tokens');
		Util::addStyle('surveycheck', 'guest');
		Util::addScript('surveycheck', 'common/field-errors');
		Util::addScript('surveycheck', 'guest');
		$res = new TemplateResponse('surveycheck', $template,
			array_merge(['urlGenerator' => $this->urlGenerator], $params),
			TemplateResponse::RENDER_AS_GUEST);
		$res->addHeader('Cache-Control', 'no-store');
		$res->addHeader('X-Content-Type-Options', 'nosniff');
		$res->addHeader('Referrer-Policy', 'no-referrer');
		// NN-22: frame-ancestors is a CSP directive, not a standalone HTTP
		// header. The policy defaults to 'self'; embed mode adds exactly the
		// declared https ancestors — never '*' and never absent on guests.
		$csp = new ContentSecurityPolicy();
		$csp->addAllowedScriptDomain("'self'");
		$csp->addAllowedStyleDomain("'self'");
		$csp->addAllowedImageDomain("'self'");
		$csp->addAllowedImageDomain('data:');
		$csp->addAllowedConnectDomain("'self'");
		$csp->addAllowedFontDomain("'self'");
		foreach (preg_split('/\s+/', trim($frameAncestors ?? '')) ?: [] as $ancestor) {
			if ($ancestor !== '' && $ancestor !== "'self'") {
				$csp->addAllowedFrameAncestorDomain($ancestor);
			}
		}
		$res->setContentSecurityPolicy($csp);
		return $res;
	}
}
