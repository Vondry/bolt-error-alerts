<?php

declare(strict_types=1);

namespace Tomvondracek\ErrorAlerts\Delivery;

use Closure;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Throwable;
use Tomvondracek\ErrorAlerts\Alert\Alert;
use Tomvondracek\ErrorAlerts\AlertsConfig;
use Tomvondracek\ErrorAlerts\Exception\InvalidConfigurationException;

/**
 * Sends one email, for one or more errors.
 *
 * Every recipient gets their own: a mail server that refuses one address of an email refuses all of it,
 * and the others would hear of no error because of a colleague who left.
 */
final readonly class AlertMailer
{
    /**
     * Seconds to wait for an answer of the mail server, instead of PHP's 60. After as many, no further
     * recipient is tried: it keeps a PHP process busy.
     */
    private const TIMEOUT = 10;

    /**
     * The MAILER_DSN in the .env of a new project. It works where a mail server runs on the same machine.
     */
    private const DEFAULT_DSN = 'smtp://localhost';

    /**
     * @param Closure(): mixed $mailer a closure, because without a valid MAILER_DSN Symfony can't create
     *                                 the mailer, nor anything that needs it
     */
    public function __construct(
        #[AutowireServiceClosure(MailerInterface::class)]
        private Closure $mailer,
        private EmailFactory $emails,
        private ClockInterface $clock,
        #[Autowire(env: 'default::MAILER_DSN')]
        private ?string $dsn = null,
    ) {
    }

    /**
     * Why no email can be sent with this MAILER_DSN, as far as that is known without sending one.
     */
    public function problem(): ?string
    {
        try {
            $mailer = ($this->mailer)();
        } catch (Throwable) {
            $mailer = null;
        }

        if (! $mailer instanceof MailerInterface) {
            return 'MAILER_DSN is missing or invalid. Set it in .env.local on the server.';
        }

        if (str_starts_with((string) $this->dsn, 'null:')) {
            return 'MAILER_DSN is null://, which throws every email away. Set it in .env.local on the server.';
        }

        if ($this->dsn === self::DEFAULT_DSN && function_exists('stream_socket_client')) {
            $socket = @stream_socket_client('localhost:25', timeout: 1);
            if ($socket === false) {
                return 'MAILER_DSN is still the default smtp://localhost, where no mail server answers. Set it in .env.local on the server.';
            }

            fclose($socket);
        }

        return null;
    }

    /**
     * @param non-empty-array<string, Alert> $alerts by fingerprint
     *
     * @return array<string, TransportExceptionInterface> the recipients who didn't get it, and why
     *
     * @throws InvalidConfigurationException without a sender or a usable MAILER_DSN
     * @throws TransportExceptionInterface   when nobody got it
     */
    public function send(AlertsConfig $config, array $alerts, Admission $admission, int $omitted = 0): array
    {
        $email = $this->emails->create($config, $alerts, $admission, true, $omitted);
        $withoutDetails = fn (): Email => $this->emails->create($config, $alerts, $admission, false, $omitted);
        $problem = $this->problem();
        $mailer = $problem === null ? ($this->mailer)() : null;
        if (! $mailer instanceof MailerInterface) {
            throw new InvalidConfigurationException((string) $problem);
        }

        // Symfony's SMTP transport reads it when it connects.
        $timeout = ini_set('default_socket_timeout', (string) self::TIMEOUT);

        $start = $this->clock->now()
            ->getTimestamp();
        $sent = 0;
        $failures = [];

        try {
            foreach ($config->to as $recipient) {
                try {
                    if ($this->clock->now()->getTimestamp() - $start >= self::TIMEOUT) {
                        throw new TransportException('Not tried, because the mail server is too slow.');
                    }

                    $this->sendTo($recipient, $mailer, $email, $withoutDetails);
                    ++$sent;
                } catch (TransportExceptionInterface $exception) {
                    $failures[$recipient->getAddress()] = $exception;
                }
            }
        } finally {
            if ($timeout !== false) {
                ini_set('default_socket_timeout', $timeout);
            }
        }

        if ($sent === 0 && $failures !== []) {
            throw $failures[array_key_first($failures)];
        }

        return $failures;
    }

    /**
     * Whether the mail server works, but refused this email: its recipient or its content.
     */
    public static function isRefusal(Throwable $exception): bool
    {
        return $exception instanceof UnexpectedResponseException && $exception->getCode() >= 500;
    }

    /**
     * An error message may hold what a visitor wrote, and so what a spam filter refuses. That must not be a
     * way to keep an error secret.
     *
     * @param Closure(): Email $withoutDetails
     *
     * @throws TransportExceptionInterface
     */
    private function sendTo(Address $recipient, MailerInterface $mailer, Email $email, Closure $withoutDetails): void
    {
        try {
            $mailer->send((clone $email)->to($recipient));
        } catch (TransportExceptionInterface $exception) {
            if (! self::isRefusal($exception)) {
                throw $exception;
            }

            $mailer->send($withoutDetails()->to($recipient));
        }
    }
}
