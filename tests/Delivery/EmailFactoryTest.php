<?php

declare(strict_types=1);

namespace Tomvondracek\ErrorAlerts\Tests\Delivery;

use Closure;
use DateTimeImmutable;
use DOMDocument;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Mime\Email;
use Tomvondracek\ErrorAlerts\Alert\Alert;
use Tomvondracek\ErrorAlerts\Alert\AlertFactory;
use Tomvondracek\ErrorAlerts\Alert\PendingAlerts;
use Tomvondracek\ErrorAlerts\Alert\Scrubber;
use Tomvondracek\ErrorAlerts\AlertsConfig;
use Tomvondracek\ErrorAlerts\Delivery\Admission;
use Tomvondracek\ErrorAlerts\Tests\PhpErrorLog;
use Tomvondracek\ErrorAlerts\Tests\Settings;
use Twig\Environment;
use TypeError;

final class EmailFactoryTest extends TestCase
{
    use PhpErrorLog;
    use Settings;

    #[TestWith([null, '[Bolt Error for My site]: RuntimeException: Broken'])]
    #[TestWith(['{title} on {host}', 'RuntimeException: Broken on example.com'])]
    #[TestWith(['Help!', 'Help!'])]
    public function testSubject(?string $subject, string $expected): void
    {
        self::assertSame($expected, $this->create([
            'subject' => $subject,
        ])->getSubject());
    }

    public function testLongSubjectIsCut(): void
    {
        $subject = (string) $this->create([
            'subject' => str_repeat('long ', 100),
        ])->getSubject();

        self::assertSame(200, mb_strlen($subject));
        self::assertStringEndsWith('…', $subject);
    }

    public function testHtmlHasWhatTheTextHas(): void
    {
        $alert = Alert::example();
        $alert->count = 3;
        $email = $this->create([], [
            'example' => $alert,
            'log' => new Alert('log', 'Logged', 'Logged', 'Order 5 is lost', facts: [
                'Log' => 'shop.CRITICAL',
            ]),
        ], new Admission([
            'example' => 41,
        ], 2, 1_798_200_000));

        $html = self::visibleText($email);
        $text = (string) $email->getTextBody();
        foreach ([
            'App\Example\PaymentException', 'src/Example/Payment.php:42', 'POST /example/order', 'request.CRITICAL',
            'App\Example\TimeoutException', 'No answer after 30 seconds', 'src/Example/Gateway.php:17',
            'App\Example\Payment->charge()', 'src/Example/OrderController.php:31',
            'Order 5 is lost', 'shop.CRITICAL', 'My site', 'example.com',
            'This is the last email until ' . date('H:i T', 1_798_200_000), 'var/log/', '60 minutes',
        ] as $fact) {
            self::assertStringContainsString($fact, $text);
            self::assertStringContainsString($fact, $html);
        }
        self::assertStringContainsString('2 errors need attention', $html);
        self::assertStringContainsString('3× at once · 41× more since the last email', $html);
        self::assertStringContainsString('mail server: 2', $html);
    }

    /**
     * A visitor can choose parts of a message.
     */
    public function testNothingInAnErrorBecomesMarkup(): void
    {
        $attack = '<img src=x onerror=alert(1)>"\'{{ 7*7 }}</td></table><!--';
        $html = (string) $this->create([], [
            'a' => new Alert('a', $attack, $attack, $attack, $attack, $attack, [
                $attack => $attack,
            ], [
                [
                    'class' => $attack,
                    'message' => $attack,
                    'location' => $attack,
                ],
            ], [
                [
                    'call' => $attack,
                    'location' => $attack,
                ],
            ]),
        ])->getHtmlBody();

        self::assertStringNotContainsString('<img', $html);
        self::assertStringNotContainsString('49', str_replace(['494', '249'], '', self::visibleText($this->create([], [
            'a' => new Alert('a', 'a', 'a', '{{ 7*7 }}'),
        ]))));
        self::assertSame(mb_substr_count($html, '<table'), mb_substr_count(str_replace('&lt;/table', '', $html), '</table'));
    }

