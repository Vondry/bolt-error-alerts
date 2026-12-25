<?php

declare(strict_types=1);

namespace Tomvondracek\ErrorAlerts\Tests\Command;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Mailer\Exception\TransportException;
use Tomvondracek\ErrorAlerts\Alert\Scrubber;
use Tomvondracek\ErrorAlerts\AlertsConfigLoader;
use Tomvondracek\ErrorAlerts\Command\TestCommand;
use Tomvondracek\ErrorAlerts\Delivery\Admission;
use Tomvondracek\ErrorAlerts\Delivery\AlertMailer;
use Tomvondracek\ErrorAlerts\Delivery\Throttle;
use Tomvondracek\ErrorAlerts\Setup\SetupStatus;
use Tomvondracek\ErrorAlerts\Tests\Delivery\RecordingMailer;
use Tomvondracek\ErrorAlerts\Tests\PhpErrorLog;
use Tomvondracek\ErrorAlerts\Tests\Settings;

/**
 * The rest is in ErrorAlertsInBoltTest.
 */
final class TestCommandTest extends TestCase
{
    use PhpErrorLog;
    use Settings;

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/error-alerts-command-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->dir);
    }

    #[TestWith(['', 'dev', 'Errors are sent only in the prod environment, this is dev.'])]
    #[TestWith(["enabled: false\n", 'prod', '`enabled` is false: errors are not sent.'])]
    public function testSaysWhyErrorsAreNotSentAlthoughTheTestIs(string $config, string $environment, string $note): void
    {
        $mailer = new RecordingMailer();
        $tester = $this->execute($config . "to: [a@example.com, b@example.com]\nfrom: site@example.com\n", $environment, $mailer);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertCount(2, $mailer->emails);
        self::assertStringContainsString('Sent to a@example.com, b@example.com.', $tester->getDisplay(true));
        self::assertStringContainsString($note, $tester->getDisplay(true));
    }

    public function testNamesARefusedRecipient(): void
    {
        $mailer = new RecordingMailer();
        $mailer->refused = 'gone@example.com';
        $tester = $this->execute("to: [a@example.com, gone@example.com]\nfrom: site@example.com\n", 'prod', $mailer);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('Sent to a@example.com. Check', $tester->getDisplay(true));
        self::assertStringContainsString('Not sent to gone@example.com: 550 no such user, password=***', $tester->getDisplay(true));
    }

    public function testShowsTheErrorWithoutSecretsAndClearsTheNoticeAfterwards(): void
    {
        $tester = $this->execute("to: a@example.com\nfrom: site@example.com\n", 'prod', new RecordingMailer(new TransportException('Failed: password=hunter2')));
        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('Failed: password=***', $tester->getDisplay(true));

        $throttle = new Throttle($this->dir, new MockClock());
        $throttle->failed(new Admission());
        self::assertTrue($throttle->hasFailed());
        $this->execute("to: a@example.com\nfrom: site@example.com\n", 'prod', new RecordingMailer());
        self::assertFalse($throttle->hasFailed());
    }

    public function testShowsWhatIsWrongWithTheTemplate(): void
    {
        $mailer = new RecordingMailer();
        $tester = null;
        $log = self::errorLogOf(function () use (&$tester, $mailer): void {
            $tester = $this->execute("to: a@example.com\nfrom: site@example.com\ntemplate: missing.html.twig\n", 'prod', $mailer);
        });

        self::assertInstanceOf(CommandTester::class, $tester);
        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertCount(1, $mailer->emails);
        self::assertStringContainsString('The template "missing.html.twig" fails, so the email has', $tester->getDisplay(true));
        self::assertStringContainsString('"missing.html.twig" is not defined', $tester->getDisplay(true));
        self::assertStringContainsString('could not use the email template "missing.html.twig"', $log);
    }

    public function testInvalidConfig(): void
    {
        $mailer = new RecordingMailer();
        $tester = $this->execute("to: admin\n", 'prod', $mailer);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertSame([], $mailer->emails);
        self::assertStringContainsString("'admin' given", $tester->getDisplay(true));
    }

    private function execute(string $config, string $environment, RecordingMailer $mailer): CommandTester
    {
        (new Filesystem())->dumpFile($this->dir . '/config/extensions/' . AlertsConfigLoader::CONFIG_BASENAME . '.yaml', $config);
        $loader = new AlertsConfigLoader($this->dir);
        $settings = self::settings();
        $throttle = new Throttle($this->dir, new MockClock());
        $emails = self::emails($settings);
        $alertMailer = new AlertMailer(static fn (): RecordingMailer => $mailer, $emails, new MockClock());
        $tester = new CommandTester(new TestCommand(
            new SetupStatus($loader, $settings, $throttle, $alertMailer, $emails, $this->dir),
            $loader,
            $alertMailer,
            $emails,
            $throttle,
            new Scrubber(),
            $environment
        ));
        $tester->execute([]);

        return $tester;
    }
}
