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
 * @method string getTargetType()
 * @method void setTargetType(string $v)
 * @method string getTargetId()
 * @method void setTargetId(string $v)
 * @method ?\DateTime getDueAt()
 * @method void setDueAt(?\DateTime $v)
 * @method string getWave()
 * @method void setWave(string $v)
 * @method string getCreatedBy()
 * @method void setCreatedBy(string $v)
 * @method \DateTime getCreatedAt()
 * @method void setCreatedAt(\DateTime $v)
 */
class Assignment extends Entity
{
	protected $surveyId;
	protected $targetType;
	protected $targetId;
	protected $dueAt;
	protected $wave;
	protected $createdBy;
	protected $createdAt;

	public function __construct()
	{
		$this->addType('id', 'integer');
		$this->addType('surveyId', 'integer');
		$this->addType('dueAt', 'datetime');
		$this->addType('createdAt', 'datetime');
	}
}
