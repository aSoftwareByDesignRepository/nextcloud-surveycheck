<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\Db;

use OCP\AppFramework\Db\Entity;

/**
 * @method int getResponseId()
 * @method void setResponseId(int $v)
 * @method int getQuestionId()
 * @method void setQuestionId(int $v)
 * @method string getValueJson()
 * @method void setValueJson(string $v)
 */
class Answer extends Entity
{
	protected $responseId;
	protected $questionId;
	protected $valueJson;

	public function __construct()
	{
		$this->addType('id', 'integer');
		$this->addType('responseId', 'integer');
		$this->addType('questionId', 'integer');
	}
}
