<?php

declare(strict_types=1);

namespace Tomvondracek\ErrorAlerts\Tests\Delivery;

use DateTimeImmutable;
use Error;
use Exception;
use LogicException;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mime\Email;
use Tomvondracek\ErrorAlerts\Alert\AlertFactory;
use Tomvondracek\ErrorAlerts\Alert\PendingAlerts;
use Tomvondracek\ErrorAlerts\Alert\Scrubber;
use Tomvondracek\ErrorAlerts\AlertsConfigLoader;
use Tomvondracek\ErrorAlerts\Delivery\AlertMailer;
use Tomvondracek\ErrorAlerts\Delivery\AlertSender;
use Tomvondracek\ErrorAlerts\Delivery\SendAlertsSubscriber;
use Tomvondracek\ErrorAlerts\Delivery\Throttle;
use Tomvondracek\ErrorAlerts\Log\AlertHandler;
use Tomvondracek\ErrorAlerts\Tests\PhpErrorLog;
use Tomvondracek\ErrorAlerts\Tests\Settings;
use Twig\Environment;

/**
 * Anyone can cause errors in a site: a few strange requests, each with an error of its own, use up the
 * emails of an hour. The error that matters must not get lost behind them.
 *
 * From the log record to the email, with everything in between.
 */
final class HeldBackErrorsTest extends TestCase
{
    use PhpErrorLog;
    use Settings;

    private const BOLT = 'vendor/bolt/core/src/Utils/Sanitiser.php';

    private string $dir;
    private RecordingMailer $mailer;
    private MockClock $clock;

