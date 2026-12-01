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
 * @method string getGranteeType()
 * @method void setGranteeType(string $v)
 * @method string getGranteeId()
 * @method void setGranteeId(string $v)
 * @method string getLevel()
 * @method void setLevel(string $v)
 * @method string getGrantedBy()
 * @method void setGrantedBy(string $v)
 * @method \DateTime getGrantedAt()
 * @method void setGrantedAt(\DateTime $v)
 */
class SurveyAcl extends Entity
{
	protected $surveyId;
	protected $granteeType;
	protected $granteeId;
	protected $level;
	protected $grantedBy;
	protected $grantedAt;

	public function __construct()
	{
		$this->addType('id', 'integer');
		$this->addType('surveyId', 'integer');
		$this->addType('grantedAt', 'datetime');
	}
}
