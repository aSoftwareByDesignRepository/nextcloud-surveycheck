<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\Service;

use OCA\SurveyCheck\Db\Invitation;
use OCA\SurveyCheck\Db\Participation;
use OCA\SurveyCheck\Db\VoteCode;

/**
 * Channel-specific submit context — exactly one delivery handle is set.
 * The engine reads identity shape from the SURVEY TIER, not from this
 * object; this only carries "which credential claimed the ballot".
 */
final class SubmissionContext
{
	public function __construct(
		public readonly ?Participation $participation = null,
		public readonly ?Invitation $invitation = null,
		public readonly ?VoteCode $voteCode = null,
		/** For open-link submits: pre-minted respondent_key + link row id. */
		public readonly ?string $openLinkKey = null,
		public readonly ?int $shareLinkId = null,
		/** respondent_key for identified/confidential identity_key. */
		public readonly ?string $respondentKey = null,
		/** credential hash bound to the form token / idempotency scope. */
		public readonly ?string $credentialHash = null,
		/** Respondent-held anonymous amendment capability; never persisted raw. */
		public readonly ?string $amendKey = null,
		public readonly string $source = 'web',
		public readonly ?string $actorUid = null,
	) {
	}
}
