<?php

declare(strict_types=1);

namespace Tomvondracek\ErrorAlerts\Tests\Docker;

use RuntimeException;

/**
 * The containers of compose.yaml.
 */
final class Compose
{
    /** @var array<string, string> */
    private static array $addresses = [];

    /**
     * @return array{int, string} exit code and output
     */
    public static function run(string ...$arguments): array
    {
        $command = implode(' ', array_map(escapeshellarg(...), ['docker', 'compose', '-f', __DIR__ . '/compose.yaml', ...$arguments]));
        exec($command . ' 2>&1', $output, $code);
        if (in_array($arguments[0] ?? null, ['up', 'stop'], true)) {
            // A container has other ports when it starts again.
            self::$addresses = [];
        }

        return [$code, implode("\n", $output)];
    }

    /**
     * As the user of PHP-FPM, in the directory of the website.
     *
     * @return array{int, string} exit code and output
     */
    public static function onTheWebsite(string ...$command): array
    {
        return self::run('exec', '-T', '--user', 'www-data', 'php', ...$command);
    }

    /**
     * Where a port of a container is on this machine.
     */
    public static function address(string $service, int $port): string
    {
        if (isset(self::$addresses[$service . $port])) {
            return self::$addresses[$service . $port];
        }

        [$code, $address] = self::run('port', $service, (string) $port);
        if ($code !== 0) {
            throw new RuntimeException('The containers are not running. Start them: docker compose -f tests/Docker/compose.yaml up --build --wait. ' . $address);
        }

        return self::$addresses[$service . $port] = $address;
    }
}
