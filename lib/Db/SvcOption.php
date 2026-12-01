<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\Db;

use OCP\AppFramework\Db\Entity;

/**
 * @method int getQuestionId()
 * @method void setQuestionId(int $v)
 * @method string getSource()
 * @method void setSource(string $v)
 * @method ?string getText()
 * @method void setText(?string $v)
 * @method ?\DateTime getDateValue()
 * @method void setDateValue(?\DateTime $v)
 * @method ?int getProposedByPart()
 * @method void setProposedByPart(?int $v)
 * @method string getStatus()
 * @method void setStatus(string $v)
 * @method ?int getMergedIntoOptionId()
 * @method void setMergedIntoOptionId(?int $v)
 * @method int getPinned()
 * @method void setPinned(int $v)
 * @method int getOrd()
 * @method void setOrd(int $v)
 * @method \DateTime getCreatedAt()
 * @method void setCreatedAt(\DateTime $v)
 * @method \DateTime getUpdatedAt()
 * @method void setUpdatedAt(\DateTime $v)
 */
class SvcOption extends Entity
{
	protected $questionId;
	protected $source;
	protected $text;
	protected $dateValue;
	protected $proposedByPart;
	protected $status;
	protected $mergedIntoOptionId;
	protected $pinned;
	protected $ord;
	protected $createdAt;
	protected $updatedAt;

	public function __construct()
	{
		$this->addType('id', 'integer');
		$this->addType('questionId', 'integer');
		$this->addType('dateValue', 'datetime');
		$this->addType('proposedByPart', 'integer');
		$this->addType('mergedIntoOptionId', 'integer');
		$this->addType('pinned', 'integer');
		$this->addType('ord', 'integer');
		$this->addType('createdAt', 'datetime');
		$this->addType('updatedAt', 'datetime');
	}
}
