<?php

declare(strict_types=1);

/*
 * One request (`run.php /path`) or command (`run.php name argument`) in a process of its own, for
 * errors that end the process. Symfony's Runtime starts it, as in public/index.php and bin/console
 * of a project: it registers the handler for fatal errors.
 */

use Symfony\Bundle\FrameworkBundle\Console\Application;
use Tomvondracek\ErrorAlerts\Tests\Bolt\TestKernel;

$_SERVER['APP_ENV'] = 'prod';
$_SERVER['APP_DEBUG'] = '0';
$_SERVER['APP_RUNTIME_OPTIONS'] = [
    'disable_dotenv' => true,
];

require_once dirname(__DIR__, 2) . '/vendor/autoload_runtime.php';

return static function (): Application|TestKernel {
    $kernel = TestKernel::create();
    $arguments = $_SERVER['argv'] ?? null;
    $argument = is_array($arguments) ? $arguments[1] ?? null : null;
    if (! is_string($argument) || ! str_starts_with($argument, '/')) {
        return new Application($kernel);
    }

    $_SERVER['REQUEST_URI'] = $argument;
    $_SERVER['HTTP_HOST'] = 'example.com';
    $_SERVER['HTTPS'] = 'on';
    $_SERVER['REMOTE_ADDR'] = '192.0.2.1';

    return $kernel;
};
