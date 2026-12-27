<?php

declare(strict_types=1);

namespace Tomvondracek\ErrorAlerts\Tests\Alert;

use DateTimeImmutable;
use Doctrine\DBAL\Driver\PDO\Exception as DriverException;
use Doctrine\DBAL\Exception\ConnectionException;
use Exception;
use LogicException;
use Monolog\Level;
use Monolog\LogRecord;
use PDOException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;
use Symfony\Component\Console\Exception\CommandNotFoundException;
use Symfony\Component\Console\Exception\InvalidOptionException;
use Symfony\Component\Console\Exception\RunCommandFailedException;
use Symfony\Component\Console\Messenger\RunCommandContext;
use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;
use Throwable;
use Tomvondracek\ErrorAlerts\Alert\Alert;
use Tomvondracek\ErrorAlerts\Alert\AlertFactory;
use Tomvondracek\ErrorAlerts\Alert\Scrubber;
use Tomvondracek\ErrorAlerts\Tests\Settings;

final class AlertFactoryTest extends TestCase
{
    use Settings;

    private RequestStack $requestStack;
    private mixed $arguments;

    protected function setUp(): void
    {
        $this->requestStack = new RequestStack();
        $this->arguments = $_SERVER['argv'] ?? null;
        $_SERVER['argv'] = ['bin/console', '--no-debug', 'app:import', 'hunter2'];
    }

    protected function tearDown(): void
    {
        $_SERVER['argv'] = $this->arguments;
    }

    public function testUncaughtExceptionOfARequest(): void
    {
        $request = Request::create('https://example.com/kontakt?secret=query', 'POST', [
            'name' => 'posted',
        ], [
            'session' => 'cookie-value',
        ], [], [
            'HTTP_USER_AGENT' => 'header-value',
            'REMOTE_ADDR' => '192.0.2.1',
        ]);
        $request->attributes->set('_route', 'record');
        $this->requestStack->push($request);
        $exception = new RuntimeException("Can't save\njan@example.com", 0, new LogicException());

        $alert = $this->create('Uncaught PHP Exception RuntimeException: "…"', [
            'exception' => $exception,
        ]);

        self::assertSame("RuntimeException: Can't save ***@***", $alert->title);
        self::assertSame('RuntimeException in tests/Alert/AlertFactoryTest.php:' . $exception->getLine(), $alert->origin);
        self::assertStringStartsWith(sprintf(<<<'TEXT'
            RuntimeException: Can't save ***@***
              in tests/Alert/AlertFactoryTest.php:%1$d

            Time:    2026-12-25 10:00:00 UTC
            Log:     request.CRITICAL
            Request: POST /kontakt
            Route:   record
            Status:  500

            Caused by LogicException: (no message)
              in tests/Alert/AlertFactoryTest.php:%1$d

            Stack trace:
            #0 
            TEXT
            , $exception->getLine()), $alert->toText());
        foreach (['query', 'posted', 'cookie-value', 'header-value', '192.0.2.1', dirname(__DIR__, 2)] as $private) {
            self::assertStringNotContainsString($private, $alert->toText());
        }
    }

    public function testStackTraceHasNoArguments(): void
    {
        $login = static fn (string $password): RuntimeException => new RuntimeException('Failed');
        $trace = $this->create('Uncaught', [
            'exception' => $login('hunter2'),
        ])->toText();

        self::assertStringContainsString('#0 tests/Alert/AlertFactoryTest.php:', $trace);
        self::assertStringNotContainsString('hunter2', $trace);
        self::assertStringNotContainsString("\0", $trace);
    }

    public function testStackTraceIsShort(): void
    {
        $details = $this->create('Uncaught', [
            'exception' => self::deepException(50),
        ])->toText();

        self::assertStringContainsString("\n#14 ", $details);
        self::assertStringNotContainsString("\n#15 ", $details);
    }

    /**
     * An endless chain would be a bug of its own, but a long one must not make a long email.
     */
    public function testNamesAFewCauses(): void
    {
        $exception = new RuntimeException('0');
        for ($i = 1; $i <= 10; ++$i) {
            $exception = new RuntimeException((string) $i, 0, $exception);
        }

        self::assertSame(3, mb_substr_count($this->create('Uncaught', [
            'exception' => $exception,
        ])->toText(), 'Caused by'));
    }

