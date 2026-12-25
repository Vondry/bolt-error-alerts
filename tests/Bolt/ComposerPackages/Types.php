<?php

declare(strict_types=1);

namespace ComposerPackages;

use Composer\Package\PackageInterface;

/**
 * In a project, `drupol/composer-packages` generates this class from the lock file. Here it lists the
 * package that is being tested, which is not in its own lock file.
 */
final class Types
{
    /**
     * @return iterable<PackageInterface>
     */
    public static function get(string $type): iterable
    {
        foreach (Packages::all() as $package) {
            if ($package->getType() === $type && getenv('ERROR_ALERTS_TEST_WITHOUT') === false) {
                yield $package;
            }
        }
    }
}
