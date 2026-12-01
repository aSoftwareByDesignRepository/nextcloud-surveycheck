<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\Db;

use OCP\AppFramework\Db\Entity;

/**
 * @method string getKind()
 * @method void setKind(string $v)
 * @method ?int getSurveyId()
 * @method void setSurveyId(?int $v)
 * @method ?int getParticipationId()
 * @method void setParticipationId(?int $v)
 * @method ?int getInvitationId()
 * @method void setInvitationId(?int $v)
 * @method ?string getToEmail()
 * @method void setToEmail(?string $v)
 * @method ?string getToUid()
 * @method void setToUid(?string $v)
 * @method string getPayloadJson()
 * @method void setPayloadJson(string $v)
 * @method string getStatus()
 * @method void setStatus(string $v)
 * @method int getAttempts()
 * @method void setAttempts(int $v)
 * @method ?\DateTime getSendAfter()
 * @method void setSendAfter(?\DateTime $v)
 * @method ?\DateTime getSentAt()
 * @method void setSentAt(?\DateTime $v)
 * @method ?string getLastError()
 * @method void setLastError(?string $v)
 * @method ?string getDedupeKey()
 * @method void setDedupeKey(?string $v)
 * @method \DateTime getCreatedAt()
 * @method void setCreatedAt(\DateTime $v)
 */
class Outbox extends Entity
{
	protected $kind;
	protected $surveyId;
	protected $participationId;
	protected $invitationId;
	protected $toEmail;
	protected $toUid;
	protected $payloadJson;
	protected $status;
	protected $attempts;
	protected $sendAfter;
	protected $sentAt;
	protected $lastError;
	protected $dedupeKey;
	protected $createdAt;

	public function __construct()
	{
		$this->addType('id', 'integer');
		$this->addType('surveyId', 'integer');
		$this->addType('participationId', 'integer');
		$this->addType('invitationId', 'integer');
		$this->addType('attempts', 'integer');
		$this->addType('sendAfter', 'datetime');
		$this->addType('sentAt', 'datetime');
		$this->addType('createdAt', 'datetime');
	}
}
