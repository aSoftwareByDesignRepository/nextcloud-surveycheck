<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\Db;

use OCP\AppFramework\Db\Entity;

/**
 * @method ?int getSurveyId()
 * @method void setSurveyId(?int $v)
 * @method string getKind()
 * @method void setKind(string $v)
 * @method string getStatus()
 * @method void setStatus(string $v)
 * @method string getPayloadJson()
 * @method void setPayloadJson(string $v)
 * @method ?string getResultJson()
 * @method void setResultJson(?string $v)
 * @method ?string getError()
 * @method void setError(?string $v)
 * @method string getCreatedBy()
 * @method void setCreatedBy(string $v)
 * @method \DateTime getCreatedAt()
 * @method void setCreatedAt(\DateTime $v)
 * @method ?\DateTime getFinishedAt()
 * @method void setFinishedAt(?\DateTime $v)
 */
class AiJob extends Entity
{
	protected $surveyId;
	protected $kind;
	protected $status;
	protected $payloadJson;
	protected $resultJson;
	protected $error;
	protected $createdBy;
	protected $createdAt;
	protected $finishedAt;

	public function __construct()
	{
		$this->addType('id', 'integer');
		$this->addType('surveyId', 'integer');
		$this->addType('createdAt', 'datetime');
		$this->addType('finishedAt', 'datetime');
	}
}
