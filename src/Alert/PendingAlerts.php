<?php

declare(strict_types=1);

namespace Tomvondracek\ErrorAlerts\Alert;

use Symfony\Component\HttpFoundation\Response;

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
            $known = $this->alerts[$alert->fingerprint];
            ++$known->count;
            // The site logged it, too.
            $known->isUncaught = $known->isUncaught && $alert->isUncaught;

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

    /**
     * The response is known only now: an exception with a 4xx was a mistake of the visitor. Whatever else was
     * logged stays.
     */
    public function answered(int $status): void
    {
        foreach ($this->alerts as $fingerprint => $alert) {
            if (! $alert->isUncaught) {
                continue;
            }

            if ($status >= Response::HTTP_BAD_REQUEST && $status < Response::HTTP_INTERNAL_SERVER_ERROR) {
                unset($this->alerts[$fingerprint]);
            } else {
                $this->alerts[$fingerprint] = $alert->withStatus($status);
            }
        }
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
