<?php

declare(strict_types=1);

namespace Tomvondracek\ErrorAlerts\Delivery;

/**
 * What the throttle remembers between requests: hashes, times and counts, and for errors that were held back
 * also their class and place. Nothing that a visitor wrote.
 *
 * Version 1.0 has no `held`, `held_others` and `sending_names`. It reads the rest as before, and so does this
 * one with a file of version 1.0.
 */
final class ThrottleState
{
    /**
     * Names of errors that were held back. As many as an email can show.
     */
    private const MAX_HELD = 30;

    /**
     * @param list<int>                      $sent        when the emails of the last hour were sent
     * @param array<string, array{int, int}> $errors      fingerprint => [last sent, held back since]
     * @param int                            $heldBack    emails held back since the last one
     * @param int                           $pausedUntil nothing is sent before: an email is on its way, or one failed
     * @param int                           $failedAt    when the last email failed; 0 when it didn't
     * @param array<string, int>             $sending     fingerprint => occurrences, of the email on its way
     * @param array<string, array{int, int}> $held        name of an error => [occurrences, 1: of the site's own code], held back since the last email
     * @param int                            $heldOthers  occurrences of those that there was no room for
     * @param array<string, array{int, int}> $sendingNames like $held, of the email on its way
     */
    public function __construct(
        public array $sent = [],
        public array $errors = [],
        public int $heldBack = 0,
        public int $pausedUntil = 0,
        public int $failedAt = 0,
        public array $sending = [],
        public array $held = [],
        public int $heldOthers = 0,
        public array $sendingNames = [],
    ) {
    }

    /**
     * Has the next email name an error. Whoever sends strange requests to Bolt can cause many of them: those
     * where the site's own code is involved stay in any case, and then those that happen most often. The
     * same name is only there once, whatever else is different.
     */
    public function hold(string $name, int $count, int $isOwn): void
    {
        $count += $this->held[$name][0] ?? 0;
        $isOwn = max($isOwn, $this->held[$name][1] ?? 0);
        unset($this->held[$name]);
        // In front: the last one comes first when nothing else makes a difference.
        $this->held = [
            $name => [$count, $isOwn],
            ...$this->held,
        ];
        uasort($this->held, static fn (array $a, array $b): int => [$b[1], $b[0]] <=> [$a[1], $a[0]]);
        while (count($this->held) > self::MAX_HELD) {
            $this->dropLastHeld();
        }
    }

    /**
     * Anything unreadable (a new or damaged file) counts as "nothing sent yet".
     */
    public static function fromJson(string $json): self
    {
        $data = json_decode($json, true);
        $data = is_array($data) ? $data : [];
        $sending = [];
        foreach (is_array($data['sending'] ?? null) ? $data['sending'] : [] as $fingerprint => $count) {
            if (is_int($count)) {
                $sending[(string) $fingerprint] = $count;
            }
        }

        return new self(
            array_values(array_filter(is_array($data['sent'] ?? null) ? $data['sent'] : [], is_int(...))),
            self::pairs($data['errors'] ?? null),
            is_int($data['held_back'] ?? null) ? $data['held_back'] : 0,
            is_int($data['paused_until'] ?? null) ? $data['paused_until'] : 0,
            is_int($data['failed_at'] ?? null) ? $data['failed_at'] : 0,
            $sending,
            self::pairs($data['held'] ?? null),
            is_int($data['held_others'] ?? null) ? $data['held_others'] : 0,
            self::pairs($data['sending_names'] ?? null),
        );
    }

    /**
     * In at most so many bytes: the names must leave the room that the limits need.
     */
    public function toJson(int $maxBytes): string
    {
        $json = $this->encode();
        while (mb_strlen($json, '8bit') > $maxBytes && ($this->held !== [] || $this->sendingNames !== [])) {
            if ($this->held !== []) {
                $this->dropLastHeld();
            } else {
                array_pop($this->sendingNames);
            }

            $json = $this->encode();
        }

        return $json;
    }

    private function dropLastHeld(): void
    {
        $this->heldOthers += array_pop($this->held)[0] ?? 0;
    }

    private function encode(): string
    {
        return json_encode([
            'sent' => $this->sent,
            'errors' => $this->errors,
            'held_back' => $this->heldBack,
            'paused_until' => $this->pausedUntil,
            'failed_at' => $this->failedAt,
            'sending' => $this->sending,
            'held' => $this->held,
            'held_others' => $this->heldOthers,
            'sending_names' => $this->sendingNames,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    /**
     * @return array<string, array{int, int}>
     */
    private static function pairs(mixed $data): array
    {
        $pairs = [];
        foreach (is_array($data) ? $data : [] as $key => $pair) {
            if (is_array($pair) && is_int($pair[0] ?? null) && is_int($pair[1] ?? null)) {
                $pairs[(string) $key] = [$pair[0], $pair[1]];
            }
        }

        return $pairs;
    }
}
