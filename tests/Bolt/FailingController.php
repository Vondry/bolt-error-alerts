<?php

declare(strict_types=1);

namespace Tomvondracek\ErrorAlerts\Tests\Bolt;

use Bolt\Controller\Frontend\FrontendZoneInterface;
use DomainException;
use Exception;
use InvalidArgumentException;
use LogicException;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use UnderflowException;

/**
 * /fail/{what}: the ways in which a site breaks.
 */
final readonly class FailingController implements FrontendZoneInterface
{
    public function __construct(
        private LoggerInterface $logger,
        private HttpKernelInterface $kernel,
    ) {
    }

    public function __invoke(Request $request, string $what, string $token = ''): Response
    {
        return match ($what) {
            'nothing' => new Response('Fine'),
            'exception' => throw new RuntimeException('Payment of jan@example.com failed: password=hunter2'),
            'cause' => throw new LogicException('Outside', 0, new InvalidArgumentException('Inside')),
            'forbidden' => throw new AccessDeniedHttpException('No'),
            'bad-request' => throw new BadRequestHttpException('No'),
            'unavailable' => throw new ServiceUnavailableHttpException(null, 'The API is down'),
            // See AnsweringListener.
            'bad-input' => throw new DomainException('The number of the page is -1'),
            'bad-input-and-log' => $this->logAndThrow(new DomainException('The number of the page is -1')),
            'busy' => throw new UnderflowException('Too much to do'),
            'part' => $this->part($request),
            'log' => $this->log(),
            'exit' => $this->exit(),
            'memory' => $this->useMemory((int) $token),
            'time' => $this->useTime(),
            'allocation' => new Response(str_repeat('x', 1_000_000_000)),
            default => throw new InvalidArgumentException($what),
        };
    }

    /**
     * A page that isn't there, and a part of its error page that breaks.
     */
    private function part(Request $request): Response
    {
        $this->kernel->handle($request->duplicate([], null, [
            '_controller' => self::class,
            'what' => 'cause',
        ]), HttpKernelInterface::SUB_REQUEST);

        return new Response('Not found', Response::HTTP_NOT_FOUND);
    }

    private function log(): Response
    {
        foreach ([1, 2, 3] as $order) {
            $this->logger->critical('Order {order} was paid but not saved', [
                'order' => $order,
                'card' => '4111 1111 1111 1111',
            ]);
        }
        $this->logger->error('Not urgent');

        return new Response('Logged');
    }

    private function logAndThrow(Exception $exception): never
    {
        $this->log();

        throw $exception;
    }

    private function exit(): never
    {
        // PHP keeps it locked until the process ends.
        session_start([
            'use_cookies' => false,
            'cache_limiter' => '',
        ]);
        $this->logger->critical('Gone without a goodbye');

        exit('Gone');
    }

    private function useMemory(int $size): never
    {
        $rows = [];
        while (true) {
            $rows[] = str_repeat('x', $size);
        }
    }

    private function useTime(): never
    {
        set_time_limit(1);
        while (true) {
            hash('sha256', 'x');
        }
    }
}
