<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\Tests\Integration;

use OCA\SurveyCheck\AppInfo\Application;
use OCA\SurveyCheck\Dashboard\OpenSurveysWidget;
use OCA\SurveyCheck\Db\Participation;
use OCA\SurveyCheck\Db\ParticipationMapper;
use OCA\SurveyCheck\Db\Survey;
use OCA\SurveyCheck\Db\SurveyMapper;
use OCA\SurveyCheck\Search\SurveyProvider;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\Search\ISearchQuery;
use PHPUnit\Framework\TestCase;

/**
 * OCP suite adapters (search, dashboard) exercised against the real runtime:
 * a throwaway user, real DB rows, real providers from the container.
 */
final class SuiteAdaptersTest extends TestCase
{
	private IDBConnection $db;
	private \Psr\Container\ContainerInterface $container;
	private string $uid = '';
	private int $surveyId = 0;

	protected function setUp(): void
	{
		if (!class_exists(\OC::class) || \OC::$server === null) {
			self::markTestSkipped('Requires the Nextcloud database.');
		}
		$this->container = (new Application())->getContainer();
		$this->db = $this->container->get(IDBConnection::class);
		$this->db->beginTransaction();
		$this->uid = 'svc_adapter_' . bin2hex(random_bytes(4));
		$this->container->get(IUserManager::class)
			->createUser($this->uid, bin2hex(random_bytes(16)));
		$now = new \DateTime('now', new \DateTimeZone('UTC'));
		$s = new Survey();
		$s->setOwnerUid($this->uid);
		$s->setTitle('Quarterly happiness pulse ' . $this->uid);
		$s->setStatus('open');
		$s->setTier('confidential');
		$s->setResultsVisibility('owner');
		$s->setResponseCount(0);
		$s->setCreatedAt($now);
		$s->setUpdatedAt($now);
		$this->surveyId = (int)$this->container->get(SurveyMapper::class)->insert($s)->getId();
	}

	protected function tearDown(): void
	{
		if (isset($this->db)) {
			$this->db->rollBack();
		}
		if (isset($this->container) && $this->uid !== '') {
			$user = $this->container->get(IUserManager::class)->get($this->uid);
			if ($user !== null) {
				$user->delete();
			}
		}
	}

	public function testSearchProviderFindsAnOwnedSurvey(): void
	{
		$user = $this->container->get(IUserManager::class)->get($this->uid);
		self::assertNotNull($user);
		// The concrete query lives in NC's private namespace; the interface is
		// the stable contract, so implement exactly that for the probe.
		$query = new class implements ISearchQuery {
			public function getTerm(): string { return 'happiness'; }
			public function getFilter(string $name): ?\OCP\Search\IFilter { return null; }
			public function getFilters(): \OCP\Search\IFilterCollection {
				throw new \LogicException('not used');
			}
			public function getSortOrder(): int { return 0; }
			public function getLimit(): int { return 10; }
			public function getCursor() { return null; }
			public function getRoute(): string { return ''; }
			public function getRouteParameters(): array { return []; }
		};
		$result = $this->container->get(SurveyProvider::class)->search($user, $query);
		$titles = array_map(
			static fn($e): string => (string)$e->jsonSerialize()['title'],
			(array)$result->jsonSerialize()['entries']);
		self::assertContains('Quarterly happiness pulse ' . $this->uid, $titles);
	}

	public function testDashboardWidgetListsAPendingAssignment(): void
	{
		$p = new Participation();
		$p->setSurveyId($this->surveyId);
		$p->setRefType('assign');
		$p->setRespondentUid($this->uid);
		$p->setRespondentKey('ah:' . bin2hex(random_bytes(16)));
		$p->setStatus('pending');
		$p->setWave('full');
		$p->setRemindedCount(0);
		$p->setSource('web');
		$p->setCreatedAt(new \DateTime());
		$this->container->get(ParticipationMapper::class)->insert($p);

		$items = $this->container->get(OpenSurveysWidget::class)->getItemsV2($this->uid);
		$titles = array_map(
			static fn($item): string => (string)$item->getTitle(),
			$items->getItems());
		self::assertContains('Quarterly happiness pulse ' . $this->uid, $titles);
	}
}
