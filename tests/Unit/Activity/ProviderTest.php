<?php

declare(strict_types=1);

namespace OCA\SurveyCheck\Tests\Unit\Activity;

use OCA\SurveyCheck\Activity\Provider;
use OCP\Activity\IEvent;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\L10N\IFactory;
use PHPUnit\Framework\TestCase;

final class ProviderTest extends TestCase
{
	private function provider(): Provider
	{
		$l = $this->createMock(IL10N::class);
		$l->method('t')->willReturnCallback(
			static fn(string $text, $params = []): string => $params === []
				? $text : vsprintf(str_replace('%n', '%s', $text), (array)$params));
		$factory = $this->createMock(IFactory::class);
		$factory->method('get')->willReturn($l);
		$url = $this->createMock(IURLGenerator::class);
		$url->method('getAbsoluteURL')->willReturnArgument(0);
		$url->method('imagePath')->willReturn('img/app-dark.svg');
		$url->method('linkToRouteAbsolute')->willReturn('http://nc/apps/surveycheck');
		return new Provider($factory, $url);
	}

	private function event(string $app, string $subject, array $params = []): IEvent
	{
		$e = $this->createMock(IEvent::class);
		$e->method('getApp')->willReturn($app);
		$e->method('getSubject')->willReturn($subject);
		$e->method('getSubjectParameters')->willReturn($params);
		return $e;
	}

	public function testKnownSubjectParsesWithTitle(): void
	{
		$e = $this->event('surveycheck', 'svc.reminder', ['title' => 'Onboarding pulse']);
		$e->expects(self::once())->method('setParsedSubject')
			->with('Reminder: Onboarding pulse is waiting for your answer.')->willReturnSelf();
		$e->expects(self::once())->method('setIcon')->willReturnSelf();
		$e->expects(self::once())->method('setLink')->willReturnSelf();
		$this->provider()->parse('en', $e);
	}

	public function testUnknownSubjectIsRejected(): void
	{
		$this->expectException(\InvalidArgumentException::class);
		$this->provider()->parse('en', $this->event('surveycheck', 'svc.nope'));
	}

	public function testForeignAppIsRejected(): void
	{
		$this->expectException(\InvalidArgumentException::class);
		$this->provider()->parse('en', $this->event('ticketcheck', 'svc.assigned'));
	}
}
