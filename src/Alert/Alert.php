<?php

declare(strict_types=1);

namespace Tomvondracek\ErrorAlerts\Alert;

use Symfony\Component\HttpKernel\HttpKernel;

/**
 * One error, already as the texts that are sent: it holds no exception or request, which could keep a lot
 * of memory or carry something that must not be sent. Email templates get it as it is.
 */
final class Alert
{
    /** How many times it happened in this request or command. */
    public int $count = 1;

    /** How many times it was held back since the last email about it. */
    public int $heldBack = 0;

    /**
     * @param string                                                          $fingerprint the same for every occurrence of the same error
     * @param string                                                          $title       one line, for the subject
     * @param string                                                          $origin      one line, without anything that a visitor may have written
     * @param string                                                          $message     of the exception, or what was logged
     * @param string|null                                                     $class       of the exception
     * @param string|null                                                     $location    file:line of the exception
     * @param array<string, string>                                           $facts       label => value
     * @param list<array{class: string, message: string, location: string}> $causes      the previous exceptions
     * @param list<array{call: string, location: string}>                    $trace       the calls, last one first
     * @param bool                                                            $isOwn       of the site itself: its code failed, called what failed or logged it
     * @param bool                                                            $isUncaught  only the exception that the response will be about
     */
    public function __construct(
        public readonly string $fingerprint,
        public readonly string $title,
        public readonly string $origin,
        public readonly string $message,
        public readonly ?string $class = null,
        public readonly ?string $location = null,
        public readonly array $facts = [],
        public readonly array $causes = [],
        public readonly array $trace = [],
        public readonly bool $isOwn = true,
        public bool $isUncaught = false,
    ) {
    }

    /**
     * What `error-alerts:test` sends, with everything that an email can show.
     */
    public static function example(): self
    {
        return new self(
            'example',
            'This is a test of Error Alerts',
            'This is a test of Error Alerts',
            'This is a test, nothing is wrong. An error on this site would look like this.',
            'App\Example\PaymentException',
            'src/Example/Payment.php:42',
            [
                'Time' => date('Y-m-d H:i:s T'),
                'Log' => 'request.CRITICAL',
                'Request' => 'POST /example/order',
                'Status' => '500',
            ],
            [
                [
                    'class' => 'App\Example\TimeoutException',
                    'message' => 'No answer after 30 seconds',
                    'location' => 'src/Example/Gateway.php:17',
                ],
            ],
            [
                [
                    'call' => 'App\Example\Payment->charge()',
                    'location' => 'src/Example/OrderController.php:31',
                ],
                [
                    'call' => HttpKernel::class . '->handleRaw()',
                    'location' => 'vendor/symfony/http-kernel/HttpKernel.php:181',
                ],
            ]
        );
    }

    public function withoutDetails(): self
    {
        $alert = new self($this->fingerprint, $this->origin, $this->origin, $this->origin);
        $alert->count = $this->count;
        $alert->heldBack = $this->heldBack;

        return $alert;
    }

    public function withStatus(int $status): self
    {
        $alert = new self($this->fingerprint, $this->title, $this->origin, $this->message, $this->class, $this->location, [
            ...$this->facts,
            'Status' => (string) $status,
        ], $this->causes, $this->trace, $this->isOwn, $this->isUncaught);
        $alert->count = $this->count;
        $alert->heldBack = $this->heldBack;

        return $alert;
    }

    public function toText(): string
    {
        $lines = [$this->class === null ? $this->message : self::describe($this->class, $this->message, (string) $this->location)];
        if ($this->facts !== []) {
            $lines[] = '';
            foreach ($this->facts as $label => $value) {
                $lines[] = sprintf('%-9s%s', $label . ':', $value);
            }
        }

        foreach ($this->causes as $cause) {
            $lines[] = '';
            $lines[] = 'Caused by ' . self::describe($cause['class'], $cause['message'], $cause['location']);
        }

        if ($this->trace !== []) {
            array_push($lines, '', 'Stack trace:');
            foreach ($this->trace as $number => $frame) {
                $lines[] = sprintf('#%d %s %s', $number, $frame['location'], $frame['call']);
            }
        }

        if ($this->count > 1 || $this->heldBack > 0) {
            $lines[] = '';
        }

        if ($this->count > 1) {
            $lines[] = sprintf('Happened %d times at once.', $this->count);
        }

        if ($this->heldBack > 0) {
            $lines[] = sprintf('Happened %d time%s more since the last email about it.', $this->heldBack, $this->heldBack === 1 ? '' : 's');
        }

        return implode("\n", $lines);
    }

    private static function describe(string $class, string $message, string $location): string
    {
        return sprintf("%s: %s\n  in %s", $class, $message, $location);
    }
}
