<?php

declare(strict_types=1);

namespace OCA\SurveyCheck\Tests\Unit\BackgroundJob;

use OCA\SurveyCheck\BackgroundJob\CloseJob;
use OCA\SurveyCheck\Db\Survey;
use OCA\SurveyCheck\Db\SurveyMapper;
use OCA\SurveyCheck\Service\SurveyService;
use OCP\AppFramework\Utility\ITimeFactory;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class CloseJobTest extends TestCase
{
	public function testExpiredOpenSurveysAreClosedAndFailuresDoNotStarveTheSweep(): void
	{
		$first = new Survey();
		$first->setId(1);
		$second = new Survey();
		$second->setId(2);
		$mapper = $this->createMock(SurveyMapper::class);
		$mapper->expects(self::once())->method('listExpiredOpen')->willReturn([$first, $second]);
		$service = $this->createMock(SurveyService::class);
		$closed = [];
		$service->expects(self::exactly(2))->method('close')
			->willReturnCallback(static function (Survey $survey, string $actor) use (&$closed): void {
				$closed[] = [(int)$survey->getId(), $actor];
				if ((int)$survey->getId() === 1) {
					throw new \OCA\SurveyCheck\Exception\DomainException('state_conflict', 'raced', 409);
				}
			});
		$job = new CloseJob($this->createMock(ITimeFactory::class), $mapper, $service,
			$this->createMock(LoggerInterface::class));
		$run = new \ReflectionMethod(CloseJob::class, 'run');
		$run->invoke($job, null);
		self::assertSame([[1, 'system'], [2, 'system']], $closed);
	}
}
