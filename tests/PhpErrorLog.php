<?php

declare(strict_types=1);

namespace Tomvondracek\ErrorAlerts\Tests;

use Closure;

trait PhpErrorLog
{
    /**
     * What the code writes with error_log(). Redirected inside the test: PHPUnit has a redirect of its
     * own around it.
     */
    private static function errorLogOf(Closure $code): string
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'error-alerts-log');
        $before = (string) ini_set('error_log', $file);

        try {
            $code();

            return (string) file_get_contents($file);
        } finally {
            ini_set('error_log', $before);
            unlink($file);
        }
    }
}
