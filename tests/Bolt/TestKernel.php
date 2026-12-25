<?php

declare(strict_types=1);

namespace Tomvondracek\ErrorAlerts\Tests\Bolt;

use Bolt\Kernel;
use ComposerPackages\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Bolt's own kernel in production, on a copy of `project/`, with the extension where Composer would
 * install it.
 */
final class TestKernel extends Kernel implements CompilerPassInterface
{
    /**
     * The project directory, and whether the extension is not installed there. For run.php too.
     */
    private const DIRECTORY = 'ERROR_ALERTS_TEST_PROJECT';

    private const WITHOUT = 'ERROR_ALERTS_TEST_WITHOUT';

    /**
     * Also makes it the current one.
     */
    public static function createProject(bool $withExtension = true): string
    {
        $directory = (string) realpath(sys_get_temp_dir()) . '/error-alerts-bolt-' . bin2hex(random_bytes(4));
        self::useProject($directory, $withExtension);

        $root = dirname(__DIR__, 2);
        $files = new Filesystem();
        $files->mirror(__DIR__ . '/project', $directory);
        $files->mkdir([$directory . '/var', $directory . '/config/extensions', $directory . '/vendor/tomvondracek']);
        $files->symlink($root . '/vendor/bolt', $directory . '/vendor/bolt');
        $files->symlink($root, $directory . '/vendor/tomvondracek/bolt-error-alerts');

        // Bolt writes services_bolt.yaml while it compiles the container, and reads it the next time.
        $kernel = self::create();
        $kernel->boot();
        $kernel->shutdown();
        $files->remove($kernel->getCacheDir());

        self::createDatabase();

        // What `extensions:configure` copies, and names after the directory of the package.
        if ($withExtension) {
            $files->copy($root . '/config/services.yaml', $directory . '/config/packages/extension_' . basename($root) . '.yaml');
        }

        return $directory;
    }

    public static function useProject(string $directory, bool $withExtension = true): void
    {
        self::setEnvironment([
            self::DIRECTORY => $directory,
            self::WITHOUT => $withExtension ? null : '1',
            'MAILER_DSN' => 'outbox://default',
            'DATABASE_URL' => sprintf('sqlite:///%s/var/bolt.sqlite', $directory),
        ]);
    }

    private static function createDatabase(): void
    {
        $kernel = self::create();
        $kernel->boot();
        $manager = $kernel->getContainer()
            ->get('doctrine.orm.entity_manager');
        assert($manager instanceof EntityManagerInterface);
        (new SchemaTool($manager))->createSchema($manager->getMetadataFactory()->getAllMetadata());
        $kernel->shutdown();
        (new Filesystem())->remove($kernel->getCacheDir());
    }

    public static function create(): self
    {
        if (! class_exists(Types::class)) {
            require_once __DIR__ . '/ComposerPackages/Packages.php';
            require_once __DIR__ . '/ComposerPackages/Types.php';
        }

        return new self('prod', false);
    }

    /**
     * @param array<string, string|null> $variables null: not set
     */
    public static function setEnvironment(array $variables): void
    {
        foreach ($variables as $name => $value) {
            unset($_ENV[$name], $_SERVER[$name]);
            putenv($value === null ? $name : $name . '=' . $value);
            if ($value !== null) {
                $_ENV[$name] = $value;
            }
        }
    }

    public function getProjectDir(): string
    {
        return (string) getenv(self::DIRECTORY);
    }

    public function process(ContainerBuilder $container): void
    {
        $container->getDefinition('session.factory')
            ->setPublic(true);
        $container->getDefinition('clock')
            ->setClass(MockClock::class)
            ->setArguments([])
            ->setPublic(true);
    }
}
