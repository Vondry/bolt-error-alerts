<?php

declare(strict_types=1);

namespace Tomvondracek\ErrorAlerts\Tests;

use Bolt\Configuration\Config;
use Closure;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\ParameterBag\ContainerBag;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Throwable;
use Tomvondracek\ErrorAlerts\BoltSettings;
use Tomvondracek\ErrorAlerts\Delivery\EmailFactory;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\Loader\ChainLoader;
use Twig\Loader\FilesystemLoader;

/**
 * @phpstan-require-extends TestCase
 */
trait Settings
{
    private static function emails(?BoltSettings $settings = null, ?Closure $twig = null): EmailFactory
    {
        return new EmailFactory($settings ?? self::settings(), $twig ?? self::twig(...));
    }

    /**
     * With the templates of the extension, and those of a project.
     *
     * @param array<string, string> $templates
     */
    private static function twig(array $templates = []): Environment
    {
        $files = new FilesystemLoader();
        $files->addPath(dirname(__DIR__) . '/templates', 'bolt-error-alerts');

        return new Environment(new ChainLoader([new ArrayLoader($templates), $files]), [
            'strict_variables' => true,
        ]);
    }

    /**
     * @param array<string, mixed> $general    config/bolt/config.yaml
     * @param array<string, mixed> $parameters what Bolt's kernel makes of it
     */
    private static function settings(array $general = [], array $parameters = [], ?Throwable $failure = null): BoltSettings
    {
        $config = self::createStub(Config::class);
        $config->method('get')
            ->willReturnCallback(static fn (string $path): mixed => $general[str_replace('general/', '', $path)] ?? null);

        return new BoltSettings(
            static fn (): Config => $failure === null ? $config : throw $failure,
            new ContainerBag(new Container(new ParameterBag($parameters)))
        );
    }
}
