<?php

declare(strict_types=1);

namespace Tomvondracek\ErrorAlerts\Tests\Alert;

use PHPUnit\Framework\TestCase;
use Tomvondracek\ErrorAlerts\Alert\Alert;
use Tomvondracek\ErrorAlerts\Alert\PendingAlerts;

final class PendingAlertsTest extends TestCase
{
    public function testCountsTheSameErrorAndForgetsWhatWasTaken(): void
    {
        $pending = new PendingAlerts();
        self::assertTrue($pending->isEmpty());

        $pending->add(new Alert('a', 'A', 'A', ''));
        $pending->add(new Alert('b', 'B', 'B', ''));
        $pending->add(new Alert('a', 'A', 'A', ''));

        self::assertFalse($pending->isEmpty());
        self::assertSame([
            'a' => 2,
            'b' => 1,
        ], array_map(static fn (Alert $alert): int => $alert->count, $pending->drain()));
        self::assertTrue($pending->isEmpty());
        self::assertSame([], $pending->drain());
    }

    public function testKeepsAFewDifferentErrors(): void
    {
        $pending = new PendingAlerts();
        for ($i = 0; $i < 1000; ++$i) {
            $pending->add(new Alert('e' . $i, '', '', ''));
        }

        self::assertCount(PendingAlerts::MAX, $pending->drain());
        self::assertSame(1000 - PendingAlerts::MAX, $pending->takeOmitted());
        self::assertSame(0, $pending->takeOmitted());
    }

    /**
     * It comes last, when the import has logged a lot already.
     */
    public function testTheExceptionIsNotTheOneThatIsLeftOut(): void
    {
        $pending = new PendingAlerts();
        for ($i = 0; $i < PendingAlerts::MAX; ++$i) {
            $pending->add(new Alert('log' . $i, '', '', ''));
        }
        $pending->add(new Alert('exception', '', '', '', 'RuntimeException'));

        self::assertSame(['log0', 'log1', 'log2', 'log3', 'exception'], array_keys($pending->drain()));
        self::assertSame(1, $pending->takeOmitted());
    }

    /**
     * The same exception twice, but logged by the site as well: not only the visitor has made a mistake.
     */
    public function testOnlyWhatTheResponseIsAboutGoesWithA4xx(): void
    {
        foreach ([[true, false], [false, true]] as $order) {
            $pending = new PendingAlerts();
            foreach ($order as $isUncaught) {
                $pending->add(new Alert('a', 'A', 'A', '', isUncaught: $isUncaught));
            }
            $pending->add(new Alert('b', 'B', 'B', '', isUncaught: true));
            $pending->answered(400);

            self::assertSame(['a'], array_keys($pending->drain()));
        }
    }

    public function testTheStatusIsTheOneOfTheResponse(): void
    {
        $pending = new PendingAlerts();
        $facts = [
            'Status' => '500',
            'Route' => 'shop',
        ];
        $pending->add(new Alert('a', 'A', 'A', '', facts: $facts, isUncaught: true));
        $pending->add(new Alert('a', 'A', 'A', '', facts: $facts, isUncaught: true));
        $pending->add(new Alert('b', 'B', 'B', '', facts: $facts));
        $pending->answered(503);

        $alerts = $pending->drain();
        self::assertSame([
            'Status' => '503',
            'Route' => 'shop',
        ], $alerts['a']->facts);
        self::assertSame(2, $alerts['a']->count);
        self::assertSame($facts, $alerts['b']->facts);
    }

    public function testExceptionsDoNotReplaceEachOther(): void
    {
        $pending = new PendingAlerts();
        for ($i = 0; $i <= PendingAlerts::MAX; ++$i) {
            $pending->add(new Alert('e' . $i, '', '', '', 'RuntimeException'));
        }

        self::assertSame(['e0', 'e1', 'e2', 'e3', 'e4'], array_keys($pending->drain()));
    }
}
