<?php

declare(strict_types=1);

namespace Tomvondracek\ErrorAlerts\Log;

use Throwable;
use Tomvondracek\ErrorAlerts\Alert\Scrubber;

/**
 * PHP's own error log, for the failures of the extension itself. Not the site's logger: that may be what
 * is broken, and it would report them to the extension again.
 */
final class ErrorLog
{
    /**
     * Never throws: the last resort of code that must not fail.
     */
    public static function write(string $what, Throwable $exception): void
    {
        // Some hosts disable it.
        if (function_exists('error_log')) {
            error_log(sprintf('Error Alerts %s: %s: %s', $what, $exception::class, (new Scrubber())->scrub($exception->getMessage())));
        }
    }
}
