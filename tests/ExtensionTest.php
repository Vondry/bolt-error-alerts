<?php

declare(strict_types=1);

namespace Tomvondracek\ErrorAlerts\Tests;

use Bolt\Configuration\Config;
use Bolt\Widget\Injector\RequestZone;
use Error;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Tomvondracek\ErrorAlerts\AlertsConfigLoader;
use Tomvondracek\ErrorAlerts\Extension;
use Tomvondracek\ErrorAlerts\Setup\SetupNoticeWidget;
use Tomvondracek\ErrorAlerts\Setup\SetupStatus;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

final class ExtensionTest extends TestCase
{
    use PhpErrorLog;

    public function testName(): void
    {
        self::assertSame('Error Alerts', (new Extension())->getName());
        self::assertSame('error-alerts', (new Extension())->getSlug());
    }

    /**
     * Bolt's ConfigTrait (used by `extensions:configure --with-config`) and AlertsConfigLoader must
     * agree on the config filename, or the project's config file is never read.
     */
    public function testConfigFilenameMatchesTheLoader(): void
    {
        $config = self::createStub(Config::class);
        $config->method('getPath')
            ->willReturn('/project/config/extensions');
        $container = new Container();
        $container->set(Config::class, $config);

        $filenames = self::extension($container)->getConfigFilenames();

        self::assertSame([
            'main' => '/project/config/extensions/' . AlertsConfigLoader::CONFIG_BASENAME . '.yaml',
            'local' => '/project/config/extensions/' . AlertsConfigLoader::CONFIG_BASENAME . '_local.yaml',
        ], $filenames);
    }

    /**
     * The container has nothing else, so anything more would fail.
     */
    public function testDoesNothingOnOtherPagesThanTheDashboard(): void
    {
        $this->expectNotToPerformAssertions();

        $request = new Request();
        $request->attributes->set('_route', 'homepage');
        $requestStack = new RequestStack();
        $requestStack->push($request);
        $container = new Container();
        $container->set('request_stack', $requestStack);

        self::extension($container)->initialize();
    }

    /**
     * Whatever is wrong with the check: the dashboard is where people work.
     */
    public function testTheDashboardSurvivesAFailureOfTheCheck(): void
    {
        $request = new Request();
        $request->attributes->set('_route', 'bolt_dashboard');
        $requestStack = new RequestStack();
        $requestStack->push($request);
        $loader = new FilesystemLoader();
        $container = new class() extends Container {
            public function get(string $id, int $invalidBehavior = self::EXCEPTION_ON_INVALID_REFERENCE): ?object
            {
                return $id === SetupStatus::class ? throw new Error('Call to undefined function') : parent::get($id, $invalidBehavior);
            }
        };
        $container->set('request_stack', $requestStack);
        $container->set('twig', new Environment($loader));
        $container->set(SetupStatus::class, new stdClass());

        $log = self::errorLogOf(static fn () => self::extension($container)->initialize());

        self::assertStringContainsString('Error Alerts could not check its setup: Error: Call to undefined function', $log);
        self::assertSame([dirname(__DIR__) . '/templates'], $loader->getPaths('bolt-error-alerts'), 'also before `extensions:configure`');
    }

    public function testNoticeIsForTheBackendAndEscaped(): void
    {
        self::assertSame(RequestZone::BACKEND, (new SetupNoticeWidget())->getZone());

        $twig = new Environment(new FilesystemLoader(dirname(__DIR__) . '/templates'));
        self::assertStringContainsString('<li>&lt;b&gt;Problem&lt;/b&gt;</li>', $twig->render('setup_notice.html.twig', [
            'problems' => ['<b>Problem</b>'],
        ]));
    }

    private static function extension(Container $container): Extension
    {
        $extension = new Extension();
        $extension->injectObjects([
            'manager' => null,
            'query' => null,
            'container' => $container,
        ]);

        return $extension;
    }
}
