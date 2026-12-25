<?php

declare(strict_types=1);

namespace Tomvondracek\ErrorAlerts\Delivery;

use Closure;
use Psr\Clock\ClockInterface;
use RuntimeException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Keeps a broken page with a thousand visitors, or somebody who found a way to cause errors, from
 * filling the mailbox: the same error once per `repeat_after`, and at most `max_per_hour` emails. One at
 * a time, so a mail server that doesn't answer keeps one PHP process busy and not all of them.
 *
 * The state is one small file in the cache directory, changed under a lock:
 * - not in the database or in Bolt's cache, whose failure may be the error to report;
 * - of a fixed size and overwritten in place, so an existing one can also be written on a full disk;
 * - one per system user, because a file created by a cron job of root is read-only for PHP-FPM;
 * - gone after `cache:clear`, so an error that a deployment didn't fix is reported again at once.
 */
final readonly class Throttle
{
    /**
     * After a failed email, for a mail server that is down: seconds.
     */
    public const PAUSE = 600;

    private const HOUR = 3600;
    private const DAY = 86400;

    /**
     * Bytes of the file, enough for MAX_ERRORS and the emails of an hour.
     */
    private const SIZE = 8192;

    private const MAX_ERRORS = 100;

    /**
     * Milliseconds to wait for the lock. Others hold it for less than one, unless they hang.
     */
    private const LOCK_TIMEOUT = 500;

    public function __construct(
        #[Autowire(param: 'kernel.cache_dir')]
        private string $cacheDir,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Decides which of these errors to send now, and counts them as sent. Nothing else is let through
     * until succeeded() or failed(), or for PAUSE seconds if the process dies.
     *
     * @param array<string, int> $occurrences fingerprint => how often it happened in this request
     * @param int                $repeatAfter minutes
     *
     * @throws RuntimeException when the state can't be kept. Without it, nothing would limit the emails.
     */
    public function admit(array $occurrences, int $repeatAfter, int $maxPerHour): Admission
    {
        return $this->update(static function (ThrottleState $state, int $now) use ($occurrences, $repeatAfter, $maxPerHour): Admission {
            // A clock that was wrong for a while must not stop the emails until the time it showed.
            $isWithin = static fn (int $time, int $seconds): bool => $time > $now - $seconds && $time <= $now;
            $state->sent = array_values(array_filter($state->sent, static fn (int $time): bool => $isWithin($time, self::HOUR)));

            $due = [];
            foreach ($occurrences as $fingerprint => $count) {
                if ($isWithin($state->errors[$fingerprint][0] ?? 0, $repeatAfter * 60)) {
                    $state->errors[$fingerprint][1] += $count;
                } else {
                    $due[$fingerprint] = $state->errors[$fingerprint][1] ?? 0;
                }
            }

            if ($due === []) {
                return new Admission();
            }

            $isPaused = $state->pausedUntil > $now && $state->pausedUntil <= $now + self::PAUSE;
            if ($isPaused || count($state->sent) >= $maxPerHour) {
                ++$state->heldBack;

                return new Admission();
            }

            $state->sent[] = $now;
            $isLast = count($state->sent) >= $maxPerHour;
            $admission = new Admission($due, $state->heldBack, $isLast ? $state->sent[0] + self::HOUR : null);

            $state->heldBack = 0;
            $state->pausedUntil = $now + self::PAUSE;
            foreach (array_keys($due) as $fingerprint) {
                // To the end: the first ones are forgotten first.
                unset($state->errors[$fingerprint]);
                $state->errors[$fingerprint] = [$now, 0];
            }
            $state->errors = array_slice(array_filter($state->errors, static fn (array $error): bool => $isWithin($error[0], self::DAY)), -self::MAX_ERRORS);

            return $admission;
        });
    }

    /**
     * An email went out.
     *
     * @throws RuntimeException when the state can't be kept
     */
    public function succeeded(): void
    {
        $this->update(static function (ThrottleState $state): void {
            $state->pausedUntil = 0;
            $state->failedAt = 0;
        });
    }

    /**
     * The email of this admission didn't go out.
     *
     * @param bool $pause the mail server doesn't work: its errors are due again, after a pause. False when
     *                    it refused this email: others may pass, and this one would be refused again.
     *
     * @throws RuntimeException when the state can't be kept
     */
    public function failed(Admission $admission, bool $pause = true): void
    {
        $this->update(static function (ThrottleState $state, int $now) use ($admission, $pause): void {
            $state->pausedUntil = $pause ? $now + self::PAUSE : 0;
            $state->failedAt = $now;
            $state->heldBack += $admission->heldBack + 1;
            foreach ($pause ? $admission->due : [] as $fingerprint => $heldBack) {
                $state->errors[$fingerprint] = [0, $heldBack + 1];
            }
        });
    }

    /**
     * Whether the last email failed, within a day. Also creates the file, while there is space for it.
     *
     * @throws RuntimeException when the state can't be kept
     */
    public function hasFailed(): bool
    {
        return $this->update(static fn (ThrottleState $state, int $now): bool => $state->failedAt > $now - self::DAY && $state->failedAt <= $now);
    }

    public function file(): string
    {
        return sprintf('%s/error_alerts.%d.json', $this->cacheDir, function_exists('posix_geteuid') ? posix_geteuid() : 0);
    }

    /**
     * @template T
     *
     * @param Closure(ThrottleState, int): T $change gets the state and the current time
     *
     * @return T
     */
    private function update(Closure $change): mixed
    {
        $file = @fopen($this->file(), 'c+');
        if ($file === false) {
            throw $this->failure('write');
        }

        try {
            $this->lock($file);
            $state = ThrottleState::fromJson((string) stream_get_contents($file, self::SIZE));
            $result = $change($state, $this->clock->now()->getTimestamp());

            rewind($file);
            $written = @fwrite($file, str_pad($state->toJson(), self::SIZE));
            // The rest of a longer file would make it unreadable, and so lift every limit.
            if ($written !== self::SIZE || ! fflush($file) || ! ftruncate($file, self::SIZE)) {
                throw $this->failure('write');
            }

            return $result;
        } finally {
            // Releases the lock.
            fclose($file);
        }
    }

    /**
     * @param resource $file
     */
    private function lock($file): void
    {
        $deadline = hrtime(true) + self::LOCK_TIMEOUT * 1_000_000;
        while (! flock($file, LOCK_EX | LOCK_NB)) {
            if (hrtime(true) >= $deadline) {
                throw $this->failure('lock');
            }

            usleep(10_000);
        }
    }

    private function failure(string $what): RuntimeException
    {
        return new RuntimeException(sprintf('can\'t %s %s, which limits the number of emails', $what, $this->file()));
    }
}