    public function testAnonymousClass(): void
    {
        $alert = $this->create('Uncaught', [
            'exception' => new class('Odd') extends RuntimeException {},
        ]);

        self::assertSame('RuntimeException@anonymous: Odd', $alert->title);
        self::assertStringStartsWith('RuntimeException@anonymous in tests/', $alert->origin);
        self::assertStringNotContainsString("\0", $alert->toText());
    }

    public function testTokenInThePathIsMasked(): void
    {
        $request = Request::create('https://example.com/bolt/reset-password/reset/short%20token');
        $request->attributes->set('_route_params', [
            'token' => 'short token',
            'page' => 'reset-password',
            'key' => '',
        ]);
        $this->requestStack->push($request);

        self::assertStringContainsString("Request: GET /bolt/reset-password/reset/***\n", $this->create('Uncaught', [
            'exception' => new RuntimeException(),
        ])->toText());
    }

    #[TestWith(['token'])]
    #[TestWith(['resetToken'])]
    #[TestWith(['hash'])]
    #[TestWith(['api_key'])]
    #[TestWith(['secret'])]
    #[TestWith(['signature'])]
    public function testRouteParametersThatAreSecret(string $name): void
    {
        $request = Request::create('https://example.com/open/abc/def');
        $request->attributes->set('_route_params', [
            $name => 'abc',
            'page' => 'def',
        ]);
        $this->requestStack->push($request);

        self::assertStringContainsString("Request: GET /open/***/def\n", $this->create('Uncaught', [
            'exception' => new RuntimeException(),
        ])->toText());
    }

    public function testEncodedPersonalDataInThePathIsMasked(): void
    {
        $this->requestStack->push(Request::create('https://example.com/user/jan.novak%40example.com%0aStatus:/x', 'PASSWORD=HUNTER2'));

        $details = $this->create('Broken')
            ->toText();
        self::assertStringContainsString("Request: PASSWORD=*** /user/***@*** Status:/x\n", $details . "\n");
    }

    /**
     * Symfony has not matched a route yet, so the name of the parameter is not known.
     */
    public function testLongTokenInThePathIsMaskedWithoutARoute(): void
    {
        $this->requestStack->push(Request::create('https://example.com/reset/ZxNdUIyLT8zxpUIFTrvhpZ7vDMLeZ1ajvSdtMKYy'));

        self::assertStringContainsString('Request: GET /reset/***', $this->create('Broken')->toText());
    }

    public function testLogMessageWithoutAnException(): void
    {
        $alert = $this->create('Order {order} is lost, password={password}', [
            'order' => 5,
            'password' => 'hunter2',
            'card' => '4111 1111',
        ], 'shop');

        self::assertSame('Order 5 is lost, password=***', $alert->title);
        self::assertSame(<<<'TEXT'
            Order 5 is lost, password=***

            Time:    2026-12-25 10:00:00 UTC
            Log:     shop.CRITICAL
            Command: app:import
            TEXT
            , $alert->toText());
    }

    public function testLongLogMessageIsShortInTheSubject(): void
    {
        $alert = $this->create(str_repeat('long ', 100));

        self::assertLessThanOrEqual(120, mb_strlen($alert->title));
        self::assertStringContainsString(mb_trim(str_repeat('long ', 100)), $alert->toText());
    }

    /**
     * What an extension says about a caught exception. Its placeholders are left: the exception has the values.
     */
    public function testLogMessageWithAnExceptionIsKept(): void
    {
        self::assertStringContainsString("Message: ALTCHA is not active: {message}\n", $this->create('ALTCHA is not active: {message}', [
            'exception' => new RuntimeException('No key'),
            'message' => 'No key',
        ], 'app')->toText());
    }

    /**
     * A long message is cut before the path of the project is removed, so more of it can be seen than expected.
     */
    public function testASecretIsNotCutInHalf(): void
    {
        $path = dirname(__DIR__, 2) . '/a ';
        $paths = str_repeat($path, intdiv(4 * Scrubber::MAX_INPUT, mb_strlen($path, '8bit')) - 1);
        $fill = str_repeat('-', 4 * Scrubber::MAX_INPUT - mb_strlen($paths, '8bit') - 11);

        $text = $this->create('Uncaught', [
            // The cut is after "jan.novak".
            'exception' => new RuntimeException($paths . $fill . ' jan.novak@example.com' . str_repeat(' and more', 100)),
        ])->message;

        self::assertStringStartsWith('a a a ', $text);
        self::assertStringNotContainsString('jan', $text);
    }

