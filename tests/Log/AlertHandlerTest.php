<?php

declare(strict_types=1);

namespace Tomvondracek\ErrorAlerts\Tests\Log;

use Closure;
use Error;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\ErrorHandler\Error\OutOfMemoryError;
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

    public function testMakesRoomWhenTheMemoryIsUsedUp(): void
    {
        $before = (string) ini_get('memory_limit');
        // With opcache.preload, nothing asks the autoloader for it.
        self::assertTrue(class_exists(OutOfMemoryError::class));
        ini_set('memory_limit', (string) (memory_get_usage(true) + 4 * 1024 * 1024));

        try {
            (new Logger('app', [$this->handler($this->factory(...))]))->critical('Fatal error', [
                'exception' => new OutOfMemoryError('Allowed memory size exhausted', 0, [
                    'type' => E_ERROR,
                    'message' => '',
                    'file' => __FILE__,
                    'line' => 1,
                ]),
            ]);

            self::assertGreaterThan(memory_get_usage(true) + 30 * 1024 * 1024, (int) ini_get('memory_limit'));
        } finally {
            ini_set('memory_limit', $before);
        }

        self::assertCount(1, $this->pending->drain());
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
