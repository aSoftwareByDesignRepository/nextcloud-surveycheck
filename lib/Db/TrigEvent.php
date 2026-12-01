<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\Db;

use OCP\AppFramework\Db\Entity;

/**
 * @method int getTriggerId()
 * @method void setTriggerId(int $v)
 * @method string getEventId()
 * @method void setEventId(string $v)
 * @method int getInvitees()
 * @method void setInvitees(int $v)
 * @method int getTruncated()
 * @method void setTruncated(int $v)
 * @method ?\DateTime getFireAfter()
 * @method void setFireAfter(?\DateTime $v)
 * @method ?string getPayloadJson()
 * @method void setPayloadJson(?string $v)
 * @method ?\DateTime getFiredAt()
 * @method void setFiredAt(?\DateTime $v)
 */
class TrigEvent extends Entity
{
	protected $triggerId;
	protected $eventId;
	protected $invitees;
	protected $truncated;
	protected $fireAfter;
	protected $firedAt;
	protected $payloadJson;

	public function __construct()
	{
		$this->addType('id', 'integer');
		$this->addType('triggerId', 'integer');
		$this->addType('invitees', 'integer');
		$this->addType('truncated', 'integer');
		$this->addType('fireAfter', 'datetime');
		$this->addType('firedAt', 'datetime');
	}
}
