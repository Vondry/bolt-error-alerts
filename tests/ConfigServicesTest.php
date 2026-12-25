<?php

declare(strict_types=1);

namespace Tomvondracek\ErrorAlerts\Tests;

use Bolt\Configuration\Config;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\YamlFileLoader;
use Symfony\Component\DependencyInjection\ParameterBag\ContainerBagInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Yaml\Yaml;
use Tomvondracek\ErrorAlerts\Command\TestCommand;
use Tomvondracek\ErrorAlerts\Delivery\SendAlertsSubscriber;
use Tomvondracek\ErrorAlerts\Log\AlertHandler;
use Tomvondracek\ErrorAlerts\Setup\SetupNoticeWidget;
use Tomvondracek\ErrorAlerts\Setup\SetupStatus;

/**
 * Guards the registrations: what Bolt's generated config/services_bolt.yaml does with the extension's
 * classes, and config/services.yaml, which `extensions:configure` copies into the project.
 */
final class ConfigServicesTest extends TestCase
{
    private const VENDOR_PATH = '%kernel.project_dir%/vendor/tomvondracek/bolt-error-alerts';

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/error-alerts-services-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->dir);
    }

    public function testServicesFile(): void
    {
        self::assertSame([
            'twig' => [
                'paths' => [
                    self::VENDOR_PATH . '/templates' => 'bolt-error-alerts',
                ],
            ],
            // The other environments have other ways to show an error.
            'when@prod' => [
                'monolog' => [
                    'handlers' => [
                        'bolt_error_alerts' => [
                            'type' => 'service',
                            'id' => AlertHandler::class,
                        ],
                    ],
                ],
            ],
        ], Yaml::parseFile(dirname(__DIR__) . '/config/services.yaml'));
    }

    public function testNoticeUsesTheTwigNamespace(): void
    {
        $template = (new SetupNoticeWidget())->getTemplate();

        self::assertStringStartsWith('@bolt-error-alerts/', $template);
        self::assertFileExists(str_replace('@bolt-error-alerts', dirname(__DIR__) . '/templates', $template));
    }

    /**
     * Also right after `composer require`, when Bolt has added the extension to
     * config/services_bolt.yaml, but `extensions:configure` has not copied config/services.yaml yet.
     */
    #[TestWith([AlertHandler::class, null])]
    #[TestWith([SendAlertsSubscriber::class, 'kernel.event_subscriber'])]
    #[TestWith([TestCommand::class, 'console.command'])]
    #[TestWith([SetupStatus::class, null])]
    public function testServicesAreAutowired(string $service, ?string $tag): void
    {
        $container = $this->compile();

        self::assertTrue($container->hasDefinition($service));
        if ($tag !== null) {
            self::assertTrue($container->getDefinition($service)->hasTag($tag));
        }
    }

    /**
     * Extension::initialize() gets it from the container.
     */
    public function testSetupStatusIsPublic(): void
    {
        self::assertTrue($this->compile(false)->getDefinition(SetupStatus::class)->isPublic());
    }

    private function compile(bool $makePublic = true): ContainerBuilder
    {
        $container = new ContainerBuilder();
        foreach (['project_dir', 'cache_dir', 'environment'] as $parameter) {
            $container->setParameter('kernel.' . $parameter, $this->dir);
        }

        // Services of FrameworkBundle and Bolt.
        foreach ([Config::class, ContainerBagInterface::class, ClockInterface::class, RequestStack::class, MailerInterface::class, 'twig'] as $service) {
            $container->register($service)
                ->setSynthetic(true);
        }

        // FrameworkBundle's autoconfiguration.
        $container->registerForAutoconfiguration(EventSubscriberInterface::class)
            ->addTag('kernel.event_subscriber');
        $container->registerForAutoconfiguration(Command::class)
            ->addTag('console.command');

        // What Bolt's ExtensionCompilerPass writes to config/services_bolt.yaml.
        $src = dirname(__DIR__) . '/src';
        file_put_contents($this->dir . '/services_bolt.yaml', Yaml::dump([
            'services' => [
                '_defaults' => [
                    'autowire' => true,
                    'autoconfigure' => true,
                    'bind' => [],
                ],
                'Tomvondracek\ErrorAlerts\\' => [
                    'resource' => $src . '/*',
                    'exclude' => $src . '/{Entity,Exception}',
                ],
            ],
        ], 4, 2));
        (new YamlFileLoader($container, new FileLocator($this->dir)))->load('services_bolt.yaml');

        // In a project these are used, so errors in them surface when compiling.
        foreach ($makePublic ? [AlertHandler::class, SendAlertsSubscriber::class, TestCommand::class] : [] as $service) {
            $container->getDefinition($service)
                ->setPublic(true);
        }

        $container->compile(true);

        return $container;
    }
}
