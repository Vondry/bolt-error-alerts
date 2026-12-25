<?php

declare(strict_types=1);

namespace ComposerPackages;

use Composer\Package\Loader\ArrayLoader;
use Composer\Package\PackageInterface;
use Generator;

/**
 * See {@see Types}.
 */
final class Packages
{
    /**
     * @return iterable<PackageInterface>
     */
    public static function all(): iterable
    {
        $composerJson = json_decode((string) file_get_contents(dirname(__DIR__, 3) . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);
        assert(is_array($composerJson));

        yield (new ArrayLoader())->load([
            ...$composerJson,
            'version' => 'dev-main',
        ]);
    }

    /**
     * @param callable(PackageInterface): bool $filter
     *
     * @return Generator<PackageInterface>
     */
    public static function find(callable $filter): Generator
    {
        foreach (self::all() as $package) {
            if ($filter($package)) {
                yield $package;
            }
        }
    }
}
