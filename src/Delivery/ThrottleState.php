<?php

declare(strict_types=1);

namespace Tomvondracek\ErrorAlerts\Delivery;

/**
 * What the throttle remembers between requests. Only hashes, times and counts.
 */
final class ThrottleState
{
    /**
     * @param list<int>                      $sent        when the emails of the last hour were sent
     * @param array<string, array{int, int}> $errors      fingerprint => [last sent, held back since]
     * @param int                            $heldBack    emails held back since the last one
     * @param int                           $pausedUntil nothing is sent before: an email is on its way, or one failed
     * @param int                           $failedAt    when the last email failed; 0 when it didn't
     * @param array<string, int>             $sending     fingerprint => occurrences, of the email on its way
     */
    public function __construct(
        public array $sent = [],
        public array $errors = [],
        public int $heldBack = 0,
        public int $pausedUntil = 0,
        public int $failedAt = 0,
        public array $sending = [],
    ) {
    }

    /**
     * Anything unreadable (a new or damaged file) counts as "nothing sent yet".
     */
    public static function fromJson(string $json): self
    {
        $data = json_decode($json, true);
        $data = is_array($data) ? $data : [];
        $errors = [];
        foreach (is_array($data['errors'] ?? null) ? $data['errors'] : [] as $fingerprint => $error) {
            if (is_array($error) && is_int($error[0] ?? null) && is_int($error[1] ?? null)) {
                $errors[(string) $fingerprint] = [$error[0], $error[1]];
            }
        }

        $sending = [];
        foreach (is_array($data['sending'] ?? null) ? $data['sending'] : [] as $fingerprint => $count) {
            if (is_int($count)) {
                $sending[(string) $fingerprint] = $count;
            }
        }

        return new self(
            array_values(array_filter(is_array($data['sent'] ?? null) ? $data['sent'] : [], is_int(...))),
            $errors,
            is_int($data['held_back'] ?? null) ? $data['held_back'] : 0,
            is_int($data['paused_until'] ?? null) ? $data['paused_until'] : 0,
            is_int($data['failed_at'] ?? null) ? $data['failed_at'] : 0,
            $sending,
        );
    }

    public function toJson(): string
    {
        return json_encode([
            'sent' => $this->sent,
            'errors' => $this->errors,
            'held_back' => $this->heldBack,
            'paused_until' => $this->pausedUntil,
            'failed_at' => $this->failedAt,
            'sending' => $this->sending,
        ], JSON_THROW_ON_ERROR);
    }
}
