<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\Db;

use OCP\AppFramework\Db\Entity;

/**
 * @method string getIkey()
 * @method void setIkey(string $v)
 * @method string getScope()
 * @method void setScope(string $v)
 * @method ?int getRefId()
 * @method void setRefId(?int $v)
 * @method \DateTime getCreatedAt()
 * @method void setCreatedAt(\DateTime $v)
 */
class IdemKey extends Entity
{
	protected $ikey;
	protected $scope;
	protected $refId;
	protected $createdAt;

	public function __construct()
	{
		$this->addType('id', 'integer');
		$this->addType('refId', 'integer');
		$this->addType('createdAt', 'datetime');
	}
}
