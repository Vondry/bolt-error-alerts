<?php

declare(strict_types=1);

namespace Tomvondracek\ErrorAlerts\Tests\Docker;

use App\Payment\Gateway;
use App\Payment\GatewayException;
use PHPUnit\Framework\TestCase;

/**
 * A Bolt website in production breaks, and the people who look after it find an email in their inbox.
 *
 * Everything is real: the website was set up with Composer and `extensions:configure`, runs on nginx and
 * PHP-FPM and logs in to a mail server, from which this test gets the emails over IMAP. See compose.yaml.
 */
final class EmailInDockerTest extends TestCase
{
    private const ERROR_PAGE = '500 :: Internal Server Error';

    private Mailbox $admin;
    private Mailbox $agency;

    protected function setUp(): void
    {
        $this->admin = new Mailbox('admin', 'admin-login');
        $this->agency = new Mailbox('agency', 'agency-login');

        $this->startOver();
        [$code, $output] = Compose::onTheWebsite('sh', '-c', ': > var/log/prod.log');
        self::assertSame(0, $code, $output);
    }

    public function testAnErrorArrivesInTheInboxOfEveryone(): void
    {
        [$status, $page] = $this->visit('/shop/order?utm=campaign', [
            'email' => 'jan.novak@example.com',
            'card' => '4111111111111111',
        ]);

        self::assertSame(500, $status);
        self::assertStringContainsString(self::ERROR_PAGE, $page);

        foreach ([
            'admin@example.com' => $this->admin,
            'Agency <agency@example.com>' => $this->agency,
        ] as $recipient => $mailbox) {
            $emails = $mailbox->waitFor(1);
            self::assertCount(1, $emails);
            $email = $emails[0];

            self::assertSame(
                '[Bolt Error for Docker shop]: GatewayException: Payment of ***@*** failed: https://api.example.com/charge?*** answered 502, password=***',
                $email->header('Subject')
            );
            self::assertSame('Website <website@example.com>', $email->header('From'));
            self::assertSame($recipient, $email->header('To'));
            self::assertSame('auto-generated', $email->header('Auto-Submitted'));

            self::assertStringStartsWith("An error on Docker shop (shop.example.com) needs attention.\n", $email->text);
            self::assertMatchesRegularExpression(
                <<<'REGEX'
                    ~^App\\Payment\\GatewayException: Payment of \*\*\*@\*\*\* failed: .*
                      in src/Payment/Gateway\.php:\d+

                    Time:    \d{4}-\d\d-\d\d \d\d:\d\d:\d\d \w+
                    Log:     request\.CRITICAL
                    Request: POST /shop/order
                    Route:   shop_order
                    Status:  500

                    Caused by RuntimeException: Connection timed out
                      in src/Payment/Gateway\.php:\d+

                    Stack trace:
                    #0 src/Controller/ShopController\.php:\d+ App\\Payment\\Gateway->charge\(\)$~m
                    REGEX
                ,
                $email->text
            );

            $html = (string) preg_replace('~\s+~', ' ', html_entity_decode(strip_tags($email->html)));
            foreach (['Docker shop', GatewayException::class, 'Payment of ***@*** failed', 'POST /shop/order', 'Connection timed out', 'src/Controller/ShopController.php:', Gateway::class . '->charge()'] as $expected) {
                self::assertStringContainsString($expected, $html);
            }

            foreach (['jan.novak', '4111', 'hunter2', 'abc123', 'campaign', 'cookie-value', '/site/'] as $private) {
                self::assertStringNotContainsString($private, $email->content());
            }
        }

        self::assertStringContainsString('Payment of jan.novak@example.com failed', $this->log(), 'the log has it all');
    }

    /**
     * As the README says: a template in the theme that changes parts of the default one. The config applies at
     * once, without clearing the cache.
     */
    public function testOwnSubjectAndTemplate(): void
    {
        $config = 'config/extensions/tomvondracek-erroralerts_local.yaml';
        [$code, $before] = Compose::onTheWebsite('cat', $config);
        self::assertSame(0, $code, $before);

        try {
            $this->write($config, $before . "\nsubject: '{host} is broken: {title}'\ntemplate: '@theme/emails/error.html.twig'\n");

            self::assertSame(500, $this->visit('/shop/stock')[0]);
            $email = $this->admin->waitFor(1)[0];
            [$code, $output] = Compose::onTheWebsite('bin/console', 'error-alerts:test');
        } finally {
            $this->write($config, $before . "\n");
        }

        self::assertSame('shop.example.com is broken: LogicException: The stock is negative', $email->header('Subject'));
        foreach (['Docker shop has a problem.', 'Questions? Call Jane.', '#0f766e', 'The stock is negative'] as $expected) {
            self::assertStringContainsString($expected, $email->html);
        }
        foreach (['needs attention', 'Sent by bolt-error-alerts', '#dc2626'] as $replaced) {
            self::assertStringNotContainsString($replaced, $email->html);
        }
        self::assertStringContainsString('The stock is negative', $email->text);
        self::assertSame(0, $code, $output);
    }

    public function testAWorkingWebsiteSendsNothing(): void
    {
        foreach ([
            '/' => 200,
            '/bolt/login' => 200,
            '/no-such-page' => 404,
            '/shop/order' => 405,
            // An exception that API Platform answers.
            '/api/contents?page=-1' => 400,
        ] as $path => $status) {
            self::assertSame($status, $this->visit($path)[0], $path);
        }

        // An email about one of them would be in front of this one.
        self::assertSame(500, $this->visit('/shop/stock')[0]);
        $emails = $this->admin->waitFor(1);
        self::assertCount(1, $emails);
        self::assertSame('[Bolt Error for Docker shop]: LogicException: The stock is negative', $emails[0]->header('Subject'));
    }

