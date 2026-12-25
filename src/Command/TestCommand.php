<?php

declare(strict_types=1);

namespace Tomvondracek\ErrorAlerts\Command;

use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mime\Address;
use Throwable;
use Tomvondracek\ErrorAlerts\Alert\Alert;
use Tomvondracek\ErrorAlerts\Alert\Scrubber;
use Tomvondracek\ErrorAlerts\AlertsConfigLoader;
use Tomvondracek\ErrorAlerts\Delivery\Admission;
use Tomvondracek\ErrorAlerts\Delivery\AlertMailer;
use Tomvondracek\ErrorAlerts\Delivery\EmailFactory;
use Tomvondracek\ErrorAlerts\Delivery\Throttle;
use Tomvondracek\ErrorAlerts\Setup\SetupStatus;

/**
 * Sends a test email right away, in every environment and past the throttle, and shows the error of
 * the mail server when that fails. A real alert can only write it to the PHP error log.
 */
#[AsCommand(name: 'error-alerts:test', description: 'Send a test email with Error Alerts and show what is wrong with its setup.')]
final class TestCommand extends Command
{
    public function __construct(
        private readonly SetupStatus $status,
        private readonly AlertsConfigLoader $configLoader,
        private readonly AlertMailer $mailer,
        private readonly EmailFactory $emails,
        private readonly Throttle $throttle,
        private readonly Scrubber $scrubber,
        #[Autowire(param: 'kernel.environment')]
        private readonly string $environment,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $problems = $this->status->problems();
        if ($problems !== []) {
            $io->warning($problems);
        }

        try {
            $config = $this->configLoader->load();
            if ($config->to === []) {
                $io->error('Nobody gets the alerts: `to` is empty.');

                return Command::FAILURE;
            }

            $failures = $this->mailer->send($config, [
                'example' => Alert::example(),
            ], new Admission());
        } catch (Throwable $exception) {
            $io->error(['The email could not be sent.', $this->scrubber->scrub($exception->getMessage())]);

            return Command::FAILURE;
        }

        try {
            // The notice on the dashboard may go, if this is the user of the web server.
            $this->throttle->succeeded();
        } catch (RuntimeException) {
            // One of the problems above.
        }

        $recipients = array_map(static fn (Address $address): string => $address->getAddress(), $config->to);
        $io->success(sprintf('Sent to %s. Check that it arrived, and not as spam.', implode(', ', array_diff($recipients, array_keys($failures)))));

        foreach ($failures as $recipient => $failure) {
            $io->error(sprintf('Not sent to %s: %s', $recipient, $this->scrubber->scrub($failure->getMessage())));
        }

        try {
            $this->emails->checkTemplate($config);
            $isTemplateFine = true;
        } catch (Throwable $exception) {
            $io->error([sprintf('The template "%s" fails, so the email has the default one.', $config->template), $this->scrubber->scrub($exception->getMessage())]);
            $isTemplateFine = false;
        }

        if (! $config->enabled) {
            $io->note('`enabled` is false: errors are not sent.');
        } elseif ($this->environment !== 'prod') {
            $io->note(sprintf('Errors are sent only in the prod environment, this is %s.', $this->environment));
        }

        return $failures === [] && $isTemplateFine ? Command::SUCCESS : Command::FAILURE;
    }
}
