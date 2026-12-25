<?php

declare(strict_types=1);

namespace Tomvondracek\ErrorAlerts\Delivery;

/**
 * What the throttle lets through now.
 */
final readonly class Admission
{
    /**
     * @param array<string, int> $due       fingerprint => how often this error was held back since the last email about it
     * @param int                $heldBack  emails held back since the last one
     * @param int|null           $limitedTo when this is the last email of the hour: the time of the next one
     */
    public function __construct(
        public array $due = [],
        public int $heldBack = 0,
        public ?int $limitedTo = null,
    ) {
    }
}
