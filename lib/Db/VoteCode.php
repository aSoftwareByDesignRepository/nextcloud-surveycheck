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
 * @method string getCodeHash()
 * @method void setCodeHash(string $v)
 * @method string getBatchId()
 * @method void setBatchId(string $v)
 * @method string getStatus()
 * @method void setStatus(string $v)
 * @method \DateTime getCreatedAt()
 * @method void setCreatedAt(\DateTime $v)
 * @method ?\DateTime getUsedAt()
 * @method void setUsedAt(?\DateTime $v)
 */
class VoteCode extends Entity
{
	protected $surveyId;
	protected $codeHash;
	protected $batchId;
	protected $status;
	protected $createdAt;
	protected $usedAt;

	public function __construct()
	{
		$this->addType('id', 'integer');
		$this->addType('surveyId', 'integer');
		$this->addType('createdAt', 'datetime');
		$this->addType('usedAt', 'datetime');
	}
}