    public function testTheSameErrorIsOneEmail(): void
    {
        for ($i = 0; $i < 5; ++$i) {
            self::assertSame(500, $this->visit('/shop/stock')[0]);
        }
        $this->waitUntilNothingIsBeingSent();
        $this->visit('/shop/order', [
            'email' => 'jan.novak@example.com',
        ]);

        $subjects = array_map(static fn (ReceivedEmail $email): string => $email->header('Subject'), $this->admin->waitFor(2));
        self::assertCount(2, $subjects);
        self::assertStringContainsString('The stock is negative', $subjects[0]);
        self::assertStringContainsString('GatewayException', $subjects[1]);
        self::assertSame(5, mb_substr_count($this->log(), 'CRITICAL: Uncaught PHP Exception LogicException'), 'the log has all of them');
    }

    public function testAFailedCronJob(): void
    {
        [$code] = Compose::onTheWebsite('bin/console', 'shop:import', 'hunter2');

        self::assertSame(1, $code);
        $email = $this->admin->waitFor(1)[0];
        self::assertSame('[Bolt Error for Docker shop]: RuntimeException: The supplier sent no file', $email->header('Subject'));
        self::assertStringContainsString("\nCommand: shop:import\n", $email->text);
        self::assertStringNotContainsString('hunter2', $email->content());
    }

    public function testTheTestCommand(): void
    {
        [$code, $output] = Compose::onTheWebsite('bin/console', 'error-alerts:test');

        self::assertSame(0, $code, $output);
        self::assertStringContainsString('Sent to admin@example.com, agency@example.com.', $output);
        self::assertStringNotContainsString('WARNING', $output);
        foreach ([$this->admin, $this->agency] as $mailbox) {
            self::assertSame('[Bolt Error for Docker shop]: This is a test of Error Alerts', $mailbox->waitFor(1)[0]->header('Subject'));
        }
    }

    public function testTheWebsiteWorksWhileTheMailServerIsDown(): void
    {
        self::assertSame(0, Compose::run('stop', '--timeout', '1', 'mail')[0]);

        try {
            $start = microtime(true);
            [$status, $page] = $this->visit('/shop/stock');
            self::assertSame(500, $status);
            self::assertStringContainsString(self::ERROR_PAGE, $page);
            self::assertSame(200, $this->visit('/')[0]);
            self::assertLessThan(3, microtime(true) - $start, 'no visitor waits for the mail server');
            self::assertStringContainsString('The stock is negative', $this->log());
        } finally {
            [$code, $output] = Compose::run('up', '--detach', '--wait', 'mail');
            self::assertSame(0, $code, $output);
        }

        // The first email failed, or it is there now: PHP may have looked for the mail server until it was back.
        $this->startOver();
        $this->visit('/shop/stock');
        self::assertCount(1, $this->admin->waitFor(1));
    }

    private function write(string $file, string $content): void
    {
        [$code, $output] = Compose::onTheWebsite('sh', '-c', 'printf "%s" "$1" > "$2"', 'sh', $content, $file);
        self::assertSame(0, $code, $output);
    }

    /**
     * @param array<string, string>|null $form sent with POST
     *
     * @return array{int, string} status and page
     */
    private function visit(string $path, ?array $form = null): array
    {
        return $this->request(sprintf('http://%s%s', Compose::address('web', 80), $path), $form);
    }

    /**
     * @param array<string, string>|null $form
     *
     * @return array{int, string}
     */
    private function request(string $url, ?array $form): array
    {
        self::assertNotSame('', $url);
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_COOKIE => 'visitor=cookie-value',
        ]);
        if ($form !== null) {
            curl_setopt($curl, CURLOPT_POSTFIELDS, http_build_query($form));
        }

        $page = curl_exec($curl);
        self::assertIsString($page, curl_error($curl));

        return [curl_getinfo($curl, CURLINFO_RESPONSE_CODE), $page];
    }

    private function log(): string
    {
        return Compose::onTheWebsite('cat', 'var/log/prod.log')[1];
    }

    /**
     * With empty inboxes, and errors that were not sent yet: the same one waits for an hour.
     */
    private function startOver(): void
    {
        $this->waitUntilNothingIsBeingSent();
        [$code, $output] = Compose::onTheWebsite('sh', '-c', 'rm -f var/cache/prod/error_alerts.*.json');
        self::assertSame(0, $code, $output);
        self::assertSame(200, $this->request(sprintf('http://%s/api/mail/purge', Compose::address('mail', 8080)), [])[0]);
    }

    /**
     * One email is sent at a time, and an error during that is only counted.
     */
    private function waitUntilNothingIsBeingSent(): void
    {
        for ($i = 0; $i < 50; ++$i) {
            [, $state] = Compose::onTheWebsite('sh', '-c', 'cat var/cache/prod/error_alerts.*.json 2>/dev/null');
            $state = json_decode($state, true);
            if (! is_array($state) || ($state['paused_until'] ?? 0) === 0 || ($state['failed_at'] ?? 0) !== 0) {
                return;
            }

            usleep(200_000);
        }

        self::fail('The last email is still being sent.');
    }
}
