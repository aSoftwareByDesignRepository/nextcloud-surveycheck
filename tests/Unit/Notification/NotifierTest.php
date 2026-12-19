<?php

declare(strict_types=1);

namespace OCA\SurveyCheck\Tests\Unit\Notification;

use OCA\SurveyCheck\Notification\Notifier;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\L10N\IFactory;
use OCP\Notification\INotification;
use OCP\Notification\UnknownNotificationException;
use PHPUnit\Framework\TestCase;

final class NotifierTest extends TestCase
{
	private function notifier(): Notifier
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
		return new Notifier($factory, $url);
	}

	private function notification(string $app, string $subject, array $params = []): INotification
	{
		$n = $this->createMock(INotification::class);
		$n->method('getApp')->willReturn($app);
		$n->method('getSubject')->willReturn($subject);
		$n->method('getSubjectParameters')->willReturn($params);
		return $n;
	}

	public function testKnownSubjectIsParsedWithTheSurveyTitle(): void
	{
		$n = $this->notification('surveycheck', 'svc.assigned', ['title' => 'Onboarding pulse']);
		$n->expects(self::once())->method('setParsedSubject')
			->with('A survey was assigned to you: Onboarding pulse')->willReturnSelf();
		$n->expects(self::once())->method('setIcon')->willReturnSelf();
		$n->expects(self::once())->method('setLink')->willReturnSelf();
		$this->notifier()->prepare($n, 'en');
	}

	public function testUnknownSubjectFailsClosed(): void
	{
		$this->expectException(UnknownNotificationException::class);
		$this->notifier()->prepare(
			$this->notification('surveycheck', 'svc.not_a_subject'), 'en');
	}

	public function testForeignAppIsRejected(): void
	{
		$this->expectException(UnknownNotificationException::class);
		$this->notifier()->prepare($this->notification('ticketcheck', 'svc.assigned'), 'en');
	}
}
