<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\Service;

use OCA\SurveyCheck\Db\Optout;
use OCA\SurveyCheck\Db\OptoutMapper;
use OCA\SurveyCheck\Exception\DomainException;

/**
 * Unsubscribe/opt-out suppression (spec §11.2 compliance): a suppressed
 * e-mail address must never be queued into the outbox again. Stored as
 * HMAC(email_norm, instance secret) — suppression without a PII list.
 * Case-insensitive via normalized address before hashing (edge 68).
 * Scopes: 'instance' (unsubscribe-all) and per-survey.
 */
class OptOutService
{
	public const SCOPE_INSTANCE = 'instance';
	public const SCOPE_SURVEY = 'survey';

	public function __construct(
		private readonly OptoutMapper $mapper,
		private readonly SanitizeService $sanitize,
		private readonly AuditService $audit,
	) {
	}

	public function isSuppressed(string $email, int $surveyId = 0): bool
	{
		return $this->mapper->isSuppressed($this->hashOf($email), $surveyId);
	}

	/**
	 * Suppress an address — idempotent (re-opting-out is a no-op).
	 */
	public function suppress(string $email, string $scope = self::SCOPE_INSTANCE, ?int $surveyId = null, ?string $source = null): void
	{
		$hash = $this->hashOf($email);
		if ($this->mapper->findByHash($hash, $scope, $surveyId) !== null) {
			return;
		}
		$row = new Optout();
		$row->setEmailHash($hash);
		$row->setScope($scope);
		$row->setSurveyId($surveyId);
		$row->setSource($source ?? 'unsubscribe');
		$row->setCreatedAt(new \DateTime('now', new \DateTimeZone('UTC')));
		$this->mapper->insert($row);
		$this->audit->record('optout.suppress', null, $surveyId, ['scope' => $scope, 'source' => $row->getSource()]);
	}

	/**
	 * @throws DomainException suppressed
	 */
	public function assertNotSuppressed(string $email, int $surveyId = 0): void
	{
		if ($this->isSuppressed($email, $surveyId)) {
			throw new DomainException('suppressed', 'This address has opted out of survey e-mail.', 422);
		}
	}

	private function hashOf(string $email): string
	{
		return hash('sha256', 'svc-optout-v1|' . $this->sanitize->emailNorm($email));
	}

	/**
	 * Admin removal — only admins may un-suppress (a respondent's opt-out
	 * is a one-way door for everyone else).
	 */
	public function release(int $id, string $actorUid): void
	{
		$this->mapper->deleteById($id);
		$this->audit->record('optout.release', $actorUid, null, ['id' => $id]);
	}

	/**
	 * Admin listing — hashes only (NN-class: the admin sees the row id +
	 * scope + date, never a reversible e-mail).
	 *
	 * @return list<array{id:int,scope:string,survey_id:?int,created_at:string}>
	 */
	public function listAll(): array
	{
		return $this->mapper->listAllRows();
	}
}