    /**
     * No tracking, and nothing that an email client blocks or that is missing without a connection.
     */
    public function testLoadsNothingAndHasNoScripts(): void
    {
        $html = (string) $this->create()
            ->getHtmlBody();

        self::assertDoesNotMatchRegularExpression('~<(?:img|script|link|iframe|form|svg|video)\b|url\(|@import|\bsrc=|\bhref=~i', $html);
    }

    /**
     * Gmail removes the whole <style> of some accounts: everything that matters is inline.
     */
    public function testDoesNotDependOnTheStyleElement(): void
    {
        // Nor on the comments, which only Outlook on Windows reads.
        $html = (string) preg_replace('~<!--.*?-->|<style>.*?</style>~s', '', (string) $this->create()->getHtmlBody());

        self::assertStringStartsWith('<!DOCTYPE html>', $html);
        preg_match_all('~<td\b[^>]*>~', $html, $cells);
        self::assertNotSame([], $cells[0]);
        foreach ($cells[0] as $cell) {
            self::assertStringContainsString('style="', $cell);
        }
        self::assertDoesNotMatchRegularExpression('~style="[^"]*\b(?:flex|grid|position|float|calc|var|rem)\b~', $html, 'Outlook on Windows knows none of these');
    }

    /**
     * With as many errors as an email can have, as long as they can be.
     */
    public function testStaysBelowTheSizeThatGmailCutsOff(): void
    {
        $requests = new RequestStack();
        $requests->push(Request::create('https://example.com/' . str_repeat('path/', 100)));
        $factory = new AlertFactory($requests, self::settings(), new Scrubber(), dirname(__DIR__, 2));
        $exception = self::deepException(30);
        for ($i = 0; $i < 6; ++$i) {
            $exception = new RuntimeException(str_repeat('A long message ', 100), 0, $exception);
        }
        $alerts = [];
        for ($i = 0; $i < PendingAlerts::MAX; ++$i) {
            $alert = $factory->create(new LogRecord(new DateTimeImmutable(), 'request', Level::Critical, 'Uncaught', [
                'exception' => $exception,
            ]));
            self::assertInstanceOf(Alert::class, $alert);
            $alerts['a' . $i] = $alert;
        }
        self::assertNotSame([], $alerts);
        $held = [];
        for ($i = 100; $i < 130; ++$i) {
            $held[$i . str_repeat('path/', 31)] = 1_000_000;
        }

        self::assertLessThan(102 * 1024, mb_strlen((string) $this->create([], $alerts, new Admission(heldBack: 5, heldErrors: $held))->getHtmlBody(), '8bit'));
    }

    public function testOwnTemplate(): void
    {
        $email = $this->create([
            'template' => 'own.html.twig',
        ], twig: static fn (): Environment => self::twig([
            'own.html.twig' => '{{ subject }} | {{ name }} | {{ host }} | {{ alerts[0].class }} | {{ repeatAfter }} | {{ heldBack }}',
        ]));

        self::assertSame('[Bolt Error for My site]: RuntimeException: Broken | My site | example.com | RuntimeException | 60 | 0', $email->getHtmlBody());
    }

    public function testOwnTemplateCanChangeAPart(): void
    {
        $html = (string) $this->create([
            'template' => 'own.html.twig',
        ], twig: static fn (): Environment => self::twig([
            'own.html.twig' => "{% extends '@bolt-error-alerts/email.html.twig' %}{% set accent = '#123456' %}{% block header %}Hello{% endblock %}",
        ]))->getHtmlBody();

        self::assertStringContainsString('border-top: 4px solid #123456', $html);
        self::assertStringContainsString('Hello', $html);
        self::assertStringNotContainsString('needs attention', $html);
        self::assertStringContainsString('Broken', $html);
    }

    /**
     * It may be what killed the process.
     */
    public function testOwnTemplateIsNotTriedAgainAfterACrash(): void
    {
        $html = (string) $this->create([
            'template' => 'own.html.twig',
        ], admission: new Admission(isAfterCrash: true), twig: static fn (): Environment => self::twig([
            'own.html.twig' => 'Own',
        ]))->getHtmlBody();

        self::assertStringContainsString('Sent by bolt-error-alerts', $html);
    }

