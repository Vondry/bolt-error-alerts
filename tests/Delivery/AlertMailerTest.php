<?php

declare(strict_types=1);

namespace Tomvondracek\ErrorAlerts\Tests\Delivery;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Tomvondracek\ErrorAlerts\Alert\Alert;
use Tomvondracek\ErrorAlerts\AlertsConfig;
use Tomvondracek\ErrorAlerts\Delivery\Admission;
use Tomvondracek\ErrorAlerts\Delivery\AlertMailer;
use Tomvondracek\ErrorAlerts\Exception\InvalidConfigurationException;
use Tomvondracek\ErrorAlerts\Tests\Settings;

final class AlertMailerTest extends TestCase
{
    use Settings;

    private MockClock $clock;

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-12-25 10:00:00');
    }

    public function testOneError(): void
    {
        $email = $this->send([
            'a' => new Alert('a', 'RuntimeException in src/A.php:5', 'RuntimeException in src/A.php:5', "RuntimeException: <b>A</b>\n  in src/A.php:5"),
        ], new Admission([
            'a' => 0,
        ]));

        self::assertEquals([new Address('site@example.com')], $email->getFrom());
        self::assertEquals([new Address('admin@example.com')], $email->getTo());
        self::assertSame('[Bolt Error for example.com]: RuntimeException in src/A.php:5', $email->getSubject());
        self::assertSame('auto-generated', $email->getHeaders()->get('Auto-Submitted')?->getBodyAsString());
        self::assertSame(Email::PRIORITY_HIGH, $email->getPriority());
        self::assertStringContainsString('RuntimeException: &lt;b&gt;A&lt;', (string) $email->getHtmlBody());
        self::assertSame(<<<'TEXT'
            An error on example.com needs attention.

            ----------------------------------------

            RuntimeException: <b>A</b>
              in src/A.php:5

            ----------------------------------------

            The full errors are in var/log/ on the server. The same error is not sent again for 60 minutes.
            Sent by bolt-error-alerts, configured in config/extensions/tomvondracek-erroralerts.yaml.

            TEXT
            , $email->getTextBody());
    }

    public function testManyErrors(): void
    {
        $often = new Alert('a', 'A', 'A', 'Details of A');
        $often->count = 3;

        $email = $this->send([
            'a' => $often,
            'b' => new Alert('b', 'B', 'B', 'Details of B'),
            'c' => new Alert('c', 'C', 'C', 'Details of C'),
        ], new Admission([
            'a' => 41,
            'b' => 1,
            'c' => 0,
        ], 2), 1);

        self::assertSame('[Bolt Error for example.com]: A (+2 more)', $email->getSubject());
        $text = $email->getTextBody();
        self::assertIsString($text);
        self::assertStringContainsString("Details of A\n\nHappened 3 times at once.\nHappened 41 times more since the last email about it.\n\n---", $text);
        self::assertStringContainsString("Details of B\n\nHappened 1 time more since the last email about it.\n\n---", $text);
        self::assertStringContainsString("Details of C\n\n---", $text);
        self::assertStringContainsString('Held back since the last email, by the limits or a failure of the mail server: 2 emails.', $text);
        self::assertStringContainsString('not sent again for 1 minute.', $text);
    }

    public function testEveryRecipientGetsAnEmail(): void
    {
        $mailer = new RecordingMailer();

        self::assertSame([], $this->sendToMany($mailer));
        self::assertEquals([
            [new Address('admin@example.com')],
            [new Address('support@example.com', 'Agency')],
            [new Address('boss@example.com')],
        ], array_map(static fn (Email $email): array => $email->getTo(), $mailer->emails));
        self::assertCount(1, array_unique(array_map(static fn (Email $email): ?string => $email->getSubject(), $mailer->emails)));
    }

    public function testARefusedRecipientDoesNotKeepItFromTheOthers(): void
    {
        $mailer = new RecordingMailer();
        $mailer->refused = 'support@example.com';

        self::assertSame(['support@example.com'], array_keys($this->sendToMany($mailer)));
        self::assertCount(2, $mailer->emails);
    }

    /**
     * What a visitor wrote may be in the error, and be what a spam filter refuses.
     */
    public function testRefusedDetailsAreLeftOut(): void
    {
        $mailer = new RecordingMailer();
        $mailer->forbidden = 'CHEAP-PILLS';

        $failures = (new AlertMailer(static fn (): RecordingMailer => $mailer, self::emails(), $this->clock))->send(AlertsConfig::fromArray([
            'to' => ['admin@example.com', 'boss@example.com'],
            'from' => 'site@example.com',
        ]), [
            'a' => new Alert('a', 'Order CHEAP-PILLS is lost', 'shop.CRITICAL: Order {order} is lost', 'Order CHEAP-PILLS is lost'),
        ], new Admission());

        self::assertSame([], $failures);
        self::assertCount(2, $mailer->emails);
        self::assertSame('[Bolt Error for Bolt site]: shop.CRITICAL: Order {order} is lost', $mailer->emails[0]->getSubject());
        $text = (string) $mailer->emails[0]->getTextBody();
        self::assertStringContainsString("\n\nshop.CRITICAL: Order {order} is lost\n\n", $text);
        self::assertStringContainsString('The mail server refused the email with the details.', $text);
    }

    /**
     * It keeps a PHP process busy.
     */
    public function testASlowMailServerGetsNoFurtherEmails(): void
    {
        $mailer = new RecordingMailer(clock: $this->clock);
        $mailer->seconds = 6;

        $failures = $this->sendToMany($mailer);

        self::assertCount(2, $mailer->emails);
        self::assertSame(['boss@example.com'], array_keys($failures));
        self::assertStringContainsString('too slow', $failures['boss@example.com']->getMessage());
    }

    public function testSaysWhenItIsTheLastOneForNow(): void
    {
        $email = $this->send([
            'a' => new Alert('a', 'A', 'A', 'A'),
        ], new Admission([
            'a' => 0,
        ], 0, 1_798_200_000));

        self::assertStringContainsString('This is the last email until ' . date('H:i T', 1_798_200_000), (string) $email->getTextBody());
    }

    public function testFailsWhenNobodyGetsIt(): void
    {
        $this->expectExceptionObject(new TransportException('Down'));

        $this->sendToMany(new RecordingMailer(new TransportException('Down')));
    }

    public function testSenderOfBoltIsTheDefault(): void
    {
        $mailer = new RecordingMailer();
        (new AlertMailer(static fn (): RecordingMailer => $mailer, self::emails(self::settings([
            'reset_password_settings/mail_from' => 'no-reply@example.com',
        ])), $this->clock))->send(AlertsConfig::fromArray([
            'to' => 'admin@example.com',
        ]), [
            'a' => new Alert('a', 'A', 'A', 'A'),
        ], new Admission());

        self::assertEquals([new Address('no-reply@example.com')], $mailer->emails[0]->getFrom());
    }

    public function testNoSender(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('has no sender: set `from` in config/extensions/tomvondracek-erroralerts.yaml');

        (new AlertMailer(static fn (): RecordingMailer => new RecordingMailer(), self::emails(), $this->clock))->send(AlertsConfig::fromArray([
            'to' => 'admin@example.com',
        ]), [
            'a' => new Alert('a', 'A', 'A', 'A'),
        ], new Admission());
    }

    /**
     * A mail server on the same machine is a normal setup, and so is any other DSN.
     */
    public function testNoProblemWithAMailer(): void
    {
        foreach ([null, 'smtp://localhost:2525', 'smtp://mail.example.com'] as $dsn) {
            self::assertNull((new AlertMailer(static fn (): RecordingMailer => new RecordingMailer(), self::emails(), new MockClock(), $dsn))->problem());
        }
    }

    public function testWaitsLessForTheMailServerThanPhp(): void
    {
        $before = (string) ini_set('default_socket_timeout', '33');
        $mailer = new RecordingMailer(new TransportException('Down'));

        try {
            $this->send([
                'a' => new Alert('a', 'A', 'A', 'A'),
            ], new Admission(), mailer: $mailer);
            self::fail('The failure is for the caller.');
        } catch (TransportException) {
        }

        self::assertSame('10', $mailer->timeout);
        self::assertSame('33', ini_set('default_socket_timeout', $before));
    }

    /**
     * @return array<string, TransportExceptionInterface>
     */
    private function sendToMany(RecordingMailer $mailer): array
    {
        return (new AlertMailer(static fn (): RecordingMailer => $mailer, self::emails(), $this->clock))->send(AlertsConfig::fromArray([
            'to' => ['admin@example.com', 'Agency <support@example.com>', 'boss@example.com'],
            'from' => 'site@example.com',
        ]), [
            'a' => new Alert('a', 'A', 'A', 'A'),
        ], new Admission());
    }

    /**
     * @param non-empty-array<string, Alert> $alerts
     */
    private function send(array $alerts, Admission $admission, int $repeatAfter = 60, RecordingMailer $mailer = new RecordingMailer()): Email
    {
        (new AlertMailer(static fn (): RecordingMailer => $mailer, self::emails(self::settings([
            'canonical' => 'https://example.com',
        ])), $this->clock))->send(AlertsConfig::fromArray([
            'to' => 'admin@example.com',
            'from' => 'site@example.com',
            'repeat_after' => $repeatAfter,
        ]), $alerts, $admission);
        self::assertCount(1, $mailer->emails);

        return $mailer->emails[0];
    }
}
