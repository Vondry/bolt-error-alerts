<?php

declare(strict_types=1);

namespace Tomvondracek\ErrorAlerts\Alert;

/**
 * The errors of the current request or command, until they are sent at its end.
 */
final class PendingAlerts
{
    /**
     * Different errors in one email. A loop that logs a new one every time must not fill the memory, and
     * Gmail cuts off emails of more than 102 KB.
     */
    public const MAX = 5;

    /** @var array<string, Alert> */
    private array $alerts = [];

    private int $omitted = 0;

    public function add(Alert $alert): void
    {
        if (isset($this->alerts[$alert->fingerprint])) {
            ++$this->alerts[$alert->fingerprint]->count;

            return;
        }

        if (count($this->alerts) >= self::MAX) {
            ++$this->omitted;
            $lessImportant = $this->lastLogMessage();
            if ($alert->class === null || $lessImportant === null) {
                return;
            }

            // The exception that ended it all comes last.
            unset($this->alerts[$lessImportant]);
        }

        $this->alerts[$alert->fingerprint] = $alert;
    }

    public function isEmpty(): bool
    {
        return $this->alerts === [];
    }

    /**
     * @return array<string, Alert> by fingerprint
     */
    public function drain(): array
    {
        $alerts = $this->alerts;
        $this->alerts = [];

        return $alerts;
    }

    /**
     * How many errors there was no room for, since the last call.
     */
    public function takeOmitted(): int
    {
        $omitted = $this->omitted;
        $this->omitted = 0;

        return $omitted;
    }

    private function lastLogMessage(): ?string
    {
        foreach (array_reverse($this->alerts, true) as $fingerprint => $alert) {
            if ($alert->class === null) {
                return $fingerprint;
            }
        }

        return null;
    }
}
