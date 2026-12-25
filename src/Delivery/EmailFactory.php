<?php

declare(strict_types=1);

namespace Tomvondracek\ErrorAlerts\Delivery;

use Closure;
use DateTimeImmutable;
use RuntimeException;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Symfony\Component\Mime\Email;
use Throwable;
use Tomvondracek\ErrorAlerts\Alert\Alert;
use Tomvondracek\ErrorAlerts\AlertsConfig;
use Tomvondracek\ErrorAlerts\AlertsConfigLoader;
use Tomvondracek\ErrorAlerts\BoltSettings;
use Tomvondracek\ErrorAlerts\Exception\InvalidConfigurationException;
use Tomvondracek\ErrorAlerts\Log\ErrorLog;
use Twig\Environment;

/**
 * Writes the email: as plain text, and as HTML with a Twig template that a project can replace. Twig and the
 * template are part of the site that is broken right now, so the email goes without HTML if they fail.
 */
final readonly class EmailFactory
{
    public const TEMPLATE = '@bolt-error-alerts/email.html.twig';
    private const SUBJECT_LENGTH = 200;
    private const SEPARATOR = "\n\n----------------------------------------\n\n";

    /**
     * @param Closure(): mixed $twig a closure: with a mistake in config/bolt/, Twig can't be created either
     */
    public function __construct(
        private BoltSettings $settings,
        #[AutowireServiceClosure('twig')]
        private Closure $twig,
    ) {
    }

    /**
     * Without a recipient.
     *
     * @param non-empty-array<string, Alert> $alerts by fingerprint
     *
     * @throws InvalidConfigurationException without a sender
     */
    public function create(AlertsConfig $config, array $alerts, Admission $admission, bool $withDetails = true): Email
    {
        $sender = $config->from ?? $this->settings->sender();
        if ($sender === null) {
            throw new InvalidConfigurationException(sprintf(
                'Error Alerts has no sender: set `from` in config/extensions/%s.yaml, or `reset_password_settings/mail_from` in config/bolt/config.yaml.',
                AlertsConfigLoader::CONFIG_BASENAME
            ));
        }

        $context = $this->context($config, $alerts, $admission, $withDetails);
        $email = (new Email())
            ->from($sender)
            ->subject($context['subject'])
            ->priority(Email::PRIORITY_HIGH)
            ->text(self::text($context));
        // No out-of-office replies (RFC 3834).
        $email->getHeaders()
            ->addTextHeader('Auto-Submitted', 'auto-generated');

        foreach (array_unique([$config->template ?? self::TEMPLATE, self::TEMPLATE]) as $template) {
            try {
                return $email->html($this->render($template, $context));
            } catch (Throwable $exception) {
                ErrorLog::write(sprintf('could not use the email template "%s"', $template), $exception);
            }
        }

        return $email;
    }

    /**
     * Tries the template of the project.
     *
     * @throws Throwable what is wrong with it
     */
    public function checkTemplate(AlertsConfig $config): void
    {
        if ($config->template !== null) {
            $this->render($config->template, $this->context($config, [
                'example' => Alert::example(),
            ], new Admission(), true));
        }
    }

    /**
     * The variables of the template.
     *
     * @param non-empty-array<string, Alert> $alerts
     *
     * @return array{name: string, host: string|null, subject: string, alerts: non-empty-list<Alert>, withDetails: bool, heldBack: int, nextEmailAt: DateTimeImmutable|null, repeatAfter: int, configFile: string}
     */
    private function context(AlertsConfig $config, array $alerts, Admission $admission, bool $withDetails): array
    {
        $shown = [];
        foreach ($alerts as $fingerprint => $alert) {
            $alert->heldBack = $admission->due[$fingerprint] ?? 0;
            $shown[] = $withDetails ? $alert : $alert->withoutDetails();
        }

        $name = $this->settings->name();
        $host = $this->settings->host();
        $more = count($shown) - 1;
        $subject = strtr($config->subject, [
            '{name}' => $name,
            '{host}' => $host ?? $name,
            '{title}' => $shown[0]->title . ($more > 0 ? sprintf(' (+%d more)', $more) : ''),
        ]);

        return [
            'name' => $name,
            'host' => $host,
            'subject' => mb_strimwidth($subject, 0, self::SUBJECT_LENGTH, '…'),
            'alerts' => $shown,
            'withDetails' => $withDetails,
            'heldBack' => $admission->heldBack,
            'nextEmailAt' => $admission->limitedTo === null ? null : (new DateTimeImmutable())->setTimestamp($admission->limitedTo),
            'repeatAfter' => $config->repeatAfter,
            'configFile' => 'config/extensions/' . AlertsConfigLoader::CONFIG_BASENAME . '.yaml',
        ];
    }

    /**
     * @param array<string, mixed> $context
     */
    private function render(string $template, array $context): string
    {
        $twig = ($this->twig)();
        if (! $twig instanceof Environment) {
            throw new RuntimeException('Twig is not available');
        }

        return $twig->render($template, $context);
    }

    /**
     * @param array{name: string, host: string|null, alerts: non-empty-list<Alert>, withDetails: bool, heldBack: int, nextEmailAt: DateTimeImmutable|null, repeatAfter: int, configFile: string, ...} $context
     */
    private static function text(array $context): string
    {
        $footer = [];
        if (! $context['withDetails']) {
            $footer[] = 'The mail server refused the email with the details.';
        }
        if ($context['nextEmailAt'] !== null) {
            $footer[] = sprintf('This is the last email until %s, whatever happens (max_per_hour).', $context['nextEmailAt']->format('H:i T'));
        }
        if ($context['heldBack'] > 0) {
            $footer[] = sprintf('Held back since the last email, by the limits or a failure of the mail server: %s.', self::plural($context['heldBack'], 'email'));
        }
        $footer[] = sprintf('The full errors are in var/log/ on the server. The same error is not sent again for %s.', self::plural($context['repeatAfter'], 'minute'));
        $footer[] = sprintf('Sent by bolt-error-alerts, configured in %s.', $context['configFile']);

        return implode(self::SEPARATOR, [
            sprintf('An error on %s needs attention.', $context['name'] . (in_array($context['host'], [null, $context['name']], true) ? '' : ' (' . $context['host'] . ')')),
            ...array_map(static fn (Alert $alert): string => $alert->toText(), $context['alerts']),
            implode("\n", $footer),
        ]) . "\n";
    }

    private static function plural(int $number, string $unit): string
    {
        return sprintf('%d %s%s', $number, $unit, $number === 1 ? '' : 's');
    }
}
