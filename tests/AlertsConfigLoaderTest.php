<?php

declare(strict_types=1);

namespace Tomvondracek\ErrorAlerts\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Tomvondracek\ErrorAlerts\AlertsConfigLoader;
use Tomvondracek\ErrorAlerts\Exception\InvalidConfigurationException;

final class AlertsConfigLoaderTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/error-alerts-config-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/config/extensions', recursive: true);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->dir);
    }

    public function testShippedDefaultsAreValidAndSendToNobody(): void
    {
        $config = (new AlertsConfigLoader($this->dir))->load();

        self::assertTrue($config->enabled);
        self::assertSame([], $config->to);
        self::assertSame(60, $config->repeatAfter);
        self::assertSame(10, $config->maxPerHour);
    }

    public function testProjectConfigAndLocalOverride(): void
    {
        $this->write('', "to: admin@example.com\nmax_per_hour: 5\n");
        $this->write('_local', "max_per_hour: 6\n");

        $config = (new AlertsConfigLoader($this->dir))->load();

        self::assertCount(1, $config->to);
        self::assertSame(6, $config->maxPerHour);
    }

    public function testAnEmptyFileMeansTheDefaults(): void
    {
        $this->write('', '');

        self::assertSame([], (new AlertsConfigLoader($this->dir))->load()->to);
    }

    /**
     * The defaults send to nobody, which would hide the reason.
     */
    public function testAFileThatCannotBeReadIsAnError(): void
    {
        $this->write('', "to: admin@example.com\n");
        $file = $this->dir . '/config/extensions/' . AlertsConfigLoader::CONFIG_BASENAME . '.yaml';
        chmod($file, 0);
        if (is_readable($file)) {
            self::markTestSkipped('Root can read everything.');
        }

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('cannot be read');

        (new AlertsConfigLoader($this->dir))->load();
    }

    public function testMalformedYamlIsAConfigurationError(): void
    {
        $this->write('', "to: [\n");

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('not valid YAML');

        (new AlertsConfigLoader($this->dir))->load();
    }

    private function write(string $suffix, string $yaml): void
    {
        file_put_contents($this->dir . '/config/extensions/' . AlertsConfigLoader::CONFIG_BASENAME . $suffix . '.yaml', $yaml);
    }
}
