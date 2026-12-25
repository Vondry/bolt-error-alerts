<?php

declare(strict_types=1);

namespace Tomvondracek\ErrorAlerts\Setup;

use Bolt\Widget\BaseWidget;
use Bolt\Widget\Injector\AdditionalTarget;
use Bolt\Widget\Injector\RequestZone;
use Bolt\Widget\TwigAwareInterface;

/**
 * A notice on the dashboard while alerts can't be sent. Registered only then (Extension::initialize()).
 */
final class SetupNoticeWidget extends BaseWidget implements TwigAwareInterface
{
    protected $name = 'Error Alerts notice';
    protected $target = AdditionalTarget::WIDGET_BACK_DASHBOARD_ASIDE_TOP;
    protected $zone = RequestZone::BACKEND;
    protected $priority = 50;
    protected $template = '@bolt-error-alerts/setup_notice.html.twig';

    /**
     * @param list<string> $problems
     */
    public function __construct(
        private readonly array $problems = [],
    ) {
    }

    /**
     * @param array<array-key, mixed> $params
     */
    protected function run(array $params = []): ?string
    {
        return parent::run($params + [
            'problems' => $this->problems,
        ]);
    }
}
