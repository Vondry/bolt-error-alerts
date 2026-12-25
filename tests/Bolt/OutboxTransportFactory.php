<?php

declare(strict_types=1);

namespace Tomvondracek\ErrorAlerts\Tests\Bolt;

use Symfony\Component\Mailer\Transport\Dsn;
use Symfony\Component\Mailer\Transport\TransportFactoryInterface;
use Symfony\Component\Mailer\Transport\TransportInterface;

/**
 * `outbox://default`: writes the emails to files, so the tests can read those of another process too.
 */
final readonly class OutboxTransportFactory implements TransportFactoryInterface
{
    public function __construct(
        private string $directory,
    ) {
    }

    public function create(Dsn $dsn): TransportInterface
    {
        return new OutboxTransport($this->directory);
    }

    public function supports(Dsn $dsn): bool
    {
        return $dsn->getScheme() === 'outbox';
    }
}
