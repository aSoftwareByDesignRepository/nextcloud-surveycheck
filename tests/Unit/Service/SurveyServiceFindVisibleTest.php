<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\Tests\Unit\Service;

use OCA\SurveyCheck\Db\QuestionMapper;
use OCA\SurveyCheck\Db\Survey;
use OCA\SurveyCheck\Db\SurveyMapper;
use OCA\SurveyCheck\Service\AclService;
use OCA\SurveyCheck\Service\AuditService;
use OCA\SurveyCheck\Service\QuestionTypeRegistry;
use OCA\SurveyCheck\Service\RoleService;
use OCA\SurveyCheck\Service\SanitizeService;
use OCA\SurveyCheck\Service\SurveyService;
use OCP\IDBConnection;
use PHPUnit\Framework\TestCase;

/**
 * findVisible: door + resolve without an ACL floor — every failure shape
 * (no door, no survey, no login) collapses into the same not_found so the
 * results endpoint cannot become an existence oracle (api-security §1).
 */
final class SurveyServiceFindVisibleTest extends TestCase
{
	private function service(bool $mayEnter, ?Survey $found): SurveyService
	{
		$roles = $this->createMock(RoleService::class);
		$roles->method('mayEnter')->willReturn($mayEnter);
		$surveys = $this->createMock(SurveyMapper::class);
		$surveys->method('find')->willReturn($found);
		return new SurveyService(
			$surveys,
			$this->createMock(QuestionMapper::class),
			$this->createMock(AclService::class),
			$this->createMock(AuditService::class),
			new SanitizeService(),
			new QuestionTypeRegistry(new SanitizeService()),
			$roles,
			$this->createMock(IDBConnection::class),
			$this->createMock(\OCA\SurveyCheck\Service\OptionService::class),
			$this->createMock(\OCA\SurveyCheck\Db\SvcOptionMapper::class),
			$this->createMock(\OCA\SurveyCheck\Db\ThemeMapper::class),
			$this->createMock(\OCA\SurveyCheck\Db\ParticipationMapper::class),
			$this->createMock(\OCA\SurveyCheck\Service\NotifyService::class),
			$this->createMock(\OCA\SurveyCheck\Service\ConfigService::class),
		);
	}

	private function survey(): Survey
	{
		$s = new Survey();
		$s->setId(42);
		return $s;
	}

	public function testDoorPassedUserResolvesSurveyWithoutAclCheck(): void
	{
		$svc = $this->service(true, $this->survey());
		self::assertSame(42, (int)$svc->findVisible(42, 'alice')->getId());
	}

	public function testUserOutsideTheDoorGetsUniformNotFound(): void
	{
		$svc = $this->service(false, $this->survey());
		try {
			$svc->findVisible(42, 'mallory');
			self::fail('door-less user must not resolve the survey');
		} catch (\OCA\SurveyCheck\Exception\DomainException $e) {
			self::assertSame('not_found', $e->errorCode);
			self::assertSame(404, $e->httpStatus);
		}
	}

	public function testMissingSurveyGetsTheSameNotFound(): void
	{
		$svc = $this->service(true, null);
		try {
			$svc->findVisible(99, 'alice');
			self::fail('missing survey must not be distinguishable');
		} catch (\OCA\SurveyCheck\Exception\DomainException $e) {
			self::assertSame('not_found', $e->errorCode);
			self::assertSame(404, $e->httpStatus);
		}
	}

	public function testEmptyUidGetsTheSameNotFound(): void
	{
		$svc = $this->service(true, $this->survey());
		try {
			$svc->findVisible(42, '');
			self::fail('anonymous callers must not resolve');
		} catch (\OCA\SurveyCheck\Exception\DomainException $e) {
			self::assertSame('not_found', $e->errorCode);
			self::assertSame(404, $e->httpStatus);
		}
	}
}
