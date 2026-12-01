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
 * @method string getBody()
 * @method void setBody(string $v)
 * @method ?string getSummaryJson()
 * @method void setSummaryJson(?string $v)
 * @method string getPublishedBy()
 * @method void setPublishedBy(string $v)
 * @method \DateTime getPublishedAt()
 * @method void setPublishedAt(\DateTime $v)
 */
class Outcome extends Entity
{
	protected $surveyId;
	protected $body;
	protected $summaryJson;
	protected $publishedBy;
	protected $publishedAt;

	public function __construct()
	{
		$this->addType('id', 'integer');
		$this->addType('surveyId', 'integer');
		$this->addType('publishedAt', 'datetime');
	}
}
