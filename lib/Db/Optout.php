<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\Db;

use OCP\AppFramework\Db\Entity;

/**
 * @method string getEmailHash()
 * @method void setEmailHash(string $v)
 * @method string getScope()
 * @method void setScope(string $v)
 * @method ?int getSurveyId()
 * @method void setSurveyId(?int $v)
 * @method string getSource()
 * @method void setSource(string $v)
 * @method \DateTime getCreatedAt()
 * @method void setCreatedAt(\DateTime $v)
 */
class Optout extends Entity
{
	protected $emailHash;
	protected $scope;
	protected $surveyId;
	protected $source;
	protected $createdAt;

	public function __construct()
	{
		$this->addType('id', 'integer');
		$this->addType('surveyId', 'integer');
		$this->addType('createdAt', 'datetime');
	}
}
