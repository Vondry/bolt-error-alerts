<?php

declare(strict_types=1);

namespace Tomvondracek\ErrorAlerts\Delivery;

use Throwable;
use Tomvondracek\ErrorAlerts\Alert\Alert;
use Tomvondracek\ErrorAlerts\Alert\PendingAlerts;
use Tomvondracek\ErrorAlerts\AlertsConfigLoader;
use Tomvondracek\ErrorAlerts\Log\ErrorLog;

/**
 * Sends the pending alerts, as far as the config and the throttle allow it.
 */
final readonly class AlertSender
{
    /**
     * Seconds, also for a request that ran into max_execution_time, which is an error too, and for a command,
     * which has no limit: a project's template may never end.
     */
    private const TIME_LIMIT = 30;

    public function __construct(
        private PendingAlerts $pending,
        private AlertsConfigLoader $configLoader,
        private Throttle $throttle,
        private AlertMailer $mailer,
    ) {
    }

    /**
     * @throws Throwable when nothing could be sent; SendAlertsSubscriber catches it
     */
    public function flush(): void
    {
        $alerts = $this->pending->drain();
        $omitted = $this->pending->takeOmitted();
        $config = $this->configLoader->load();
        if (! $config->enabled || $config->to === []) {
            return;
        }

        $occurrences = array_map(static fn (Alert $alert): int => $alert->count, $alerts);
        $admission = $this->throttle->admit($occurrences, $config->repeatAfter, $config->maxPerHour, $alerts);
        $due = array_intersect_key($alerts, $admission->due);
        if ($due === []) {
            return;
        }

        self::letTheVisitorGo();
        $timeLimit = (int) ini_get('max_execution_time');
        self::limitTime(self::TIME_LIMIT);

        try {
            $failures = $this->mailer->send($config, $due, $admission, $omitted);
        } catch (Throwable $exception) {
            $this->throttle->failed(! AlertMailer::isRefusal($exception));

            throw $exception;
        } finally {
            self::limitTime($timeLimit);
        }

        $this->throttle->succeeded($admission);
        foreach ($failures as $recipient => $failure) {
            ErrorLog::write('could not send an email to ' . $recipient, $failure);
        }
    }

    /**
     * From here on it may take a while.
     */
    private static function letTheVisitorGo(): void
    {
        // Their next page would wait for the session of this one.
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        // Symfony has done this for a normal page, but not after exit() or a fatal error.
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        } elseif (function_exists('litespeed_finish_request')) {
            litespeed_finish_request();
        }
    }

    private static function limitTime(int $seconds): void
    {
        if (function_exists('set_time_limit')) {
            set_time_limit($seconds);
        }
    }
}
