<?php

declare(strict_types=1);

namespace Tomvondracek\ErrorAlerts\Delivery;

use Closure;
use Psr\Clock\ClockInterface;
use RuntimeException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Tomvondracek\ErrorAlerts\Alert\Alert;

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
     * Bytes of the file, enough for MAX_ERRORS and the emails of an hour. The names of errors that were held
     * back get what is left.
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
     * Decides which of these errors to send now. Nothing else is let through until succeeded() or failed().
     * If neither comes, because the process died, the email counts as failed after PAUSE seconds.
     *
     * @param array<string, int> $occurrences fingerprint => how often it happened in this request
     * @param int                $repeatAfter minutes
     * @param array<string, Alert> $alerts    by fingerprint: the next email names those that are held back
     *
     * @throws RuntimeException when the state can't be kept. Without it, nothing would limit the emails.
     */
    public function admit(array $occurrences, int $repeatAfter, int $maxPerHour, array $alerts = []): Admission
    {
        return $this->update(static function (ThrottleState $state, int $now) use ($occurrences, $repeatAfter, $maxPerHour, $alerts): Admission {
            $isPaused = self::isPaused($state, $now);
            $isAfterCrash = $state->sending !== [] && ! $isPaused;
            if ($isAfterCrash) {
                self::giveUp($state, $now);
            }

            $due = [];
            foreach ($occurrences as $fingerprint => $count) {
                if (self::isWithin($state->errors[$fingerprint][0] ?? 0, $repeatAfter * 60, $now)) {
                    $state->errors[$fingerprint][1] += $count;
                } else {
                    $due[$fingerprint] = $state->errors[$fingerprint][1] ?? 0;
                }
            }

            if ($due === []) {
                return new Admission();
            }

            $state->sent = array_values(array_filter($state->sent, static fn (int $time): bool => self::isWithin($time, self::HOUR, $now)));
            if ($isPaused || count($state->sent) >= $maxPerHour) {
                ++$state->heldBack;
                foreach (array_keys($due) as $fingerprint) {
                    self::remember($state, $fingerprint, $occurrences[$fingerprint], $now);
                    if (isset($alerts[$fingerprint])) {
                        $state->hold($alerts[$fingerprint]->origin, $occurrences[$fingerprint], (int) $alerts[$fingerprint]->isOwn);
                    }
                }

                return new Admission();
            }

            $state->sent[] = $now;
            $state->pausedUntil = $now + self::PAUSE;
            foreach ($due as $fingerprint => $heldBack) {
                $state->sending[$fingerprint] = $heldBack + $occurrences[$fingerprint];
                if (isset($alerts[$fingerprint])) {
                    $name = $alerts[$fingerprint]->origin;
                    $state->sendingNames[$name] = [($state->sendingNames[$name][0] ?? 0) + $occurrences[$fingerprint], (int) $alerts[$fingerprint]->isOwn];
                }
                // To the end: the first ones are forgotten first.
                unset($state->errors[$fingerprint]);
                $state->errors[$fingerprint] = [$now, 0];
            }
            self::forget($state, $now);

            return new Admission(
                $due,
                $state->heldBack,
                count($state->sent) >= $maxPerHour ? $state->sent[0] + self::HOUR : null,
                $isAfterCrash,
                array_map(static fn (array $error): int => $error[0], $state->held),
                $state->heldOthers
            );
        });
    }

    /**
     * An email went out.
     *
     * @throws RuntimeException when the state can't be kept
     */
    public function succeeded(Admission $admission = new Admission()): void
    {
        $this->update(static function (ThrottleState $state) use ($admission): void {
            $state->sending = [];
            $state->sendingNames = [];
            $state->heldBack = max(0, $state->heldBack - $admission->heldBack);
            // Not those that were held back in the meantime.
            foreach ($admission->heldErrors as $name => $count) {
                if (isset($state->held[$name]) && ($state->held[$name][0] -= $count) <= 0) {
                    unset($state->held[$name]);
                }
            }
            $state->heldOthers = max(0, $state->heldOthers - $admission->otherHeldErrors);
            $state->pausedUntil = 0;
            $state->failedAt = 0;
        });
    }

    /**
     * The email that was let through didn't go out.
     *
     * @param bool $pause the mail server doesn't work: its errors are due again, after a pause. False when
     *                    it refused this email: others may pass, and this one would be refused again.
     *
     * @throws RuntimeException when the state can't be kept
     */
    public function failed(bool $pause = true): void
    {
        $this->update(static function (ThrottleState $state, int $now) use ($pause): void {
            if ($pause) {
                self::giveUp($state, $now);
                $state->pausedUntil = $now + self::PAUSE;

                return;
            }

            foreach ($state->sending as $fingerprint => $count) {
                $state->errors[$fingerprint] = [$now, ($state->errors[$fingerprint][1] ?? 0) + $count];
            }
            $state->sending = [];
            self::holdNamesOfSending($state);
            $state->pausedUntil = 0;
            $state->failedAt = $now;
            ++$state->heldBack;
        });
    }

    /**
     * Whether the last email failed, within a day. Also creates the file, while there is space for it.
     *
     * @throws RuntimeException when the state can't be kept
     */
    public function hasFailed(): bool
    {
        return $this->update(static fn (ThrottleState $state, int $now): bool => self::isWithin($state->failedAt, self::DAY, $now)
            || ($state->sending !== [] && ! self::isPaused($state, $now)));
    }

    public function file(): string
    {
        // Without the posix extension, at least apart from the cron jobs of root.
        return sprintf('%s/error_alerts.%s.json', $this->cacheDir, function_exists('posix_geteuid') ? posix_geteuid() : PHP_SAPI);
    }

    /**
     * Its errors are due again.
     */
    private static function giveUp(ThrottleState $state, int $now): void
    {
        foreach ($state->sending as $fingerprint => $count) {
            self::remember($state, $fingerprint, $count, $now);
        }

        $state->sending = [];
        self::holdNamesOfSending($state);
        $state->failedAt = $now;
        ++$state->heldBack;
    }

    /**
     * Nobody got the email with them, so the next one names them.
     */
    private static function holdNamesOfSending(ThrottleState $state): void
    {
        foreach ($state->sendingNames as $name => [$count, $isOwn]) {
            $state->hold($name, $count, $isOwn);
        }

        $state->sendingNames = [];
    }

    /**
     * Counts an error that was not sent. In front of the others, so it never crowds out one that was.
     */
    private static function remember(ThrottleState $state, string $fingerprint, int $count, int $now): void
    {
        $count += $state->errors[$fingerprint][1] ?? 0;
        unset($state->errors[$fingerprint]);
        $state->errors = [
            $fingerprint => [0, $count],
            ...$state->errors,
        ];
        self::forget($state, $now);
    }

    private static function forget(ThrottleState $state, int $now): void
    {
        $state->errors = array_slice(
            array_filter($state->errors, static fn (array $error): bool => $error[0] === 0 || self::isWithin($error[0], self::DAY, $now)),
            -self::MAX_ERRORS
        );
    }

    private static function isPaused(ThrottleState $state, int $now): bool
    {
        return $state->pausedUntil > $now && $state->pausedUntil <= $now + self::PAUSE;
    }

    /**
     * A clock that was wrong for a while must not stop the emails until the time it showed.
     */
    private static function isWithin(int $time, int $seconds, int $now): bool
    {
        return $time > $now - $seconds && $time <= $now;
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
            if (((fstat($file)['mode'] ?? 0) & 0o077) !== 0) {
                // Whoever can read it can lock it, on a shared server.
                @chmod($this->file(), 0o600);
            }

            $this->lock($file);
            $state = ThrottleState::fromJson((string) stream_get_contents($file, self::SIZE));
            $result = $change($state, $this->clock->now()->getTimestamp());

            rewind($file);
            $written = @fwrite($file, str_pad($state->toJson(self::SIZE), self::SIZE));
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
