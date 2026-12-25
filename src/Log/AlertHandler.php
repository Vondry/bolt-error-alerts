<?php

declare(strict_types=1);

namespace Tomvondracek\ErrorAlerts\Log;

use Closure;
use Monolog\Handler\AbstractHandler;
use Monolog\Level;
use Monolog\LogRecord;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Symfony\Component\ErrorHandler\Error\OutOfMemoryError;
use Throwable;
use Tomvondracek\ErrorAlerts\Alert\AlertFactory;
use Tomvondracek\ErrorAlerts\Alert\PendingAlerts;
use Tomvondracek\ErrorAlerts\Delivery\SendAlertsSubscriber;

/**
 * Collects the log records that need immediate attention: `critical` and above, which is how Symfony
 * logs uncaught exceptions, PHP's fatal errors and failed commands. config/services.yaml adds it to
 * the loggers in production.
 *
 * Every request creates it, along with the loggers, so what it needs for an alert comes as a closure. Nothing is sent here, see SendAlertsSubscriber.
 */
final class AlertHandler extends AbstractHandler
{
    private bool $isBusy = false;
    private bool $isWatchingShutdown = false;

    /**
     * @param Closure(): AlertFactory $factory
     */
    public function __construct(
        private readonly PendingAlerts $pending,
        #[AutowireServiceClosure(AlertFactory::class)]
        private readonly Closure $factory,
        private readonly SendAlertsSubscriber $subscriber,
    ) {
        parent::__construct(Level::Critical);
        OutOfMemory::prepare();
    }

    /**
     * Always false: the other handlers, and so the log file, get every record too.
     */
    public function handle(LogRecord $record): bool
    {
        // Busy: creating an alert logged an error itself.
        if (! $this->isHandling($record) || $this->isBusy) {
            return false;
        }

        $this->isBusy = true;

        try {
            if (($record->context['exception'] ?? null) instanceof OutOfMemoryError) {
                // Again: with opcache.preload, the class was there already.
                OutOfMemory::makeRoom();
            }

            $alert = ($this->factory)()->create($record);
            if ($alert !== null) {
                $this->pending->add($alert);
                $this->watchShutdown();
            }
        } catch (Throwable $exception) {
            ErrorLog::write('could not read an error', $exception);
        } finally {
            $this->isBusy = false;
        }

        return false;
    }

    /**
     * After exit(), or a fatal error in a command, there is no event at the end.
     */
    private function watchShutdown(): void
    {
        if ($this->isWatchingShutdown) {
            return;
        }

        $this->isWatchingShutdown = true;
        register_shutdown_function($this->subscriber->send(...));
    }
}
