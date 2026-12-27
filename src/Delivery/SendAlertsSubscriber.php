<?php

declare(strict_types=1);

namespace Tomvondracek\ErrorAlerts\Delivery;

use Closure;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Throwable;
use Tomvondracek\ErrorAlerts\Alert\PendingAlerts;
use Tomvondracek\ErrorAlerts\Log\ErrorLog;

/**
 * Sends at the end of a request, when PHP-FPM has already given the visitor the page, or of a command.
 */
final readonly class SendAlertsSubscriber implements EventSubscriberInterface
{
    /**
     * After every other listener: they can fail as well.
     */
    public const PRIORITY = -2048;

    /**
     * @param Closure(): AlertSender $sender created only when there is something to send
     */
    public function __construct(
        private PendingAlerts $pending,
        #[AutowireServiceClosure(AlertSender::class)]
        private Closure $sender,
    ) {
    }

    /**
     * Whatever goes wrong ends here: the site must not notice.
     *
     * @param object|null $event of the end; null: there was none
     */
    public function send(?object $event = null): void
    {
        if ($event instanceof TerminateEvent) {
            $this->pending->answered($event->getResponse()->getStatusCode());
        }

        if ($this->pending->isEmpty()) {
            return;
        }

        try {
            ($this->sender)()->flush();
        } catch (Throwable $exception) {
            ErrorLog::write('could not send an email', $exception);
        }
    }

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::TERMINATE => ['send', self::PRIORITY],
            ConsoleEvents::TERMINATE => ['send', self::PRIORITY],
        ];
    }
}
