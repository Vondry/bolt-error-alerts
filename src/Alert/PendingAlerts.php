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

    public function add(Alert $alert): void
    {
        if (isset($this->alerts[$alert->fingerprint])) {
            ++$this->alerts[$alert->fingerprint]->count;
        } elseif (count($this->alerts) < self::MAX) {
            $this->alerts[$alert->fingerprint] = $alert;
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
}
