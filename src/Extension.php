<?php

declare(strict_types=1);

namespace Tomvondracek\ErrorAlerts;

use Bolt\Extension\BaseExtension;
use Throwable;
use Tomvondracek\ErrorAlerts\Log\ErrorLog;
use Tomvondracek\ErrorAlerts\Setup\SetupNoticeWidget;
use Tomvondracek\ErrorAlerts\Setup\SetupStatus;

final class Extension extends BaseExtension
{
    private const DASHBOARD_ROUTE = 'bolt_dashboard';

    public function getName(): string
    {
        return 'Error Alerts';
    }

    /**
     * Runs on every browser request: nothing to do on any page but the dashboard.
     */
    public function initialize(): void
    {
        if ($this->getRequest()->attributes->get('_route') !== self::DASHBOARD_ROUTE) {
            return;
        }

        try {
            $this->showProblems();
        } catch (Throwable $exception) {
            // The dashboard matters more than the notice.
            ErrorLog::write('could not check its setup', $exception);
        }
    }

    private function showProblems(): void
    {
        // The namespace is registered at container level, in config/services.yaml (copied to
        // config/packages/extension_bolt-error-alerts.yaml by `extensions:configure`). This is for
        // projects that have not run it yet, which is one of the problems to show.
        $this->addTwigNamespace('bolt-error-alerts');

        $status = $this->getService(SetupStatus::class);
        $problems = $status instanceof SetupStatus ? $status->problems() : [];
        if ($problems !== []) {
            $this->addWidget(new SetupNoticeWidget($problems));
        }
    }
}
