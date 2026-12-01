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
 * @method int getOrd()
 * @method void setOrd(int $v)
 * @method int getSection()
 * @method void setSection(int $v)
 * @method ?string getSectionTitle()
 * @method void setSectionTitle(?string $v)
 * @method string getType()
 * @method void setType(string $v)
 * @method string getTitle()
 * @method void setTitle(string $v)
 * @method ?string getHelpText()
 * @method void setHelpText(?string $v)
 * @method int getRequired()
 * @method void setRequired(int $v)
 * @method int getDemographic()
 * @method void setDemographic(int $v)
 * @method ?string getPayloadJson()
 * @method void setPayloadJson(?string $v)
 */
class Question extends Entity
{
	protected $surveyId;
	protected $ord;
	protected $section;
	protected $sectionTitle;
	protected $type;
	protected $title;
	protected $helpText;
	protected $required;
	protected $demographic;
	protected $payloadJson;

	public function __construct()
	{
		$this->addType('id', 'integer');
		$this->addType('surveyId', 'integer');
		$this->addType('ord', 'integer');
		$this->addType('section', 'integer');
		$this->addType('required', 'integer');
		$this->addType('demographic', 'integer');
	}
}
