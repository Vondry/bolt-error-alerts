<?php

declare(strict_types=1);

namespace Tomvondracek\ErrorAlerts\Tests\Delivery;

use PHPUnit\Framework\Assert;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;
use Throwable;

final class RecordingMailer implements MailerInterface
{
    /** @var list<Email> */
    public array $emails = [];

    /** An address the mail server doesn't know. */
    public ?string $refused = null;

    /** What the spam filter of the mail server refuses. */
    public ?string $forbidden = null;

    /** How it does that; null: for good. */
    public ?Throwable $refusal = null;

    /** Emails that it was to send. */
    public int $attempts = 0;

    /** Seconds that every email takes. */
    public int $seconds = 0;

    /** `default_socket_timeout` while sending. */
    public string|false $timeout = false;

    /** `max_execution_time` while sending. */
    public string|false $timeLimit = false;

    public function __construct(
        public ?Throwable $failure = null,
        private readonly ?MockClock $clock = null,
    ) {
    }

    public function send(RawMessage $message, ?Envelope $envelope = null): void
    {
        $this->timeout = ini_get('default_socket_timeout');
        $this->timeLimit = ini_get('max_execution_time');
        ++$this->attempts;
        $this->clock?->sleep($this->seconds);
        if ($this->failure instanceof Throwable) {
            throw $this->failure;
        }

        Assert::assertInstanceOf(Email::class, $message);
        // Throws when something is missing or malformed.
        $message->ensureValidity();
        $message->toString();
        if ($message->getTo()[0]->getAddress() === $this->refused) {
            throw new UnexpectedResponseException('550 no such user, password=hunter2', 550);
        }

        if ($this->forbidden !== null && str_contains($message->toString(), $this->forbidden)) {
            throw $this->refusal ?? new UnexpectedResponseException('554 spam', 554);
        }

        $this->emails[] = $message;
    }
}