    #[TestWith(["'bolt:add-user' jan hunter2", 'bolt:add-user'])]
    #[TestWith(['bolt:add-user jan hunter2', 'bolt:add-user'])]
    #[TestWith(['--env=prod bolt:add-user jan hunter2', 'bolt:add-user'])]
    public function testCommandWithoutItsArguments(string $command, string $name): void
    {
        $details = $this->create('Error thrown while running command "{command}". Message: "{message}"', [
            'exception' => new RuntimeException('Failed'),
            'command' => $command,
            'message' => 'Failed',
        ], 'console')->toText();

        self::assertStringContainsString("Command: {$name}\n", $details);
        self::assertStringNotContainsString('hunter2', $details);
        self::assertStringNotContainsString('Message:', $details);
    }

    /**
     * PHP may make `argv` of the query string.
     */
    public function testARequestHasNoCommand(): void
    {
        $this->requestStack->push(Request::create('/'));

        self::assertStringNotContainsString('Command:', $this->create('Broken')->toText());
    }

    public function testAProcessWithoutACommand(): void
    {
        $_SERVER['argv'] = ['bin/console'];

        self::assertStringNotContainsString('Command:', $this->create('Broken')->toText());
    }

    #[TestWith([400])]
    #[TestWith([403])]
    #[TestWith([404])]
    public function testClientErrorsAreExpected(int $status): void
    {
        self::assertNull($this->tryCreate(new HttpException($status)));
    }

    public function testServerErrorsAreNotExpected(): void
    {
        $this->requestStack->push(Request::create('/'));

        self::assertStringContainsString('Status:  502', (string) $this->tryCreate(new HttpException(502))?->toText());
        self::assertStringContainsString('Status:  503', (string) $this->tryCreate(new HttpException(503))?->toText());
    }

    public function testMaintenanceIsExpected(): void
    {
        self::assertNull($this->tryCreate(new HttpException(503), isInMaintenance: true));
        self::assertNotNull($this->tryCreate(new HttpException(500), isInMaintenance: true));
    }

    public function testMistypedCommandsAreExpected(): void
    {
        self::assertNull($this->tryCreate(new CommandNotFoundException('No'), 'console'));
        self::assertNull($this->tryCreate(new InvalidOptionException('No'), 'console'));
        self::assertNotNull($this->tryCreate(new RuntimeException('Yes'), 'console'));
        self::assertNotNull($this->tryCreate(new InvalidOptionException('In a request'), 'request'));
        self::assertNotNull($this->tryCreate(new RunCommandFailedException('Yes', new RunCommandContext(new RunCommandMessage('app:import'), 1, '')), 'console'));
    }

    /**
     * The text of a message can change every time, and visitors may choose it.
     */
    public function testFingerprintIsTheSameForTheSamePlace(): void
    {
        $exceptions = [];
        foreach (['a', 'b'] as $message) {
            $exceptions[] = new RuntimeException($message);
        }

        self::assertSame($this->tryCreate($exceptions[0])?->fingerprint, $this->tryCreate($exceptions[1])?->fingerprint);
        self::assertNotSame($this->tryCreate($exceptions[0])?->fingerprint, $this->tryCreate(new RuntimeException('a'))?->fingerprint);
        self::assertSame($this->create('Order {id}', [
            'id' => 1,
        ])->fingerprint, $this->create('Order {id}', [
            'id' => 2,
        ])->fingerprint);
        self::assertNotSame($this->create('A')->fingerprint, $this->create('B')->fingerprint);
        self::assertNotSame($this->create('A', channel: 'x')->fingerprint, $this->create('A', channel: 'y')->fingerprint);
    }

