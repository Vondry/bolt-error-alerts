<?php

declare(strict_types=1);

namespace Tomvondracek\ErrorAlerts\Tests\Delivery;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;
use Tomvondracek\ErrorAlerts\Alert\Alert;
use Tomvondracek\ErrorAlerts\Delivery\Admission;
use Tomvondracek\ErrorAlerts\Delivery\Throttle;

final class ThrottleTest extends TestCase
{
    private string $dir;
    private MockClock $clock;
    private Throttle $throttle;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/error-alerts-throttle-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
        $this->clock = new MockClock('2026-12-25 10:00:00');
        $this->throttle = new Throttle($this->dir, $this->clock);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->dir);
    }

    public function testTheSameErrorOncePerPeriod(): void
    {
        self::assertSame([
            'a' => 0,
        ], $this->admit([
            'a' => 1,
        ])->due);
        self::assertSame([], $this->admit([
            'a' => 1,
        ])->due);

        $this->clock->modify('+59 minutes 59 seconds');
        self::assertSame([
            'b' => 0,
        ], $this->admit([
            'a' => 3,
            'b' => 1,
        ])->due, 'another error is sent at once');

        $this->clock->modify('+1 second');
        self::assertSame([
            'a' => 4,
        ], $this->admit([
            'a' => 1,
        ])->due, 'with the number of times it was held back');

        $this->clock->modify('+60 minutes');
        self::assertSame([
            'a' => 0,
        ], $this->admit([
            'a' => 1,
        ])->due);
    }

    public function testRepeatAfterIsInMinutes(): void
    {
        $this->admit([
            'a' => 1,
        ], repeatAfter: 5);
        $this->clock->modify('+5 minutes');

        self::assertNotSame([], $this->admit([
            'a' => 1,
        ], repeatAfter: 5)->due);
    }

    public function testNoMoreThanTheLimitInAnyHour(): void
    {
        foreach (['a', 'b', 'c'] as $fingerprint) {
            self::assertNotSame([], $this->admit([
                $fingerprint => 1,
            ], maxPerHour: 3)->due);
            $this->clock->modify('+10 minutes');
        }

        self::assertEquals(new Admission(), $this->admit([
            'd' => 1,
        ], maxPerHour: 3));
        self::assertEquals(new Admission(), $this->admit([
            'e' => 1,
        ], maxPerHour: 3));

        // An hour after the first one.
        $this->clock->modify('+30 minutes');
        self::assertEquals(new Admission([
            'd' => 1,
        ], 2, $this->clock->now()->getTimestamp() + 600), $this->admit([
            'd' => 1,
        ], maxPerHour: 3));
        self::assertEquals(new Admission(), $this->admit([
            'e' => 1,
        ], maxPerHour: 3));
    }

    public function testPausesAfterAFailure(): void
    {
        $this->admit([
            'a' => 1,
        ]);
        $this->admit([
            'a' => 2,
        ]);
        $this->clock->modify('+1 hour');
        $admission = $this->throttle->admit([
            'a' => 1,
        ], 60, 10);
        self::assertSame([
            'a' => 2,
        ], $admission->due);
        self::assertFalse($this->throttle->hasFailed());

        $this->throttle->failed();

        self::assertTrue($this->throttle->hasFailed());
        self::assertSame([], $this->admit([
            'b' => 1,
        ])->due);

        $this->clock->modify(sprintf('+%d seconds', Throttle::PAUSE));
        self::assertEquals(new Admission([
            'a' => 3,
        ], 2), $this->admit([
            'a' => 1,
        ]), 'the same error is due again, and nothing that was held back is forgotten');
    }

    /**
     * Or a mail server that doesn't answer would keep every PHP process busy.
     */
    public function testOneEmailAtATime(): void
    {
        $a = [
            'a' => 1,
        ];
        $b = [
            'b' => 1,
        ];
        self::assertNotSame([], $this->throttle->admit($a, 60, 10)->due);
        self::assertSame([], $this->throttle->admit($b, 60, 10)->due, 'the first one is still on its way');
        self::assertFalse($this->throttle->hasFailed());

        $this->throttle->succeeded();
        self::assertEquals(new Admission([
            'b' => 1,
        ], 1), $this->throttle->admit($b, 60, 10));

        // That process died.
        $this->clock->modify(sprintf('+%d seconds', Throttle::PAUSE));
        self::assertNotSame([], $this->throttle->admit([
            'c' => 1,
        ], 60, 10)->due);
    }

    /**
     * There is room for a hundred.
     */
    public function testForgetsTheErrorsThatWereSentLongestAgo(): void
    {
        $others = array_fill_keys(array_map(static fn (int $i): string => 'other' . $i, range(1, 99)), 1);
        $this->admit([
            'a' => 1,
            ...$others,
        ]);
        $this->clock->modify('+61 minutes');
        $this->admit([
            'a' => 1,
        ]);
        $this->admit([
            'new' => 1,
        ]);

        self::assertSame([], $this->admit([
            'a' => 1,
        ])->due);
    }

    /**
     * PHP-FPM was reloaded, or a template used up the memory, while an email was being sent.
     */
    public function testAnEmailOfAProcessThatDiedCountsAsFailed(): void
    {
        self::assertFalse($this->throttle->admit([
            'a' => 40,
        ], 60, 10)->isAfterCrash);

        $this->clock->modify('+5 minutes');
        self::assertFalse($this->throttle->hasFailed(), 'it may still be on its way');
        self::assertSame([], $this->throttle->admit([
            'a' => 2,
        ], 60, 10)->due);

        $this->clock->modify('+5 minutes');
        self::assertTrue($this->throttle->hasFailed());
        self::assertEquals(new Admission([
            'a' => 42,
        ], 1, null, true), $admission = $this->throttle->admit([
            'a' => 1,
        ], 60, 10));

        $this->throttle->succeeded($admission);
        self::assertFalse($this->throttle->hasFailed());
        $this->clock->modify('+61 minutes');
        self::assertEquals(new Admission([
            'a' => 0,
        ]), $this->admit([
            'a' => 1,
        ]));
    }

    /**
     * Also with emails about other errors in between, and also when it could never be sent.
     */
    public function testNothingThatWasHeldBackIsForgotten(): void
    {
        $this->throttle->admit([
            'a' => 40,
        ], 60, 10);
        $this->throttle->failed();
        $this->throttle->admit([
            'a' => 2,
            'b' => 3,
        ], 60, 10);
        $this->clock->modify('+10 minutes');
        self::assertSame([
            'c' => 0,
        ], $this->admit([
            'c' => 1,
        ])->due);

        self::assertSame([
            'a' => 42,
            'b' => 3,
        ], $this->admit([
            'a' => 1,
            'b' => 1,
        ])->due);
    }

    /**
     * Whoever can read the file can lock it.
     */
    public function testTheFileIsPrivate(): void
    {
        file_put_contents($this->throttle->file(), '');
        chmod($this->throttle->file(), 0o644);

        $this->throttle->hasFailed();

        clearstatcache();
        self::assertSame(0o600, fileperms($this->throttle->file()) & 0o777);
    }

    public function testWithoutThePosixExtensionTheFileIsNotTheOneOfTheCronJobs(): void
    {
        $code = sprintf('require %s; echo basename((new %s("/x", new %s()))->file());', var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true), Throttle::class, MockClock::class);

        self::assertSame('error_alerts.cli.json', shell_exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=0 -d disable_functions=posix_geteuid -r ' . escapeshellarg($code)));
    }

    public function testARefusedEmailIsNoReasonToPause(): void
    {
        $admission = $this->throttle->admit([
            'a' => 1,
        ], 60, 10);

        $this->throttle->failed(false);

        self::assertTrue($this->throttle->hasFailed());
        self::assertSame([], $this->admit([
            'a' => 1,
        ])->due, 'it would be refused again');
        self::assertEquals(new Admission([
            'b' => 0,
        ], 1), $this->admit([
            'b' => 1,
        ]));
        self::assertFalse($this->throttle->hasFailed());
    }

    public function testAFailureIsOldNewsAfterADay(): void
    {
        $this->throttle->failed();
        $this->clock->modify('+23 hours');
        self::assertTrue($this->throttle->hasFailed());

        $this->clock->modify('+1 hour');
        self::assertFalse($this->throttle->hasFailed());
    }

    public function testTheLastEmailOfTheHourKnowsWhenTheNextOneMayBeSent(): void
    {
        $start = $this->clock->now()
            ->getTimestamp();
        self::assertNull($this->admit([
            'a' => 1,
        ], maxPerHour: 2)->limitedTo);
        $this->clock->modify('+10 minutes');

        self::assertSame($start + 3600, $this->admit([
            'b' => 1,
        ], maxPerHour: 2)->limitedTo);
    }

    /**
     * The clock of the server was ahead for a while.
     */
    #[TestWith(['{"sent": [%1$d]}'])]
    #[TestWith(['{"errors": {"a": [%1$d, 0]}}'])]
    #[TestWith(['{"paused_until": %1$d}'])]
    public function testTimesInTheFutureDoNotStopTheEmails(string $state): void
    {
        file_put_contents($this->throttle->file(), sprintf($state, $this->clock->now()->getTimestamp() + 86400 * 365));

        self::assertNotSame([], $this->admit([
            'a' => 1,
        ], maxPerHour: 1)->due);
    }

    /**
     * What is left of it must not make the new content unreadable: nothing would be limited any more.
     */
    public function testAFileThatIsTooLong(): void
    {
        file_put_contents($this->throttle->file(), str_repeat('x', 20_000));
        $this->admit([
            'a' => 1,
        ]);

        self::assertSame([], $this->admit([
            'a' => 1,
        ])->due);
        clearstatcache();
        self::assertSame(8192, filesize($this->throttle->file()));
    }

    /**
     * A process that hangs with the lock must not make the others hang.
     */
    public function testDoesNotWaitForeverForTheLock(): void
    {
        $file = fopen($this->throttle->file(), 'c+');
        self::assertIsResource($file);
        self::assertTrue(flock($file, LOCK_EX));
        $start = hrtime(true);

        try {
            $this->throttle->hasFailed();
            self::fail('It is locked.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('can\'t lock', $exception->getMessage());
        } finally {
            fclose($file);
        }

        self::assertLessThan(3, (hrtime(true) - $start) / 1e9);
    }

    /**
     * As on a full disk, when the file is new.
     */
    public function testNothingPassesWhenTheFileCannotBeWritten(): void
    {
        self::assertTrue(stream_wrapper_register('fulldisk', FullDisk::class));

        try {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('can\'t write');

            (new Throttle('fulldisk://cache', $this->clock))->admit([
                'a' => 1,
            ], 60, 10);
        } finally {
            stream_wrapper_unregister('fulldisk');
        }
    }

    /**
     * A file that root's cron job created is read-only for PHP-FPM.
     */
    public function testEveryUserHasAFile(): void
    {
        self::assertSame(sprintf('%s/error_alerts.%d.json', $this->dir, posix_geteuid()), $this->throttle->file());
    }

    /**
     * Written in place, an existing file needs no space on the disk.
     */
    public function testTheFileKeepsItsSize(): void
    {
        for ($i = 0; $i < 300; ++$i) {
            $this->admit([
                'e' . mb_substr(hash('xxh128', (string) $i), 0, 15) => 1_000_000,
            ], maxPerHour: 60);
            $this->admit([
                'e' . mb_substr(hash('xxh128', (string) $i), 0, 15) => 1_000_000,
            ], maxPerHour: 60);
            $this->clock->modify('+61 seconds');
            clearstatcache();
            self::assertSame(8192, filesize($this->throttle->file()));
        }

        self::assertSame([], $this->admit([
            'e' . mb_substr(hash('xxh128', '299'), 0, 15) => 1,
        ])->due, 'the last ones are remembered');
    }

    /**
     * Written by version 1.0, before an update.
     */
    public function testAFileWithoutNames(): void
    {
        $now = $this->clock->now()
            ->getTimestamp();
        file_put_contents($this->throttle->file(), sprintf('%-8192s', sprintf('{"sent":[%1$d],"errors":{"a":[%1$d,3],"b":[0,2]},"held_back":2,"paused_until":0,"failed_at":0,"sending":[]}', $now)));

        self::assertEquals(new Admission([
            'b' => 2,
        ], 2, $now + 3600), $this->throttle->admit([
            'a' => 1,
            'b' => 1,
        ], 60, 2, $this->alerts('a', 'b')), 'the limits go on');
    }

    /**
     * And after going back to it: the same size, and nothing but what it knows where it looks.
     */
    public function testVersion10CanReadTheFile(): void
    {
        $this->admit([
            'first' => 1,
        ], maxPerHour: 1);
        for ($i = 0; $i < 60; ++$i) {
            $this->throttle->admit([
                'e' . $i => 1,
            ], 60, 1, $this->alerts('e' . $i));
        }
        $this->clock->modify('+1 hour');
        $this->throttle->admit([
            'last' => 1,
        ], 60, 1, $this->alerts('last'));

        clearstatcache();
        self::assertSame(8192, filesize($this->throttle->file()));
        $state = json_decode((string) file_get_contents($this->throttle->file()), true);
        self::assertIsArray($state);
        self::assertIsArray($state['errors']);
        self::assertCount(62, $state['errors']);
        foreach ($state['errors'] as $error) {
            self::assertIsArray($error);
            self::assertSame(['integer', 'integer'], array_map(gettype(...), $error));
        }
        self::assertSame([
            'last' => 1,
        ], $state['sending']);
        self::assertSame(60, $state['held_back']);
    }

    /**
     * The limits are more important than names, however long those are.
     */
    public function testTheNamesLeaveRoomForTheLimits(): void
    {
        $this->admit([
            'first' => 1,
        ], maxPerHour: 1);
        for ($i = 0; $i < 99; ++$i) {
            $fingerprint = 'e' . mb_substr(hash('xxh128', (string) $i), 0, 15);
            $this->throttle->admit([
                $fingerprint => 1_000_000,
            ], 60, 1, [
                $fingerprint => new Alert($fingerprint, '', $i . str_repeat('ž', 155), ''),
            ]);
        }
        clearstatcache();
        self::assertSame(8192, filesize($this->throttle->file()));

        $this->clock->modify('+1 hour');
        $admission = $this->throttle->admit([
            'e' . mb_substr(hash('xxh128', '98'), 0, 15) => 1,
        ], 60, 1);
        self::assertSame([1_000_000], array_values($admission->due));
        self::assertNotSame([], $admission->heldErrors);
        self::assertSame(99_000_000, array_sum($admission->heldErrors) + $admission->otherHeldErrors);
    }

    /**
     * The email was already written, so it can't name them.
     */
    public function testErrorsThatAreHeldBackDuringAnEmailAreForTheNextOne(): void
    {
        $this->throttle->admit([
            'a' => 1,
        ], 60, 10, $this->alerts('a'));
        $this->throttle->failed();
        $this->clock->modify('+10 minutes');

        $admission = $this->throttle->admit([
            'b' => 1,
        ], 60, 10, $this->alerts('b'));
        self::assertSame([
            'Error a' => 1,
        ], $admission->heldErrors);
        $this->throttle->admit([
            'a' => 1,
            'c' => 2,
        ], 60, 10, $this->alerts('a', 'c'));
        // `error-alerts:test`, meanwhile.
        $this->throttle->succeeded();
        $this->throttle->succeeded($admission);

        self::assertSame([
            'Error c' => 2,
            'Error a' => 1,
        ], $this->throttle->admit([
            'd' => 1,
        ], 60, 10)->heldErrors);
    }

    public function testAProcessThatDiedLeavesTheNamesOfItsErrors(): void
    {
        $this->throttle->admit([
            'a' => 1,
        ], 60, 10, $this->alerts('a'));
        $this->clock->modify('+10 minutes');

        self::assertSame([
            'Error a' => 1,
        ], $this->throttle->admit([
            'b' => 1,
        ], 60, 10)->heldErrors);
    }

    #[TestWith([''])]
    #[TestWith(['{"sent": [17'])]
    #[TestWith(['[]'])]
    #[TestWith(['{"sent": 5, "errors": {"a": 1, "b": [1], "c": ["x", 1]}, "held_back": "x", "paused_until": null}'])]
    #[TestWith(['{"held": {"a": 1, "b": ["x", 1]}, "held_others": "x", "sending_names": 5}'])]
    public function testADamagedFileIsLikeANewOne(string $content): void
    {
        file_put_contents($this->throttle->file(), $content);

        self::assertEquals(new Admission([
            'a' => 0,
        ]), $this->admit([
            'a' => 1,
        ]));
        self::assertSame([], $this->admit([
            'a' => 1,
        ])->due);
    }

    /**
     * Rather none than a flood.
     */
    public function testNothingPassesWhenTheStateCannotBeKept(): void
    {
        $throttle = new Throttle($this->dir . '/missing', $this->clock);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('can\'t write ' . $throttle->file());

        $throttle->admit([
            'a' => 1,
        ], 60, 10);
    }

    /**
     * A page that breaks for many visitors at the same moment.
     */
    public function testOnlyOneOfManyProcessesPasses(): void
    {
        $code = sprintf(
            'require %s; usleep(max(0, (int) ((%F - microtime(true)) * 1e6))); echo count((new %s(%s, new %s()))->admit(["a" => 1], 60, 10)->due);',
            var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true),
            microtime(true) + 0.5,
            Throttle::class,
            var_export($this->dir, true),
            MockClock::class
        );
        $outputs = [];
        for ($i = 0; $i < 8; ++$i) {
            $process = popen(escapeshellarg(PHP_BINARY) . ' -d display_errors=0 -r ' . escapeshellarg($code), 'r');
            self::assertIsResource($process);
            $outputs[] = $process;
        }

        self::assertSame(1, array_sum(array_map(static function ($process): int {
            $output = stream_get_contents($process);
            pclose($process);

            return (int) $output;
        }, $outputs)));
    }

    /**
     * @return array<string, Alert>
     */
    private function alerts(string ...$fingerprints): array
    {
        return array_map(static fn (string $fingerprint): Alert => new Alert($fingerprint, 'Title', 'Error ' . $fingerprint, 'Message'), array_combine($fingerprints, $fingerprints));
    }

    /**
     * And sends it.
     *
     * @param array<string, int> $occurrences
     */
    private function admit(array $occurrences, int $repeatAfter = 60, int $maxPerHour = 10): Admission
    {
        $admission = $this->throttle->admit($occurrences, $repeatAfter, $maxPerHour);
        if ($admission->due !== []) {
            $this->throttle->succeeded($admission);
        }

        return $admission;
    }
}
