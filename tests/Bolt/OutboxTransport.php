<?php

declare(strict_types=1);

namespace Tomvondracek\ErrorAlerts\Tests\Bolt;

use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;

final class OutboxTransport extends AbstractTransport
{
    public function __construct(
        private readonly string $directory,
    ) {
        parent::__construct();
    }

    public function __toString(): string
    {
        return 'outbox://default';
    }

    protected function doSend(SentMessage $message): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            throw new TransportException('The next page of the visitor waits for the session.');
        }

        $file = sprintf('%s/%s-%s', $this->directory, hrtime(true), bin2hex(random_bytes(4)));
        (new Filesystem())->dumpFile($file, serialize($message->getOriginalMessage()));
    }
}
