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
 * @method string getRefType()
 * @method void setRefType(string $v)
 * @method ?int getRefId()
 * @method void setRefId(?int $v)
 * @method ?string getRespondentUid()
 * @method void setRespondentUid(?string $v)
 * @method string getRespondentKey()
 * @method void setRespondentKey(string $v)
 * @method string getStatus()
 * @method void setStatus(string $v)
 * @method string getWave()
 * @method void setWave(string $v)
 * @method ?\DateTime getInvitedAt()
 * @method void setInvitedAt(?\DateTime $v)
 * @method ?\DateTime getAnsweredAt()
 * @method void setAnsweredAt(?\DateTime $v)
 * @method ?\DateTime getDeclinedAt()
 * @method void setDeclinedAt(?\DateTime $v)
 * @method int getRemindedCount()
 * @method void setRemindedCount(int $v)
 * @method ?\DateTime getLastRemindedAt()
 * @method void setLastRemindedAt(?\DateTime $v)
 * @method string getSource()
 * @method void setSource(string $v)
 * @method \DateTime getCreatedAt()
 * @method void setCreatedAt(\DateTime $v)
 */
class Participation extends Entity
{
	protected $surveyId;
	protected $refType;
	protected $refId;
	protected $respondentUid;
	protected $respondentKey;
	protected $status;
	protected $wave;
	protected $invitedAt;
	protected $answeredAt;
	protected $declinedAt;
	protected $remindedCount;
	protected $lastRemindedAt;
	protected $source;
	protected $createdAt;

	public function __construct()
	{
		$this->addType('id', 'integer');
		$this->addType('surveyId', 'integer');
		$this->addType('refId', 'integer');
		$this->addType('invitedAt', 'datetime');
		$this->addType('answeredAt', 'datetime');
		$this->addType('declinedAt', 'datetime');
		$this->addType('remindedCount', 'integer');
		$this->addType('lastRemindedAt', 'datetime');
		$this->addType('createdAt', 'datetime');
	}
}