    public function testNamesWhatWasHeldBack(): void
    {
        $email = $this->create(admission: new Admission(heldBack: 3, heldErrors: [
            'LogicException in src/<b>.php:5' => 2,
            'TypeError in vendor/bolt/core/src/A.php:6' => 1,
        ], otherHeldErrors: 7));

        self::assertStringContainsString(
            "mail server: 3 emails.\n- LogicException in src/<b>.php:5 (2 times)\n- TypeError in vendor/bolt/core/src/A.php:6 (1 time)\n- others (7 times)\n",
            (string) $email->getTextBody()
        );
        self::assertStringContainsString(
            'on the server: LogicException in src/<b>.php:5 (2 times) TypeError in vendor/bolt/core/src/A.php:6 (1 time) others (7 times)',
            self::visibleText($email)
        );
        self::assertStringNotContainsString('others', (string) $this->create()->getTextBody() . $this->create()->getHtmlBody());
    }

    public function testSaysHowManyErrorsAreLeftOut(): void
    {
        $email = self::emails()->create(AlertsConfig::fromArray([
            'from' => 'site@example.com',
        ]), [
            'a' => new Alert('a', 'A', 'A', 'A'),
        ], new Admission(), true, 995);

        self::assertStringContainsString('Not shown, but in the log: 995 more errors at the same time.', (string) $email->getTextBody());
        self::assertStringContainsString('Not shown, but in the log: 995 more errors at the same time.', self::visibleText($email));
    }

    #[TestWith(['{{ alerts[0].nope() }}'])]
    #[TestWith(['{% if %}'])]
    public function testABrokenTemplateIsReplaced(string $template): void
    {
        $email = null;
        $log = self::errorLogOf(function () use (&$email, $template): void {
            $email = $this->create([
                'template' => 'own.html.twig',
            ], twig: static fn (): Environment => self::twig([
                'own.html.twig' => $template,
            ]));
        });

        self::assertInstanceOf(Email::class, $email);
        self::assertStringContainsString('Sent by bolt-error-alerts', (string) $email->getHtmlBody());
        self::assertSame(1, mb_substr_count($log, 'could not use the email template "own.html.twig"'));
    }

    /**
     * Twig belongs to the site that is broken.
     */
    public function testWithoutTwigThereIsStillTheText(): void
    {
        foreach ([static fn (): never => throw new TypeError('Broken'), static fn (): null => null] as $twig) {
            $email = null;
            $log = self::errorLogOf(function () use (&$email, $twig): void {
                $email = $this->create([], twig: $twig);
            });

            self::assertInstanceOf(Email::class, $email);
            self::assertNull($email->getHtmlBody());
            self::assertStringContainsString('RuntimeException: Broken', (string) $email->getTextBody());
            self::assertStringContainsString('could not use the email template', $log);
        }
    }

    /**
     * @param array<string, mixed>               $config
     * @param non-empty-array<string, Alert>|null $alerts
     * @param (Closure(): mixed)|null           $twig
     */
    private function create(array $config = [], ?array $alerts = null, Admission $admission = new Admission(), ?Closure $twig = null): Email
    {
        return self::emails(self::settings([
            'canonical' => 'https://example.com',
            'sitename' => 'My site',
        ]), $twig)->create(AlertsConfig::fromArray($config + [
            'from' => 'site@example.com',
        ]), $alerts ?? [
            'a' => new Alert('a', 'RuntimeException: Broken', 'RuntimeException in src/A.php:5', 'Broken', 'RuntimeException', 'src/A.php:5'),
        ], $admission);
    }

    /**
     * As a reader sees it, on one line.
     */
    private static function visibleText(Email $email): string
    {
        $document = new DOMDocument();
        self::assertTrue($document->loadHTML((string) preg_replace('~<style>.*?</style>~s', '', (string) $email->getHtmlBody()), LIBXML_NOERROR));

        return (string) preg_replace('~\s+~u', ' ', (string) $document->documentElement?->textContent);
    }

    private static function deepException(int $depth): RuntimeException
    {
        return $depth === 0 ? new RuntimeException('Deep') : self::deepException($depth - 1);
    }
}