    /**
     * Libraries throw many errors from one line. A harmless one must not hide the others.
     */
    public function testFingerprintDependsOnWhereTheSiteCalledALibrary(): void
    {
        $parse = static function (string $yaml): RuntimeException {
            try {
                Yaml::parse($yaml);
            } catch (ParseException $exception) {
                return $exception;
            }

            self::fail('It is valid.');
        };
        $fingerprints = [];
        foreach (['[1', '[2'] as $yaml) {
            $fingerprints[] = $this->tryCreate($parse($yaml))?->fingerprint;
        }
        self::assertSame($fingerprints[0], $fingerprints[1]);

        try {
            Yaml::parse('[1');
            self::fail('It is valid.');
        } catch (ParseException $exception) {
            self::assertStringContainsString('  in vendor/symfony/yaml/', (string) $this->tryCreate($exception)?->toText());
            self::assertNotSame($fingerprints[0], $this->tryCreate($exception)?->fingerprint);
        }
    }

    /**
     * Without code of the site in between, as in most of Bolt: the package that called the one that failed.
     */
    public function testFingerprintDependsOnWhichLibraryCalledAnother(): void
    {
        $root = dirname(__DIR__, 2);
        $entry = [
            'file' => $root . '/public/index.php',
            'line' => 9,
            'function' => 'handle',
        ];
        $fingerprint = function (Exception $exception, string ...$files) use ($root, $entry): ?string {
            (new ReflectionProperty(Exception::class, 'file'))->setValue($exception, $root . '/vendor/doctrine/dbal/src/Connection.php');
            (new ReflectionProperty(Exception::class, 'line'))->setValue($exception, 5);
            (new ReflectionProperty(Exception::class, 'trace'))->setValue($exception, [...array_map(static fn (string $file): array => [
                'file' => $root . '/' . $file,
                'line' => 7,
                'function' => 'query',
            ], array_values($files)), $entry]);

            return $this->tryCreate($exception)?->fingerprint;
        };

        $shop = $fingerprint(new RuntimeException('SQL'), 'vendor/doctrine/orm/src/Query.php', 'vendor/acme/shop/Orders.php');
        self::assertSame($shop, $fingerprint(new RuntimeException('SQL'), 'vendor/doctrine/orm/src/Query.php', 'vendor/acme/shop/Orders.php'));
        self::assertNotSame($shop, $fingerprint(new RuntimeException('SQL'), 'vendor/doctrine/orm/src/Query.php', 'vendor/bolt/core/src/Login.php'));
        self::assertNotSame($shop, $fingerprint(new RuntimeException('SQL'), 'vendor/doctrine/orm/src/Query.php', 'vendor/acme/shop/Orders.php', 'src/Shop.php'), 'the own code counts most');

        $down = new ConnectionException(DriverException::new(new PDOException('Connection refused')), null);
        self::assertSame(
            $fingerprint($down, 'vendor/acme/shop/Orders.php'),
            $fingerprint($down, 'vendor/bolt/core/src/Login.php'),
            'a database that is down is one problem'
        );
    }

    /**
     * For an email that says less.
     */
    public function testOriginHasNoValues(): void
    {
        self::assertSame('Log message in shop.CRITICAL', $this->create('Order {order} is lost', [
            'order' => 'CHEAP-PILLS',
        ], 'shop')->origin);
        self::assertStringStartsWith('RuntimeException in tests/', $this->create('Uncaught', [
            'exception' => new RuntimeException('CHEAP-PILLS'),
        ])->origin);
    }

    /**
     * It names an error that was held back, and stands in the subject when the details are refused. The path
     * of a server is nobody's business, and may hold the name of a user.
     */
    #[TestWith(['%s/src/Shop.php', 'src/Shop.php:5'])]
    #[TestWith(['/home/jan/shared/Shop.php', 'Shop.php:5'])]
    #[TestWith(['C:\\Users\\jan\\Shop.php', 'Shop.php:5'])]
    #[TestWith(['phar:///home/jan/tool.phar/Shop.php', 'Shop.php:5'])]
    #[TestWith(['/home/jan/packages/shop/vendor/acme/shop/src/Shop.php', 'vendor/acme/shop/src/Shop.php:5'])]
    #[TestWith(['%s/src/Shop.php(12) : eval()\'d code', "src/Shop.php(12) : eval()'d code:5"])]
    #[TestWith(['/home/jan/Shop.php(12) : eval()\'d code', "Shop.php(12) : eval()'d code:5"])]
    public function testOriginHasNoPathOfTheServer(string $file, string $place): void
    {
        $exception = new class() extends RuntimeException {};
        (new ReflectionProperty(Exception::class, 'file'))->setValue($exception, sprintf($file, dirname(__DIR__, 2)));
        (new ReflectionProperty(Exception::class, 'line'))->setValue($exception, 5);
        (new ReflectionProperty(Exception::class, 'trace'))->setValue($exception, []);

        self::assertSame('RuntimeException@anonymous in ' . $place, $this->tryCreate($exception)?->origin);
    }

