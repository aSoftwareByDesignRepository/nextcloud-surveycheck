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
 * @method ?string getIdentityKey()
 * @method void setIdentityKey(?string $v)
 * @method ?string getAmendHmac()
 * @method void setAmendHmac(?string $v)
 * @method string getSource()
 * @method void setSource(string $v)
 * @method ?int getSupersededBy()
 * @method void setSupersededBy(?int $v)
 * @method ?\DateTime getSupersededAt()
 * @method void setSupersededAt(?\DateTime $v)
 * @method ?\DateTime getSubmittedAt()
 * @method void setSubmittedAt(?\DateTime $v)
 */
class Response extends Entity
{
	protected $surveyId;
	protected $identityKey;
	protected $amendHmac;
	protected $source;
	protected $supersededBy;
	protected $supersededAt;
	protected $submittedAt;

	public function __construct()
	{
		$this->addType('id', 'integer');
		$this->addType('surveyId', 'integer');
		$this->addType('supersededBy', 'integer');
		$this->addType('supersededAt', 'datetime');
		$this->addType('submittedAt', 'datetime');
	}
}
