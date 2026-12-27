<?php

declare(strict_types=1);

namespace Tomvondracek\ErrorAlerts\Log;

use Symfony\Component\ErrorHandler\Error\OutOfMemoryError;

/**
 * Lets a request that used up its memory still report that.
 *
 * Many small objects, such as too many records, fill the memory to the last byte. Symfony's handler
 * for fatal errors then dies while it loads its first class, OutOfMemoryError: no error page, nothing
 * in var/log/ and no alert. PHP tells nobody else about the error, but it asks the autoloaders for
 * that class, and nothing else ever does.
 */
final class OutOfMemory
{
    /**
     * Bytes, for the error page, the log and the email.
     */
    private const EXTRA_MEMORY = 32 * 1024 * 1024;

    private static bool $isPrepared = false;

    /** The limit that makeRoom() has set. */
    private static ?string $raisedLimit = null;

    public static function prepare(): void
    {
        if (self::$isPrepared) {
            return;
        }

        self::$isPrepared = true;
        spl_autoload_register(static function (string $class): void {
            // Only once, as with every class. The process ends with this error.
            if ($class === OutOfMemoryError::class) {
                self::raise();
            }
        }, prepend: true);
    }

    /**
     * For an error that doesn't end the process. Once: the limit is there to stop an import or a worker that
     * uses more and more, whatever it logs.
     */
    public static function makeRoom(): void
    {
        if (self::$raisedLimit === null || self::$raisedLimit !== ini_get('memory_limit')) {
            self::$raisedLimit = self::raise();
        }
    }

    /**
     * @return string|null the new limit; null: it is still the old one
     */
    private static function raise(): ?string
    {
        $limit = ini_parse_quantity((string) ini_get('memory_limit'));
        $needed = memory_get_usage(true) + self::EXTRA_MEMORY;
        // One big allocation fails long before the limit: never lower it. -1 is no limit.
        // Fails when the server fixes the limit (php_admin_value), and warns above PHP 8.5's max_memory_limit.
        if ($limit > 0 && $limit < $needed && @ini_set('memory_limit', (string) $needed) !== false) {
            return (string) $needed;
        }

        return null;
    }
}
