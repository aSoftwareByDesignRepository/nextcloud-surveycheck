<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\Controller;

use OCA\SurveyCheck\Db\AssignmentMapper;
use OCA\SurveyCheck\Db\ParticipationMapper;
use OCA\SurveyCheck\Db\SurveyMapper;
use OCA\SurveyCheck\Service\RoleService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * "My surveys" inbox — assigned ballots + surveys I manage, one action
 * each (Bachus §12).
 */
class MyApiController extends Controller
{
	public function __construct(
		string $appName,
		IRequest $request,
		private readonly IUserSession $userSession,
		private readonly ParticipationMapper $participation,
		private readonly SurveyMapper $surveys,
		private readonly AssignmentMapper $assignments,
		private readonly RoleService $roles,
		private readonly IGroupManager $groupManager,
	) {
		parent::__construct($appName, $request);
	}

	#[NoAdminRequired]
	public function index(): DataResponse
	{
		$uid = $this->userSession->getUser()?->getUID() ?? '';
		if ($uid === '' || !$this->roles->mayEnter($uid)) {
			return new DataResponse(['success' => true, 'surveys' => [], 'roles' => []]);
		}
		$pending = [];
		foreach ($this->participation->listForRespondent($uid, 'pending') as $p) {
			$s = $this->surveys->find($p->getSurveyId());
			if ($s === null || $s->getStatus() !== 'open') {
				continue;
			}
			$dueAt = null;
			// Assignments are the due-date carrier — one row per real
			// user/group target. Only rows actually covering THIS user
			// count toward their inbox due date; legacy rows of unknown
			// shape stay visible rather than hiding a deadline.
			foreach ($this->assignments->listForSurvey((int)$s->getId()) as $a) {
				$covers = match ($a->getTargetType()) {
					'user' => $a->getTargetId() === $uid,
					'group' => $this->groupManager->isInGroup($uid, $a->getTargetId()),
					default => true,
				};
				if ($covers && $a->getDueAt() !== null
					&& ($dueAt === null || $a->getDueAt() < $dueAt)) {
					$dueAt = $a->getDueAt();
				}
			}
			$pending[] = [
				'participation_id' => (int)$p->getId(),
				'survey_id' => (int)$s->getId(),
				'title' => $s->getTitle(),
				'description' => $s->getDescription(),
				'due_at' => $dueAt?->format('c'),
			];
		}
		return new DataResponse(['success' => true,
			'surveys' => $pending,
			'roles' => $this->roles->rolesFor($uid)]);
	}
}
