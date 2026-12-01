<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\Db;

use OCP\AppFramework\Db\Entity;

/**
 * @method int getPanelId()
 * @method void setPanelId(int $v)
 * @method ?string getEmailNorm()
 * @method void setEmailNorm(?string $v)
 * @method ?string getDisplayName()
 * @method void setDisplayName(?string $v)
 * @method ?string getUid()
 * @method void setUid(?string $v)
 */
class PanelMember extends Entity
{
	protected $panelId;
	protected $emailNorm;
	protected $displayName;
	protected $uid;

	public function __construct()
	{
		$this->addType('id', 'integer');
		$this->addType('panelId', 'integer');
	}
}
