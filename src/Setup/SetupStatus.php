<?php

declare(strict_types=1);

namespace Tomvondracek\ErrorAlerts\Setup;

use RuntimeException;
use Symfony\Component\DependencyInjection\Attribute\Autoconfigure;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Throwable;
use Tomvondracek\ErrorAlerts\AlertsConfigLoader;
use Tomvondracek\ErrorAlerts\BoltSettings;
use Tomvondracek\ErrorAlerts\Delivery\AlertMailer;
use Tomvondracek\ErrorAlerts\Delivery\EmailFactory;
use Tomvondracek\ErrorAlerts\Delivery\Throttle;
use Tomvondracek\ErrorAlerts\Exception\InvalidConfigurationException;

/**
 * What keeps alerts from being sent. An extension that says nothing when all is well must not say
 * nothing when it is broken: the dashboard and `error-alerts:test` show these.
 */
#[Autoconfigure(public: true)]
final readonly class SetupStatus
{
    public function __construct(
        private AlertsConfigLoader $configLoader,
        private BoltSettings $settings,
        private Throttle $throttle,
        private AlertMailer $mailer,
        private EmailFactory $emails,
        #[Autowire(param: 'kernel.project_dir')]
        private string $projectDir,
    ) {
    }

    /**
     * @return list<string>
     */
    public function problems(): array
    {
        $problems = [];
        $configFile = 'config/extensions/' . AlertsConfigLoader::CONFIG_BASENAME . '.yaml';

        // The copy adds the handler to the loggers.
        $copy = 'config/packages/extension_' . basename(dirname(__DIR__, 2)) . '.yaml';
        if (@file_get_contents($this->projectDir . '/' . $copy) !== file_get_contents(dirname(__DIR__, 2) . '/config/services.yaml')) {
            $problems[] = sprintf('%s is missing or outdated. Run `bin/console extensions:configure` and `bin/console cache:clear` on the server.', $copy);
        }

        try {
            $config = $this->configLoader->load();
            if (! $config->enabled) {
                return [];
            }

            if ($config->to === []) {
                $problems[] = sprintf('Nobody gets the alerts. Set `to` in %s.', $configFile);
            }

            if ($config->from === null && $this->settings->sender() === null) {
                $problems[] = sprintf('The emails have no sender. Set `from` in %s.', $configFile);
            }

            try {
                // Without rendering it: that could take the dashboard down.
                $this->emails->checkTemplate($config, false);
            } catch (Throwable) {
                $problems[] = sprintf('The email template "%s" fails, so the emails have the default one. Run `bin/console error-alerts:test` on the server to see why.', $config->template);
            }
        } catch (InvalidConfigurationException) {
            // Without the reason, which quotes the file: every editor sees the dashboard.
            $problems[] = sprintf('%s is not valid. Run `bin/console error-alerts:test` on the server to see why.', $configFile);
        }

        $mailerProblem = $this->mailer->problem();
        if ($mailerProblem !== null) {
            $problems[] = $mailerProblem;
        }

        try {
            // Otherwise the reason is known already.
            if ($this->throttle->hasFailed() && $mailerProblem === null) {
                $problems[] = 'The last email could not be sent. Run `bin/console error-alerts:test` on the server to see why.';
            }
        } catch (RuntimeException) {
            $problems[] = 'The number of emails can\'t be limited, so none are sent: the cache directory (var/cache/) is not writable, or a file in it is locked.';
        }

        return $problems;
    }
}
