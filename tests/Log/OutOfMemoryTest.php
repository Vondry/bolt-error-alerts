<?php

declare(strict_types=1);

namespace Tomvondracek\ErrorAlerts\Tests\Log;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\ErrorHandler\Error\OutOfMemoryError;
use Tomvondracek\ErrorAlerts\Log\OutOfMemory;

final class OutOfMemoryTest extends TestCase
{
    /**
     * What Symfony does after PHP's fatal error, see also ErrorAlertsInBoltTest.
     */
    public function testMakesRoomWhenSymfonyLoadsTheErrorAndNotBefore(): void
    {
        $code = sprintf(
            'require %s; %s::prepare(); class_exists("Other"); $before = ini_get("memory_limit"); class_exists(%s); echo $before, " ", (int) ini_get("memory_limit") - memory_get_usage(true) > 30 << 20 ? "room" : "none";',
            var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true),
            OutOfMemory::class,
            var_export(OutOfMemoryError::class, true)
        );

        self::assertSame('16M room', shell_exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=0 -d memory_limit=16M -r ' . escapeshellarg($code)));
    }

    /**
     * One big allocation fails while most of the memory is free. The error page may need that.
     */
    #[TestWith(['1G'])]
    #[TestWith(['-1'])]
    public function testNeverLowersTheLimit(string $limit): void
    {
        $before = (string) ini_get('memory_limit');
        ini_set('memory_limit', $limit);

        try {
            OutOfMemory::makeRoom();

            self::assertSame($limit, ini_get('memory_limit'));
        } finally {
            ini_set('memory_limit', $before);
        }
    }

    public function testIsPreparedOnce(): void
    {
        OutOfMemory::prepare();
        $loaders = count(spl_autoload_functions());

        OutOfMemory::prepare();

        self::assertCount($loaders, spl_autoload_functions());
        self::assertFalse(class_exists('Tomvondracek\ErrorAlerts\NoSuchClass'));
    }
}