    /**
     * Which of the errors that were held back is the one to look at.
     */
    public function testKnowsWhetherTheCodeOfTheSiteIsInvolved(): void
    {
        $alert = function (string ...$files): ?Alert {
            $root = dirname(__DIR__, 2);
            $exception = new RuntimeException();
            $frames = array_map(static fn (string $file): array => [
                'file' => $root . '/' . $file,
                'line' => 7,
                'function' => 'call',
            ], array_values($files));
            (new ReflectionProperty(Exception::class, 'file'))->setValue($exception, $root . '/' . $files[0]);
            (new ReflectionProperty(Exception::class, 'line'))->setValue($exception, 5);
            (new ReflectionProperty(Exception::class, 'trace'))->setValue($exception, array_slice($frames, 1));

            return $this->tryCreate($exception);
        };

        $bolt = $alert('vendor/bolt/core/src/A.php', 'var/cache/prod/ContainerAbc/getA.php', 'vendor/symfony/http-kernel/HttpKernel.php', 'public/index.php');
        self::assertFalse($bolt?->isOwn);
        self::assertSame('RuntimeException in vendor/bolt/core/src/A.php:5', $bolt->origin);

        $query = $alert('vendor/doctrine/dbal/src/Connection.php', 'vendor/doctrine/orm/src/Query.php', 'src/Shop.php', 'public/index.php');
        self::assertTrue($query?->isOwn);
        self::assertSame('RuntimeException in vendor/doctrine/dbal/src/Connection.php:5, called in src/Shop.php:7', $query->origin);

        $theme = $alert('public/theme/base/page.twig', 'vendor/twig/twig/src/Template.php', 'src/Shop.php');
        self::assertTrue($theme?->isOwn);
        self::assertSame('RuntimeException in public/theme/base/page.twig:5', $theme->origin);

        self::assertTrue($this->create('Broken')->isOwn, 'somebody chose to log it');
    }

    public function testOriginIsOneShortLine(): void
    {
        $exception = new RuntimeException();
        (new ReflectionProperty(Exception::class, 'file'))->setValue($exception, dirname(__DIR__, 2) . "/src/A\nB/password=hunter2/" . str_repeat('long/', 100) . 'Shop.php');

        $origin = (string) $this->tryCreate($exception)?->origin;

        self::assertStringStartsWith('RuntimeException in src/A B/password=***', $origin);
        self::assertLessThanOrEqual(160, mb_strlen($origin));
    }

    private static function deepException(int $depth): RuntimeException
    {
        return $depth === 0 ? new RuntimeException('Deep') : self::deepException($depth - 1);
    }

    private function tryCreate(Throwable $exception, string $channel = 'request', bool $isInMaintenance = false): ?Alert
    {
        return $this->factory($isInMaintenance)
            ->create(self::record('Uncaught', [
                'exception' => $exception,
            ], $channel));
    }

    /**
     * @param array<string, mixed> $context
     */
    private function create(string $message, array $context = [], string $channel = 'request'): Alert
    {
        $alert = $this->factory()
            ->create(self::record($message, $context, $channel));
        self::assertNotNull($alert);

        return $alert;
    }

    private function factory(bool $isInMaintenance = false): AlertFactory
    {
        return new AlertFactory($this->requestStack, self::settings([
            'maintenance_mode' => $isInMaintenance,
        ]), new Scrubber(), dirname(__DIR__, 2));
    }

    /**
     * @param array<string, mixed> $context
     */
    private static function record(string $message, array $context, string $channel): LogRecord
    {
        return new LogRecord(new DateTimeImmutable('2026-12-25 10:00:00 UTC'), $channel, Level::Critical, $message, $context);
    }
}
