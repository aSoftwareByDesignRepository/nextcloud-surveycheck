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
 * @method string getTokenHash()
 * @method void setTokenHash(string $v)
 * @method string getPurpose()
 * @method void setPurpose(string $v)
 * @method ?string getAllowedDomains()
 * @method void setAllowedDomains(?string $v)
 * @method int getKiosk()
 * @method void setKiosk(int $v)
 * @method ?string getLabel()
 * @method void setLabel(?string $v)
 * @method ?\DateTime getExpiresAt()
 * @method void setExpiresAt(?\DateTime $v)
 * @method ?\DateTime getRevokedAt()
 * @method void setRevokedAt(?\DateTime $v)
 * @method string getCreatedBy()
 * @method void setCreatedBy(string $v)
 * @method \DateTime getCreatedAt()
 * @method void setCreatedAt(\DateTime $v)
 */
class ShareLink extends Entity
{
	protected $surveyId;
	protected $tokenHash;
	protected $purpose;
	protected $allowedDomains;
	protected $kiosk;
	protected $label;
	protected $expiresAt;
	protected $revokedAt;
	protected $createdBy;
	protected $createdAt;

	public function __construct()
	{
		$this->addType('id', 'integer');
		$this->addType('surveyId', 'integer');
		$this->addType('kiosk', 'integer');
		$this->addType('expiresAt', 'datetime');
		$this->addType('revokedAt', 'datetime');
		$this->addType('createdAt', 'datetime');
	}
}