    /** @var array<string, string> */
    private array $templates = [];

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/error-alerts-held-back-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/config/extensions', recursive: true);
        $this->configure();
        $this->mailer = new RecordingMailer();
        $this->clock = new MockClock();
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->dir);
    }

    public function testTheNextEmailNamesThem(): void
    {
        $this->breakAt(self::BOLT, 1);
        for ($i = 0; $i < 3; ++$i) {
            $this->breakAt('src/Shop/Stock.php', 12);
        }
        $this->breakAt(self::BOLT, 2);

        $this->clock->modify('+1 hour');
        $this->breakAt(self::BOLT, 1);

        self::assertCount(2, $this->mailer->emails);
        $text = $this->text(1);
        self::assertStringContainsString(sprintf(
            "mail server: 4 emails.\n- LogicException in src/Shop/Stock.php:12 (3 times)\n- LogicException in %s:2 (1 time)\n",
            self::BOLT
        ), $text);
        self::assertStringContainsString('LogicException in src/Shop/Stock.php:12 (3 times)', $this->html(1));
        self::assertStringNotContainsString('BUY-NOW', mb_substr($text, (int) mb_strpos($text, 'Held back')), 'no text of a visitor');

        // And only that one.
        $this->clock->modify('+1 hour');
        $this->breakAt(self::BOLT, 1);
        self::assertStringNotContainsString('Stock.php', $this->text(2) . $this->html(2));
    }

    /**
     * Nothing is crossed off the list before somebody got it. That goes for the failed emails, too.
     */
    #[TestWith([new TransportException('Down')])]
    #[TestWith([new Error('Broken')])]
    public function testTheyAreKeptUntilAnEmailWentOut(Exception|Error $failure): void
    {
        $this->configure(10);
        $this->mailer->failure = $failure;
        self::errorLogOf(function (): void {
            $this->breakAt('src/A.php', 1);
            $this->breakAt('src/B.php', 2);
            $this->clock->modify('+10 minutes');
            $this->breakAt('src/C.php', 3);
            $this->clock->modify('+10 minutes');
        });

        $this->mailer->failure = null;
        $this->breakAt('src/D.php', 4);

        self::assertCount(1, $this->mailer->emails);
        foreach (['A.php:1', 'B.php:2', 'C.php:3'] as $place) {
            self::assertStringContainsString(sprintf('- LogicException in src/%s (1 time)', $place), $this->text(0));
        }

        $this->breakAt('src/E.php', 5);
        self::assertStringNotContainsString('A.php', $this->text(1));
    }

    /**
     * Also without the details, so nobody has heard of it.
     */
    public function testAnErrorWhoseEmailWasRefused(): void
    {
        $this->configure(10);
        $this->mailer->refused = 'admin@example.com';
        self::errorLogOf(fn () => $this->breakAt('src/A.php', 1));

        $this->mailer->refused = null;
        $this->breakAt('src/B.php', 2);

        self::assertStringContainsString('- LogicException in src/A.php:1 (1 time)', $this->text(0));
    }

    /**
     * More than the throttle has room for, and each of them more often than the one that matters.
     */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testManyErrorsOfAVisitorDoNotHideTheOneOfTheSite(bool $isFirst): void
    {
        $this->breakAt(self::BOLT, 1);
        if ($isFirst) {
            $this->breakTheSite();
        }
        for ($line = 1000; $line < 1150; ++$line) {
            $this->breakAt(self::BOLT, $line);
            $this->breakAt(self::BOLT, $line);
        }
        if (! $isFirst) {
            $this->breakTheSite();
        }

        $this->clock->modify('+1 hour');
        $this->breakAt(self::BOLT, 1);

        $text = $this->text(1);
        self::assertStringContainsString('- LogicException in src/Shop/Stock.php:12 (1 time)', $text);
        self::assertStringContainsString('- LogicException in vendor/doctrine/dbal/src/Connection.php:5, called in src/Shop/Orders.php:7 (1 time)', $text);
        self::assertMatchesRegularExpression('~^- others \(\d+ times\)$~m', $text, 'and says that there are more');
        self::assertStringContainsString('src/Shop/Stock.php:12 (1 time)', $this->html(1));
        self::assertLessThan(8 * 1024, mb_strlen($text, '8bit'));
    }

    /**
     * An error of Bolt or a library, without code of the site: the one that happens all the time.
     */
    public function testAnErrorThatHappensOftenIsNamed(): void
    {
        $this->breakAt(self::BOLT, 1);
        for ($line = 1000; $line < 1150; ++$line) {
            $this->breakAt(self::BOLT, $line);
            if ($line % 10 === 0) {
                $this->breakAt('vendor/bolt/core/src/Storage/Query.php', 9);
            }
        }

        $this->clock->modify('+1 hour');
        $this->breakAt(self::BOLT, 1);

        self::assertStringContainsString("\n- LogicException in vendor/bolt/core/src/Storage/Query.php:9 (15 times)\n", $this->text(1));
    }

    /**
     * Without a placeholder, every one is another error, with text that a visitor chose.
     */
    public function testLogMessagesThatAreDifferentEveryTime(): void
    {
        $this->breakAt(self::BOLT, 1);
        $this->breakTheSite();
        for ($i = 0; $i < 150; ++$i) {
            $this->log('Nothing found for BUY-NOW ' . $i);
        }

        $this->clock->modify('+1 hour');
        $this->breakAt(self::BOLT, 1);

        $text = $this->text(1);
        self::assertStringContainsString("\n- Log message in shop.CRITICAL (150 times)\n", $text);
        self::assertStringContainsString('- LogicException in src/Shop/Stock.php:12 (1 time)', $text);
        self::assertStringNotContainsString('Nothing found', $text);
    }

    /**
     * A project whose template says something else at the end still gets the list. One that replaces the whole
     * template finds it in the plain text.
     */
    public function testOwnTemplates(): void
    {
        $this->templates = [
            'footer.html.twig' => "{% extends '@bolt-error-alerts/email.html.twig' %}{% block footer %}Call Jane.{% endblock %}",
            'all.html.twig' => '{{ subject }}',
        ];
        foreach (array_keys($this->templates) as $template) {
            (new Filesystem())->remove((array) glob($this->dir . '/error_alerts.*'));
            $this->mailer->emails = [];
            $this->configure(1, $template);
            $this->breakAt(self::BOLT, 1);
            $this->breakTheSite();
            $this->clock->modify('+1 hour');
            $this->breakAt(self::BOLT, 1);

            self::assertStringContainsString('- LogicException in src/Shop/Stock.php:12 (1 time)', $this->text(1));
            if ($template === 'footer.html.twig') {
                self::assertStringContainsString('Call Jane.', $this->html(1));
                self::assertStringContainsString('LogicException in src/Shop/Stock.php:12 (1 time)', $this->html(1));
            } else {
                self::assertStringStartsWith('[Bolt Error', $this->html(1));
            }
        }
    }

    /**
     * One line of the project itself, and a query that failed in a library which the project called.
     */
    private function breakTheSite(): void
    {
        $this->breakAt('src/Shop/Stock.php', 12);
        $this->breakAt('vendor/doctrine/dbal/src/Connection.php', 5, 'src/Shop/Orders.php');
    }

    /**
     * A request with an uncaught exception, thrown there.
     */
    private function breakAt(string $file, int $line, string ...$callers): void
    {
        $exception = new LogicException('Do BUY-NOW');
        $trace = array_map(fn (string $caller): array => [
            'file' => $this->dir . '/' . $caller,
            'line' => 7,
            'function' => 'call',
        ], [...array_values($callers), 'vendor/symfony/http-kernel/HttpKernel.php', 'public/index.php']);
        (new ReflectionProperty(Exception::class, 'file'))->setValue($exception, $this->dir . '/' . $file);
        (new ReflectionProperty(Exception::class, 'line'))->setValue($exception, $line);
        (new ReflectionProperty(Exception::class, 'trace'))->setValue($exception, $trace);

        $this->log('Uncaught PHP Exception', 'request', [
            'exception' => $exception,
        ]);
    }

    /**
     * @param array<string, mixed> $context
     */
    private function log(string $message, string $channel = 'shop', array $context = []): void
    {
        $pending = new PendingAlerts();
        $subscriber = new SendAlertsSubscriber($pending, fn (): AlertSender => new AlertSender(
            $pending,
            new AlertsConfigLoader($this->dir),
            new Throttle($this->dir, $this->clock),
            new AlertMailer(fn (): RecordingMailer => $this->mailer, self::emails(twig: fn (): Environment => self::twig($this->templates)), $this->clock)
        ));
        (new AlertHandler($pending, fn (): AlertFactory => new AlertFactory(new RequestStack(), self::settings(), new Scrubber(), $this->dir), $subscriber))
            ->handle(new LogRecord(new DateTimeImmutable(), $channel, Level::Critical, $message, $context));
        $subscriber->send();
    }

    private function configure(int $maxPerHour = 1, string $template = ''): void
    {
        file_put_contents(
            $this->dir . '/config/extensions/' . AlertsConfigLoader::CONFIG_BASENAME . '.yaml',
            sprintf("to: admin@example.com\nfrom: site@example.com\nmax_per_hour: %d\ntemplate: '%s'\n", $maxPerHour, $template)
        );
    }

    private function text(int $email): string
    {
        return (string) $this->email($email)
            ->getTextBody();
    }

    /**
     * As a reader sees it.
     */
    private function html(int $email): string
    {
        return html_entity_decode(strip_tags((string) $this->email($email)->getHtmlBody()));
    }

    private function email(int $number): Email
    {
        return $this->mailer->emails[$number] ?? throw new RuntimeException('There is no such email.');
    }
}
