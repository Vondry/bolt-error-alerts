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
     * @param bool               $isAfterCrash the process that sent the last email died, perhaps of the project's template
     * @param array<string, int> $heldErrors what was held back since the last email => how often, the most important first
     * @param int                $otherHeldErrors how often others were, which there was no room for
     */
    public function __construct(
        public array $due = [],
        public int $heldBack = 0,
        public ?int $limitedTo = null,
        public bool $isAfterCrash = false,
        public array $heldErrors = [],
        public int $otherHeldErrors = 0,
    ) {
    }
}
