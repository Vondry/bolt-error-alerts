<?php

declare(strict_types=1);

namespace Tomvondracek\ErrorAlerts\Tests\Log;

use Closure;
use Error;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpFoundation\RequestStack;
use Tomvondracek\ErrorAlerts\Alert\AlertFactory;
use Tomvondracek\ErrorAlerts\Alert\PendingAlerts;
use Tomvondracek\ErrorAlerts\Alert\Scrubber;
use Tomvondracek\ErrorAlerts\Delivery\AlertSender;
use Tomvondracek\ErrorAlerts\Delivery\SendAlertsSubscriber;
use Tomvondracek\ErrorAlerts\Log\AlertHandler;
use Tomvondracek\ErrorAlerts\Tests\PhpErrorLog;
use Tomvondracek\ErrorAlerts\Tests\Settings;

final class AlertHandlerTest extends TestCase
{
    use PhpErrorLog;
    use Settings;

    private PendingAlerts $pending;

    protected function setUp(): void
    {
        $this->pending = new PendingAlerts();
    }

    public function testCollectsCriticalAndAbove(): void
    {
        $file = new TestHandler();
        $logger = new Logger('app', [$this->handler($this->factory(...)), $file]);

        $logger->critical('Critical');
        $logger->alert('Alert');
        $logger->emergency('Emergency');
        $logger->critical('Not found', [
            'exception' => new RuntimeException(),
        ]);

        self::assertCount(4, $this->pending->drain());
        self::assertCount(4, $file->getRecords(), 'the log file gets them too');
    }

    /**
     * On every request, for every record.
     */
    public function testCreatesNothingForLesserRecords(): void
    {
        $logger = new Logger('app', [$this->handler(static fn (): AlertFactory => self::fail('Not needed.'))]);

        $logger->debug('Debug');
        $logger->error('Error');

        self::assertTrue($this->pending->isEmpty());
    }

    public function testAnErrorWhileReadingAnErrorIsNoLoop(): void
    {
        $logger = new Logger('app');
        $logger->pushHandler($this->handler(static function () use ($logger): AlertFactory {
            $logger->critical('This is broken as well');

            throw new Error('password=hunter2');
        }));

        $log = self::errorLogOf(static fn () => $logger->critical('Broken'));

        self::assertTrue($this->pending->isEmpty());
        self::assertStringContainsString('Error Alerts could not read an error: Error: password=***', $log);
        self::assertStringNotContainsString('hunter2', $log);
        self::assertSame(1, mb_substr_count($log, 'Error Alerts'));
    }

    /**
     * Collecting an alert needs memory too. A page that got by without it must still do so.
     */
    public function testMakesRoomWhenTheMemoryIsNearlyUsedUp(): void
    {
        $before = (string) ini_get('memory_limit');
        $used = memory_get_usage(true);
        ini_set('memory_limit', (string) ($used + 4 * 1024 * 1024));
        $more = '';

        try {
            // Reading the error takes memory as well, which PHP gets in steps of 2 MB.
            (new Logger('app', [$this->handler(function () use (&$more): AlertFactory {
                $more = str_repeat('x', 3 * 1024 * 1024);

                return $this->factory();
            })]))->critical('Only this message');

            self::assertNotSame('', $more);
            self::assertGreaterThanOrEqual($used + 32 * 1024 * 1024, (int) ini_get('memory_limit'));
        } finally {
            ini_set('memory_limit', $before);
        }

        self::assertCount(1, $this->pending->drain());
    }

    /**
     * A worker or an import that uses more and more memory, and logs its errors: the limit is there to stop
     * it. Every request of a worker may have a new handler.
     */
    public function testTheLimitIsRaisedOnlyOnceInAProcess(): void
    {
        $before = (string) ini_get('memory_limit');
        $leak = [];
        $limits = [];

        try {
            ini_set('memory_limit', (string) (memory_get_usage(true) + 4 * 1024 * 1024));
            for ($i = 0; $i < 3; ++$i) {
                (new Logger('app', [$this->handler($this->factory(...))]))->critical('Failed');
                $limits[] = (int) ini_get('memory_limit');
                $leak[] = str_repeat('x', 6 * 1024 * 1024);
            }
        } finally {
            ini_set('memory_limit', $before);
        }

        self::assertCount(3, $leak);
        self::assertSame([$limits[0], $limits[0], $limits[0]], $limits);
    }

    private function factory(): AlertFactory
    {
        return new AlertFactory(new RequestStack(), self::settings(), new Scrubber(), dirname(__DIR__, 2));
    }

    /**
     * @param Closure(): AlertFactory $factory
     */
    private function handler(Closure $factory): AlertHandler
    {
        return new AlertHandler($this->pending, $factory, new SendAlertsSubscriber(new PendingAlerts(), static fn (): AlertSender => self::fail('Sent at the end.')));
    }
}
