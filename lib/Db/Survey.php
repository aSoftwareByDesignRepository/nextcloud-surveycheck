<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\Db;

use OCP\AppFramework\Db\Entity;

/**
 * @method string getOwnerUid()
 * @method void setOwnerUid(string $v)
 * @method string getTitle()
 * @method void setTitle(string $v)
 * @method ?string getDescription()
 * @method void setDescription(?string $v)
 * @method string getStatus()
 * @method void setStatus(string $v)
 * @method string getTier()
 * @method void setTier(string $v)
 * @method string getResultsVisibility()
 * @method void setResultsVisibility(string $v)
 * @method int getAllowChange()
 * @method void setAllowChange(int $v)
 * @method int getOneResponse()
 * @method void setOneResponse(int $v)
 * @method ?\DateTime getOpensAt()
 * @method void setOpensAt(?\DateTime $v)
 * @method ?\DateTime getClosesAt()
 * @method void setClosesAt(?\DateTime $v)
 * @method ?\DateTime getClosedAt()
 * @method void setClosedAt(?\DateTime $v)
 * @method ?\DateTime getScheduledSendAt()
 * @method void setScheduledSendAt(?\DateTime $v)
 * @method ?int getQuorumCount()
 * @method void setQuorumCount(?int $v)
 * @method ?int getQuorumPct()
 * @method void setQuorumPct(?int $v)
 * @method ?int getThemeId()
 * @method void setThemeId(?int $v)
 * @method ?int getParentSurveyId()
 * @method void setParentSurveyId(?int $v)
 * @method ?string getThankYouText()
 * @method void setThankYouText(?string $v)
 * @method ?string getRedirectUrl()
 * @method void setRedirectUrl(?string $v)
 * @method int getSendCopy()
 * @method void setSendCopy(int $v)
 * @method int getAiAllowed()
 * @method void setAiAllowed(int $v)
 * @method ?string getAiAckUid()
 * @method void setAiAckUid(?string $v)
 * @method ?\DateTime getAiAckAt()
 * @method void setAiAckAt(?\DateTime $v)
 * @method ?string getTemplateKey()
 * @method void setTemplateKey(?string $v)
 * @method int getResponseCount()
 * @method void setResponseCount(int $v)
 * @method ?\DateTime getFirstResponseAt()
 * @method void setFirstResponseAt(?\DateTime $v)
 * @method ?string getSettingsJson()
 * @method void setSettingsJson(?string $v)
 * @method int getRevision()
 * @method void setRevision(int $v)
 * @method \DateTime getCreatedAt()
 * @method void setCreatedAt(\DateTime $v)
 * @method \DateTime getUpdatedAt()
 * @method void setUpdatedAt(\DateTime $v)
 */
class Survey extends Entity
{
	protected $ownerUid;
	protected $title;
	protected $description;
	protected $status;
	protected $tier;
	protected $resultsVisibility;
	protected $allowChange;
	protected $oneResponse;
	protected $opensAt;
	protected $closesAt;
	protected $closedAt;
	protected $scheduledSendAt;
	protected $quorumCount;
	protected $quorumPct;
	protected $themeId;
	protected $parentSurveyId;
	protected $thankYouText;
	protected $redirectUrl;
	protected $sendCopy;
	protected $aiAllowed;
	protected $aiAckUid;
	protected $aiAckAt;
	protected $templateKey;
	protected $responseCount;
	protected $firstResponseAt;
	protected $settingsJson;
	protected $revision;
	protected $createdAt;
	protected $updatedAt;

	public function __construct()
	{
		$this->addType('id', 'integer');
		$this->addType('allowChange', 'integer');
		$this->addType('oneResponse', 'integer');
		$this->addType('opensAt', 'datetime');
		$this->addType('closesAt', 'datetime');
		$this->addType('closedAt', 'datetime');
		$this->addType('scheduledSendAt', 'datetime');
		$this->addType('quorumCount', 'integer');
		$this->addType('quorumPct', 'integer');
		$this->addType('themeId', 'integer');
		$this->addType('parentSurveyId', 'integer');
		$this->addType('sendCopy', 'integer');
		$this->addType('aiAllowed', 'integer');
		$this->addType('aiAckAt', 'datetime');
		$this->addType('responseCount', 'integer');
		$this->addType('firstResponseAt', 'datetime');
		$this->addType('revision', 'integer');
		$this->addType('createdAt', 'datetime');
		$this->addType('updatedAt', 'datetime');
	}
}
