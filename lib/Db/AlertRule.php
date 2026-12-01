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
 * @method string getKind()
 * @method void setKind(string $v)
 * @method ?int getThresholdNum()
 * @method void setThresholdNum(?int $v)
 * @method ?int getDaysLeft()
 * @method void setDaysLeft(?int $v)
 * @method string getChannel()
 * @method void setChannel(string $v)
 * @method ?string getLastFiredKey()
 * @method void setLastFiredKey(?string $v)
 * @method int getActive()
 * @method void setActive(int $v)
 * @method string getCreatedBy()
 * @method void setCreatedBy(string $v)
 * @method \DateTime getCreatedAt()
 * @method void setCreatedAt(\DateTime $v)
 */
class AlertRule extends Entity
{
	protected $surveyId;
	protected $kind;
	protected $thresholdNum;
	protected $daysLeft;
	protected $channel;
	protected $lastFiredKey;
	protected $active;
	protected $createdBy;
	protected $createdAt;

	public function __construct()
	{
		$this->addType('id', 'integer');
		$this->addType('surveyId', 'integer');
		$this->addType('thresholdNum', 'integer');
		$this->addType('daysLeft', 'integer');
		$this->addType('active', 'integer');
		$this->addType('createdAt', 'datetime');
	}
}
