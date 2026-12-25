<?php

declare(strict_types=1);

namespace Tomvondracek\ErrorAlerts\Tests\Delivery;

use Error;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\HttpKernel\KernelEvents;
use Tomvondracek\ErrorAlerts\Alert\Alert;
use Tomvondracek\ErrorAlerts\Alert\PendingAlerts;
use Tomvondracek\ErrorAlerts\Delivery\AlertSender;
use Tomvondracek\ErrorAlerts\Delivery\SendAlertsSubscriber;
use Tomvondracek\ErrorAlerts\Tests\PhpErrorLog;

final class SendAlertsSubscriberTest extends TestCase
{
    use PhpErrorLog;

    public function testRunsAtTheVeryEnd(): void
    {
        self::assertSame([
            KernelEvents::TERMINATE => ['send', -2048],
            ConsoleEvents::TERMINATE => ['send', -2048],
        ], SendAlertsSubscriber::getSubscribedEvents());
    }

    /**
     * Also what happens before AlertSender can do anything.
     */
    public function testNeverThrows(): void
    {
        $pending = new PendingAlerts();
        $pending->add(new Alert('a', 'A', 'A', ''));

        self::assertStringContainsString('Error Alerts could not send an email: Error: No such service', self::errorLogOf(static function () use ($pending): void {
            (new SendAlertsSubscriber($pending, static fn (): never => throw new Error('No such service')))->send();
        }));
    }

    /**
     * Almost every request.
     */
    public function testCreatesNothingWithoutAnError(): void
    {
        $this->expectNotToPerformAssertions();

        (new SendAlertsSubscriber(new PendingAlerts(), static fn (): AlertSender => self::fail('Not needed.')))->send();
    }
}
