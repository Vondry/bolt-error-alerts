<?php

declare(strict_types=1);

namespace Tomvondracek\ErrorAlerts\Tests\Setup;

use Closure;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;
use Tomvondracek\ErrorAlerts\AlertsConfigLoader;
use Tomvondracek\ErrorAlerts\Delivery\Admission;
use Tomvondracek\ErrorAlerts\Delivery\AlertMailer;
use Tomvondracek\ErrorAlerts\Delivery\Throttle;
use Tomvondracek\ErrorAlerts\Setup\SetupStatus;
use Tomvondracek\ErrorAlerts\Tests\Delivery\RecordingMailer;
use Tomvondracek\ErrorAlerts\Tests\Settings;

final class SetupStatusTest extends TestCase
{
    use Settings;

    private string $dir;
    private string $copy;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/error-alerts-setup-' . bin2hex(random_bytes(4));
        $root = dirname(__DIR__, 2);
        $this->copy = $this->dir . '/config/packages/extension_' . basename($root) . '.yaml';
        (new Filesystem())->copy($root . '/config/services.yaml', $this->copy);
        $this->configure("to: admin@example.com\nfrom: site@example.com\n");
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->dir);
    }

    public function testNothingToSayWhenAllIsWell(): void
    {
        self::assertSame([], $this->problems());
    }

    public function testNothingToSayWhenItIsSwitchedOff(): void
    {
        $this->configure("enabled: false\n");
        unlink($this->copy);

        self::assertSame([], $this->problems());
    }

    public function testNobodyToSendToAndNoSender(): void
    {
        $this->configure('');

        self::assertSame([
            'Nobody gets the alerts. Set `to` in config/extensions/tomvondracek-erroralerts.yaml.',
            'The emails have no sender. Set `from` in config/extensions/tomvondracek-erroralerts.yaml.',
        ], $this->problems());
    }

    public function testTemplateThatFails(): void
    {
        $this->configure("to: admin@example.com\nfrom: site@example.com\ntemplate: missing.html.twig\n");

        self::assertSame(
            ['The email template "missing.html.twig" fails, so the emails have the default one. Run `bin/console error-alerts:test` on the server to see why.'],
            $this->problems()
        );
    }

    public function testInvalidConfig(): void
    {
        $this->configure("to: admin\n");

        self::assertSame(
            ['config/extensions/tomvondracek-erroralerts.yaml is not valid. Run `bin/console error-alerts:test` on the server to see why.'],
            $this->problems(),
            'without the content of the file'
        );
    }

    public function testHandlerIsNotRegistered(): void
    {
        file_put_contents($this->copy, '# From an older version');
        self::assertCount(1, $this->problems());
        self::assertStringContainsString('is missing or outdated. Run `bin/console extensions:configure`', $this->problems()[0]);

        unlink($this->copy);
        self::assertCount(1, $this->problems());
    }

    public function testLastEmailFailed(): void
    {
        $this->throttle()
            ->failed(new Admission());

        self::assertSame(['The last email could not be sent. Run `bin/console error-alerts:test` on the server to see why.'], $this->problems());
    }

    /**
     * With the reason, and not a second time as "could not be sent".
     */
    public function testNoMailer(): void
    {
        $this->throttle()
            ->failed(new Admission());

        self::assertSame(
            ['MAILER_DSN is missing or invalid. Set it in .env.local on the server.'],
            $this->problems(mailer: static fn (): never => throw new RuntimeException('Environment variable not found'))
        );
    }

    public function testStateCannotBeKept(): void
    {
        $problems = $this->problems(new Throttle($this->dir . '/missing', new MockClock()));

        self::assertCount(1, $problems);
        self::assertStringContainsString('the cache directory (var/cache/) is not writable', $problems[0]);
        self::assertStringNotContainsString($this->dir, $problems[0]);
    }

    /**
     * @return list<string>
     */
    private function problems(?Throttle $throttle = null, ?Closure $mailer = null): array
    {
        return (new SetupStatus(new AlertsConfigLoader($this->dir), self::settings(), $throttle ?? $this->throttle(), new AlertMailer($mailer ?? static fn (): RecordingMailer => new RecordingMailer(), self::emails(), new MockClock()), self::emails(), $this->dir))->problems();
    }

    private function throttle(): Throttle
    {
        return new Throttle($this->dir, new MockClock('2026-12-25 10:00:00'));
    }

    private function configure(string $yaml): void
    {
        (new Filesystem())->dumpFile($this->dir . '/config/extensions/' . AlertsConfigLoader::CONFIG_BASENAME . '.yaml', $yaml);
    }
}
