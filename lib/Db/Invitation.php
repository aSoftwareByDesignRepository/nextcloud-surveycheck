<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\Db;

use OCP\AppFramework\Db\Entity;

/**
 * @method int getSurveyId()
 * @method void setSurveyId(int $v)
 * @method string getEmail()
 * @method void setEmail(string $v)
 * @method string getEmailNorm()
 * @method void setEmailNorm(string $v)
 * @method ?string getDisplayName()
 * @method void setDisplayName(?string $v)
 * @method ?string getOrgUnit()
 * @method void setOrgUnit(?string $v)
 * @method string getTokenHash()
 * @method void setTokenHash(string $v)
 * @method string getStatus()
 * @method void setStatus(string $v)
 * @method string getWave()
 * @method void setWave(string $v)
 * @method ?\DateTime getSendAfter()
 * @method void setSendAfter(?\DateTime $v)
 * @method ?\DateTime getSentAt()
 * @method void setSentAt(?\DateTime $v)
 * @method ?\DateTime getAnsweredAt()
 * @method void setAnsweredAt(?\DateTime $v)
 * @method int getRemindedCount()
 * @method void setRemindedCount(int $v)
 * @method ?\DateTime getLastRemindedAt()
 * @method void setLastRemindedAt(?\DateTime $v)
 * @method string getCreatedBy()
 * @method void setCreatedBy(string $v)
 * @method \DateTime getCreatedAt()
 * @method void setCreatedAt(\DateTime $v)
 */
class Invitation extends Entity
{
	protected $surveyId;
	protected $email;
	protected $emailNorm;
	protected $displayName;
	protected $orgUnit;
	protected $tokenHash;
	protected $status;
	protected $wave;
	protected $sendAfter;
	protected $sentAt;
	protected $answeredAt;
	protected $remindedCount;
	protected $lastRemindedAt;
	protected $createdBy;
	protected $createdAt;

	public function __construct()
	{
		$this->addType('id', 'integer');
		$this->addType('surveyId', 'integer');
		$this->addType('sendAfter', 'datetime');
		$this->addType('sentAt', 'datetime');
		$this->addType('answeredAt', 'datetime');
		$this->addType('remindedCount', 'integer');
		$this->addType('lastRemindedAt', 'datetime');
		$this->addType('createdAt', 'datetime');
	}
}
