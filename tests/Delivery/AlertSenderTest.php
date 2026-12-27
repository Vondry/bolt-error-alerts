<?php

declare(strict_types=1);

namespace Tomvondracek\ErrorAlerts\Tests\Delivery;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Symfony\Component\Mime\Email;
use Tomvondracek\ErrorAlerts\Alert\Alert;
use Tomvondracek\ErrorAlerts\Alert\PendingAlerts;
use Tomvondracek\ErrorAlerts\AlertsConfigLoader;
use Tomvondracek\ErrorAlerts\Delivery\AlertMailer;
use Tomvondracek\ErrorAlerts\Delivery\AlertSender;
use Tomvondracek\ErrorAlerts\Delivery\SendAlertsSubscriber;
use Tomvondracek\ErrorAlerts\Delivery\Throttle;
use Tomvondracek\ErrorAlerts\Tests\PhpErrorLog;
use Tomvondracek\ErrorAlerts\Tests\Settings;
use TypeError;

final class AlertSenderTest extends TestCase
{
    use PhpErrorLog;
    use Settings;

    private string $dir;
    private PendingAlerts $pending;
    private RecordingMailer $mailer;
    private MockClock $clock;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/error-alerts-sender-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/config/extensions', recursive: true);
        $this->configure("to: admin@example.com\nfrom: site@example.com\n");
        $this->pending = new PendingAlerts();
        $this->mailer = new RecordingMailer();
        $this->clock = new MockClock();
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->dir);
    }

    public function testSendsWhatIsDueInOneEmail(): void
    {
        $this->pending->add(new Alert('a', 'A', 'A', 'Details of A'));
        $this->pending->add(new Alert('b', 'B', 'B', 'Details of B'));
        $this->flush();

        $this->pending->add(new Alert('a', 'A', 'A', 'Details of A'));
        $this->pending->add(new Alert('c', 'C', 'C', 'Details of C'));
        $this->flush();

        $this->pending->add(new Alert('a', 'A', 'A', 'Details of A'));
        $this->flush();
        $this->flush();

        self::assertSame(['[Bolt Error for Bolt site]: A (+1 more)', '[Bolt Error for Bolt site]: C'], $this->subjects());
        self::assertStringNotContainsString('Details of A', $this->mailer->emails[1]->toString());
    }

    #[TestWith(["enabled: false\nto: admin@example.com\nfrom: site@example.com\n"])]
    #[TestWith(["from: site@example.com\n"])]
    public function testSendsNothingWhenItIsOffOrNobodyIsToGetIt(string $config): void
    {
        $this->configure($config);
        $this->pending->add(new Alert('a', 'A', 'A', ''));

        self::assertSame('', self::errorLogOf($this->flush(...)));
        self::assertSame([], $this->mailer->emails);
        self::assertTrue($this->pending->isEmpty());
    }

    public function testAFailureIsLoggedWithoutSecretsAndTriedAgainLater(): void
    {
        $this->mailer->failure = new TransportException('Failed: smtp://user:hunter2@mail.example.com');
        $this->pending->add(new Alert('a', 'A', 'A', ''));
        self::assertStringContainsString(
            'Error Alerts could not send an email: ' . TransportException::class . ': Failed: smtp://***@mail.example.com',
            self::errorLogOf($this->flush(...))
        );

        $this->pending->add(new Alert('a', 'A', 'A', ''));
        self::assertSame('', self::errorLogOf($this->flush(...)), 'no attempt during the pause');

        $this->mailer->failure = null;
        $this->clock->modify('+11 minutes');
        $this->pending->add(new Alert('a', 'A', 'A', ''));
        $this->flush();

        self::assertSame(['[Bolt Error for Bolt site]: A'], $this->subjects());
    }

    /**
     * The others got it, so the same error is not sent again.
     */
    public function testARefusedRecipientIsLogged(): void
    {
        $this->configure("to: [gone@example.com, admin@example.com]\nfrom: site@example.com\n");
        $this->mailer->refused = 'gone@example.com';

        $this->pending->add(new Alert('a', 'A', 'A', ''));
        self::assertStringEndsWith(
            'Error Alerts could not send an email to gone@example.com: ' . UnexpectedResponseException::class . ": 550 no such user, password=***\n",
            self::errorLogOf($this->flush(...))
        );
        $this->pending->add(new Alert('a', 'A', 'A', ''));
        self::assertSame('', self::errorLogOf($this->flush(...)));

        self::assertCount(1, $this->mailer->emails);
    }

    /**
     * Only this email is refused, so the next error must not wait.
     */
    public function testARefusedEmailDoesNotStopTheOthers(): void
    {
        $this->mailer->refused = 'admin@example.com';
        $this->pending->add(new Alert('a', 'A', 'A', ''));
        self::assertStringContainsString('550 no such user', self::errorLogOf($this->flush(...)));

        $this->mailer->refused = null;
        $this->pending->add(new Alert('a', 'A', 'A', ''));
        $this->pending->add(new Alert('b', 'B', 'B', ''));
        $this->flush();

        self::assertSame(['[Bolt Error for Bolt site]: B'], $this->subjects());
    }

    /**
     * A visitor could repeat a text that the spam filter wants later, and stop all emails with it.
     */
    public function testDetailsThatAreRefusedForNowDoNotStopTheOthers(): void
    {
        $this->mailer->forbidden = 'CHEAP-PILLS';
        $this->mailer->refusal = new UnexpectedResponseException('451 try again later', 451);

        $this->pending->add(new Alert('a', 'CHEAP-PILLS', 'A', 'CHEAP-PILLS'));
        $this->flush();
        $this->pending->add(new Alert('b', 'B', 'B', ''));
        $this->flush();

        self::assertSame(['[Bolt Error for Bolt site]: A', '[Bolt Error for Bolt site]: B'], $this->subjects());
    }

    /**
     * Also errors of PHP, which are no Exception.
     */
    public function testAnyFailureEndsHere(): void
    {
        $this->mailer->failure = new TypeError('Broken transport');
        $this->pending->add(new Alert('a', 'A', 'A', ''));
        self::assertStringContainsString('TypeError: Broken transport', self::errorLogOf($this->flush(...)));

        $this->mailer->failure = null;
        $this->clock->modify('+11 minutes');
        $this->pending->add(new Alert('a', 'A', 'A', ''));
        $this->flush();
        self::assertCount(1, $this->mailer->emails, 'it is due again');
    }

    public function testAMistakeInTheConfigIsLogged(): void
    {
        $this->configure("too: admin@example.com\n");
        $this->pending->add(new Alert('a', 'A', 'A', ''));

        self::assertStringContainsString('Unknown Error Alerts config key(s) "too"', self::errorLogOf($this->flush(...)));
    }

    /**
     * An error like any other. The email must not run into the limit again.
     */
    public function testHasTimeAfterATimeout(): void
    {
        $before = (string) ini_get('max_execution_time');
        ini_set('max_execution_time', '5');

        try {
            $this->pending->add(new Alert('a', 'A', 'A', ''));
            $this->flush();

            self::assertSame('30', $this->mailer->timeLimit);
            self::assertSame('5', ini_get('max_execution_time'));
        } finally {
            ini_set('max_execution_time', $before);
        }
    }

    public function testLeavesAProcessWithoutATimeLimitAlone(): void
    {
        self::assertSame('0', ini_get('max_execution_time'));

        $this->pending->add(new Alert('a', 'A', 'A', ''));
        $this->flush();

        self::assertSame('30', $this->mailer->timeLimit, 'a template may never end');
        self::assertSame('0', ini_get('max_execution_time'));
    }

    private function configure(string $yaml): void
    {
        file_put_contents($this->dir . '/config/extensions/' . AlertsConfigLoader::CONFIG_BASENAME . '.yaml', $yaml);
    }

    private function flush(): void
    {
        (new SendAlertsSubscriber($this->pending, fn (): AlertSender => new AlertSender(
            $this->pending,
            new AlertsConfigLoader($this->dir),
            new Throttle($this->dir, $this->clock),
            new AlertMailer(fn (): RecordingMailer => $this->mailer, self::emails(), $this->clock)
        )))->send();
    }

    /**
     * @return list<string|null>
     */
    private function subjects(): array
    {
        return array_map(static fn (Email $email): ?string => $email->getSubject(), $this->mailer->emails);
    }
}
