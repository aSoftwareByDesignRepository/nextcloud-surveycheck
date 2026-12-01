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
 * @method string getSourceApp()
 * @method void setSourceApp(string $v)
 * @method string getSourceEvent()
 * @method void setSourceEvent(string $v)
 * @method string getResolver()
 * @method void setResolver(string $v)
 * @method string getConfigJson()
 * @method void setConfigJson(string $v)
 * @method string getStatus()
 * @method void setStatus(string $v)
 * @method ?\DateTime getLastFiredAt()
 * @method void setLastFiredAt(?\DateTime $v)
 * @method string getCreatedBy()
 * @method void setCreatedBy(string $v)
 * @method \DateTime getCreatedAt()
 * @method void setCreatedAt(\DateTime $v)
 */
class Trigger extends Entity
{
	protected $surveyId;
	protected $sourceApp;
	protected $sourceEvent;
	protected $resolver;
	protected $configJson;
	protected $status;
	protected $lastFiredAt;
	protected $createdBy;
	protected $createdAt;

	public function __construct()
	{
		$this->addType('id', 'integer');
		$this->addType('surveyId', 'integer');
		$this->addType('lastFiredAt', 'datetime');
		$this->addType('createdAt', 'datetime');
	}
}
