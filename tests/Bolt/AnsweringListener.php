<?php

declare(strict_types=1);

namespace Tomvondracek\ErrorAlerts\Tests\Bolt;

use DomainException;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use UnderflowException;

/**
 * Gives exceptions of PHP a status, as API Platform does: after Symfony has logged them as critical.
 */
final readonly class AnsweringListener implements EventSubscriberInterface
{
    public function answer(ExceptionEvent $event): void
    {
        $status = match (true) {
            $event->getThrowable() instanceof DomainException => Response::HTTP_BAD_REQUEST,
            $event->getThrowable() instanceof UnderflowException => Response::HTTP_SERVICE_UNAVAILABLE,
            default => null,
        };
        if ($status !== null) {
            $event->setResponse(new Response('Status ' . $status, $status));
        }
    }

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::EXCEPTION => ['answer', -64],
        ];
    }
}
