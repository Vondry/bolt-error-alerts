<?php

declare(strict_types=1);

namespace Tomvondracek\ErrorAlerts\Tests\Delivery;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Mailer\Exception\HttpTransportException;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface as HttpClientException;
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
            'a' => new Alert('a', 'Order CHEAP-PILLS is lost', 'Log message in shop.CRITICAL', 'Order CHEAP-PILLS is lost'),
        ], new Admission());

        self::assertSame([], $failures);
        self::assertCount(2, $mailer->emails);
        self::assertSame('[Bolt Error for Bolt site]: Log message in shop.CRITICAL', $mailer->emails[0]->getSubject());
        $text = (string) $mailer->emails[0]->getTextBody();
        self::assertStringContainsString("\n\nLog message in shop.CRITICAL\n\n", $text);
        self::assertStringContainsString('The mail server refused the email with the details.', $text);
    }

    /**
     * Some spam filters say "try again later", and the servers behind an API have a way of their own.
     */
    #[TestWith([451])]
    #[TestWith([null])]
    public function testDetailsThatAreRefusedForNowAreLeftOutToo(?int $code): void
    {
        $mailer = new RecordingMailer();
        $mailer->forbidden = 'CHEAP-PILLS';
        $mailer->refusal = $code === null ? self::answerOfAnApi(400) : new UnexpectedResponseException('451 spam', $code);

        try {
            $failures = $this->sendPills($mailer);
        } catch (TransportExceptionInterface $exception) {
            self::fail('It was not sent without the details: ' . $exception->getMessage());
        }

        self::assertSame([], $failures);
        self::assertCount(1, $mailer->emails);
        self::assertSame('[Bolt Error for Bolt site]: Log message in shop.CRITICAL', $mailer->emails[0]->getSubject());
        self::assertSame(2, $mailer->attempts);
    }

    /**
     * Every attempt keeps a PHP process busy.
     */
    public function testThereIsOnlyOneMoreAttempt(): void
    {
        foreach ([new UnexpectedResponseException('451 later', 451), self::answerOfAnApi(429)] as $refusal) {
            $mailer = new RecordingMailer();
            $mailer->failure = $refusal;

            try {
                $this->sendPills($mailer);
                self::fail('Nobody got it.');
            } catch (TransportExceptionInterface $exception) {
                self::assertSame($refusal, $exception);
            }

            self::assertSame(2, $mailer->attempts);
        }
    }

    /**
     * Without an answer, or with one that isn't about this email, the next attempt would not go better.
     */
    public function testNoOtherAttemptWithoutAnAnswer(): void
    {
        foreach ([new TransportException('Timeout'), self::answerOfAnApi(null), self::answerOfAnApi(502)] as $failure) {
            $mailer = new RecordingMailer($failure);

            try {
                $this->sendPills($mailer);
                self::fail('Nobody got it.');
            } catch (TransportExceptionInterface) {
            }

            self::assertSame(1, $mailer->attempts, $failure->getMessage());
        }
    }

    /**
     * It took ten seconds to refuse the details.
     */
    public function testNoOtherAttemptWhenTheTimeIsOver(): void
    {
        $mailer = new RecordingMailer(clock: $this->clock);
        $mailer->forbidden = 'CHEAP-PILLS';
        $mailer->seconds = 10;

        try {
            $this->sendPills($mailer);
            self::fail('Nobody got it.');
        } catch (UnexpectedResponseException $exception) {
            self::assertSame(554, $exception->getCode());
        }

        self::assertSame(1, $mailer->attempts);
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

        self::assertSame('5', $mailer->timeout);
        self::assertSame('33', ini_set('default_socket_timeout', $before));
    }

    /**
     * @return array<string, TransportExceptionInterface>
     */
    private function sendPills(RecordingMailer $mailer): array
    {
        return (new AlertMailer(static fn (): RecordingMailer => $mailer, self::emails(), $this->clock))->send(AlertsConfig::fromArray([
            'to' => 'admin@example.com',
            'from' => 'site@example.com',
        ]), [
            'a' => new Alert('a', 'Order CHEAP-PILLS is lost', 'Log message in shop.CRITICAL', 'Order CHEAP-PILLS is lost'),
        ], new Admission());
    }

    /**
     * As from the transports for the APIs of SendGrid, Mailgun and others.
     *
     * @param int|null $status null: it could not be reached
     */
    private static function answerOfAnApi(?int $status): HttpTransportException
    {
        $response = (new MockHttpClient(new MockResponse('{}', $status === null ? [
            'error' => 'Timeout',
        ] : [
            'http_code' => $status,
        ])))->request('POST', 'https://api.example.com/');

        try {
            $response->getStatusCode();
        } catch (HttpClientException $exception) {
            return new HttpTransportException('Could not reach the remote server.', $response, 0, $exception);
        }

        return new HttpTransportException('Unable to send an email', $response);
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
