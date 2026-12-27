<?php

declare(strict_types=1);

namespace Tomvondracek\ErrorAlerts\Tests\Bolt;

use Bolt\Entity\User;
use Bolt\Enum\UserStatus;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\SessionFactoryInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Tomvondracek\ErrorAlerts\Tests\PhpErrorLog;

/**
 * Errors in Bolt's kernel in production: its routes, listeners, error pages and loggers are the real
 * ones, and the extension is wired by the files it ships.
 */
#[Group('bolt')]
final class ErrorAlertsInBoltTest extends TestCase
{
    use PhpErrorLog;

    private const CONFIG = "to: admin@example.com\nfrom: site@example.com\n";

    private static string $directory;
    private TestKernel $kernel;

    public static function setUpBeforeClass(): void
    {
        self::$directory = TestKernel::createProject();
    }

    public static function tearDownAfterClass(): void
    {
        // Removes the links, not what they point to.
        (new Filesystem())->remove(self::$directory);
    }

    protected function setUp(): void
    {
        TestKernel::useProject(self::$directory);
        $files = new Filesystem();
        $files->remove([self::$directory . '/var/outbox', self::$directory . '/var/log', self::$directory . '/var/php.log', self::$directory . '/var/cache/prod/pools', ...$this->files('/var/cache/prod/error_alerts.*')]);
        $files->mirror(__DIR__ . '/project/config/bolt', self::$directory . '/config/bolt', null, [
            'override' => true,
        ]);
        $this->configure(self::CONFIG);
        $this->kernel = TestKernel::create();
    }

    protected function tearDown(): void
    {
        $this->kernel->shutdown();
        restore_exception_handler();
    }

    public function testAnUncaughtExceptionIsSentWithoutPrivateData(): void
    {
        $response = $this->request('/fail/exception/short-token?utm=campaign');

        self::assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $response->getStatusCode());
        $email = $this->email();
        self::assertSame('[Bolt Error for Test site]: RuntimeException: Payment of ***@*** failed: password=***', $email->getSubject());
        self::assertStringContainsString('Payment of ***@*** failed: password=***', (string) $email->getHtmlBody());
        $text = (string) $email->getTextBody();
        self::assertStringContainsString("RuntimeException: Payment of ***@*** failed: password=***\n", $text);
        self::assertStringContainsString("Request: GET /fail/exception/***\nRoute:   failing\nStatus:  500\n", $text);
        self::assertStringContainsString('FailingController->__invoke()', $text);
        self::assertDoesNotMatchRegularExpression('~jan@|hunter2|short-token|campaign~', $email->toString());
        self::assertStringContainsString('hunter2', (string) file_get_contents(self::$directory . '/var/log/prod.log'), 'the log on the server has it all');
    }

    #[TestWith(["to: [admin@example.com, 'Agency <support@example.com>']\n"])]
    #[TestWith(["to:\n  - admin@example.com\n  - Agency <support@example.com>\n"])]
    public function testAListOfRecipients(string $to): void
    {
        $this->configure($to . "from: site@example.com\n");

        $this->request('/fail/exception');

        self::assertSame(['admin@example.com', 'support@example.com'], array_map(static fn (Email $email): string => $email->getTo()[0]->getAddress(), $this->emails()));
    }

    public function testOwnSubjectAndTemplate(): void
    {
        $this->configure(self::CONFIG . "subject: '{host} is broken'\ntemplate: '@theme/emails/error.html.twig'\n");

        $this->request('/fail/exception');

        self::assertSame('example.com is broken', $this->email()->getSubject());
        $html = (string) $this->email()
            ->getHtmlBody();
        self::assertStringContainsString('Call Jane about Test site.', $html);
        self::assertStringContainsString('#0f766e', $html);
        self::assertStringContainsString('RuntimeException', $html, 'the rest is from the default template');
        self::assertStringNotContainsString('configured in', $html);
        self::assertSame(Command::SUCCESS, $this->testCommand()->getStatusCode());
    }

    /**
     * An alert matters more than how it looks.
     */
    #[TestWith(['@theme/emails/missing.html.twig'])]
    #[TestWith(['@theme/emails/broken.html.twig'])]
    public function testABrokenTemplateIsReplacedByTheDefaultOne(string $template): void
    {
        $this->configure(self::CONFIG . sprintf("template: '%s'\n", $template));

        $log = self::errorLogOf(fn (): Response => $this->request('/fail/exception'));

        self::assertStringContainsString(sprintf('could not use the email template "%s"', $template), $log);
        self::assertStringContainsString('Sent by bolt-error-alerts', (string) $this->email()->getHtmlBody());
        self::assertStringContainsString(sprintf('The email template "%s" fails', $template), html_entity_decode($this->dashboard()));
    }

    /**
     * The process dies while it writes the email. That must neither lose the alert nor happen forever.
     */
    public function testATemplateThatUsesUpTheMemory(): void
    {
        $this->configure(self::CONFIG . "template: '@theme/emails/greedy.html.twig'\n");
        self::assertStringNotContainsString('need your attention', $this->dashboard(), 'the dashboard does not render it');

        $page = $this->runProcesses(['/fail/exception', '-d', 'memory_limit=96M'])['/fail/exception'][1];
        self::assertStringContainsString('500 :: Internal Server Error', $page);
        self::assertSame([], $this->emails());

        // Eleven minutes later.
        $file = $this->files('/var/cache/prod/error_alerts.*')[0];
        $state = json_decode((string) file_get_contents($file), true);
        self::assertIsArray($state);
        self::assertIsInt($state['paused_until']);
        $state['paused_until'] -= 660;
        file_put_contents($file, json_encode($state));
        self::assertStringContainsString('The last email could not be sent.', $this->dashboard());
        $this->runProcesses(['/fail/exception', '-d', 'memory_limit=96M']);

        $email = $this->email();
        self::assertStringContainsString('Sent by bolt-error-alerts', (string) $email->getHtmlBody());
        self::assertStringContainsString('Happened 1 time more since the last email about it.', (string) $email->getTextBody());
    }

    #[TestWith(['/fail/nothing', 200])]
    #[TestWith(['/fail/forbidden', 403])]
    #[TestWith(['/fail/bad-request', 400])]
    #[TestWith(['/there/is/no/such/page', 404])]
    public function testNothingIsSentForWhatIsNotUrgent(string $path, int $status): void
    {
        self::assertSame($status, $this->request($path)->getStatusCode());
        self::assertSame([], $this->emails());
    }

    /**
     * The status is known only when the exception has been logged already. API Platform answers a wrong number
     * of a page like that.
     */
    public function testAnExceptionThatIsAnsweredWithA4xx(): void
    {
        self::assertSame(Response::HTTP_BAD_REQUEST, $this->request('/fail/bad-input')->getStatusCode());
        self::assertSame([], $this->emails());

        // What the site itself logs in such a request still counts.
        self::assertSame(Response::HTTP_BAD_REQUEST, $this->request('/fail/bad-input-and-log')->getStatusCode());
        $text = (string) $this->email()
            ->getTextBody();
        self::assertStringContainsString('Order 1 was paid but not saved', $text);
        self::assertStringNotContainsString('The number of the page', $text);
    }

    public function testTheStatusIsTheOneOfTheAnswer(): void
    {
        self::assertSame(Response::HTTP_SERVICE_UNAVAILABLE, $this->request('/fail/busy')->getStatusCode());

        self::assertStringContainsString("Status:  503\n", (string) $this->email()->getTextBody());
        self::assertStringContainsString('503', strip_tags((string) $this->email()->getHtmlBody()));
    }

    /**
     * An error in a part of a page is not what the 404 is about.
     */
    public function testAnErrorInAPartOfAPageThatIsNotFound(): void
    {
        self::assertSame(Response::HTTP_NOT_FOUND, $this->request('/fail/part')->getStatusCode());

        self::assertStringContainsString('LogicException: Outside', (string) $this->email()->getTextBody());
    }

    public function testMaintenanceModeIsNoError(): void
    {
        $this->editBoltConfig('maintenance_mode: false', 'maintenance_mode: true');

        self::assertSame(Response::HTTP_SERVICE_UNAVAILABLE, $this->request('/fail/nothing')->getStatusCode());
        self::assertSame([], $this->emails());
    }

    public function testAnUnavailableServiceIsOne(): void
    {
        self::assertSame(Response::HTTP_SERVICE_UNAVAILABLE, $this->request('/fail/unavailable')->getStatusCode());
        self::assertStringContainsString('The API is down', (string) $this->email()->getTextBody());
    }

    public function testCriticalLogsOfThePageAreOneEmail(): void
    {
        self::assertSame(Response::HTTP_OK, $this->request('/fail/log')->getStatusCode());

        $text = (string) $this->email()
            ->getTextBody();
        self::assertStringContainsString("Order 1 was paid but not saved\n", $text);
        self::assertStringContainsString("Log:     shop.CRITICAL\n", $text);
        self::assertStringContainsString("Happened 3 times at once.\n", $text);
        self::assertStringNotContainsString('4111', $text);
    }

    public function testManyVisitorsOfABrokenPageAreOneEmailAnHour(): void
    {
        for ($i = 0; $i < 50; ++$i) {
            $this->request('/fail/cause');
        }
        self::assertStringContainsString("Caused by InvalidArgumentException: Inside\n", (string) $this->email()->getTextBody());

        $clock = $this->kernel->getContainer()
            ->get('clock');
        self::assertInstanceOf(MockClock::class, $clock);
        $clock->modify('+1 hour');
        $this->request('/fail/cause');

        self::assertCount(2, $this->emails());
        self::assertStringContainsString('Happened 49 times more since the last email about it.', (string) $this->emails()[1]->getTextBody());
    }

    /**
     * The page is the usual error page, and only the first request waits for the mail server.
     */
    public function testAMailServerThatIsDown(): void
    {
        TestKernel::setEnvironment([
            'MAILER_DSN' => 'smtp://user:hunter2@127.0.0.1:1',
        ]);
        $log = self::errorLogOf(function (): void {
            self::assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $this->request('/fail/exception')->getStatusCode());
            self::assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $this->request('/fail/cause')->getStatusCode());
        });

        self::assertSame(1, mb_substr_count($log, 'Error Alerts could not send an email'), $log);
        self::assertStringContainsString('Connection could not be established', $log);
        self::assertStringNotContainsString('hunter2', $log);
    }

    /**
     * A site that never sent an email: everything goes on as without the extension, apart from one line
     * in PHP's log, and whoever looks after the site is told.
     */
    #[TestWith([null, 'MAILER_DSN is missing or invalid.'])]
    #[TestWith(['', 'MAILER_DSN is missing or invalid.'])]
    #[TestWith(['nonsense', 'MAILER_DSN is missing or invalid.'])]
    #[TestWith(['null://null', 'MAILER_DSN is null://, which throws every email away.'])]
    #[TestWith(['smtp://localhost', 'MAILER_DSN is still the default smtp://localhost, where no mail server answers.'])]
    public function testWithoutAUsableMailerDsn(?string $dsn, string $problem): void
    {
        if ($dsn === 'smtp://localhost' && @stream_socket_client('localhost:25', timeout: 1) !== false) {
            self::markTestSkipped('A mail server runs on this machine.');
        }

        TestKernel::setEnvironment([
            'MAILER_DSN' => $dsn,
        ]);

        self::assertSame('', self::errorLogOf(fn (): Response => $this->request('/fail/nothing')));
        $log = self::errorLogOf(function (): void {
            self::assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $this->request('/fail/exception')->getStatusCode());
            self::assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $this->request('/fail/cause')->getStatusCode());
        });
        self::assertSame(1, mb_substr_count($log, "\n"), $log);
        self::assertStringContainsString('Error Alerts could not send an email', $log);
        self::assertStringContainsString($problem, $log);

        $tester = $this->testCommand();
        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString($problem, $tester->getDisplay());
        self::assertStringNotContainsString('Sent to', $tester->getDisplay());

        self::assertStringContainsString($problem, $this->dashboard());
    }

    /**
     * Not even a line in the log: the extension is installed, but not set up yet.
     */
    public function testWithoutAMailerDsnAndRecipients(): void
    {
        TestKernel::setEnvironment([
            'MAILER_DSN' => null,
        ]);
        $this->configure('');

        self::assertSame('', self::errorLogOf(function (): void {
            self::assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $this->request('/fail/exception')->getStatusCode());
        }));
    }

    /**
     * Here and below, the error page fails as well and the exception leaves the kernel.
     */
    public function testADatabaseThatIsDown(): void
    {
        TestKernel::setEnvironment([
            'DATABASE_URL' => 'sqlite:////nowhere/bolt.sqlite',
        ]);

        $this->runProcesses(['/']);

        self::assertStringContainsString('unable to open database file', (string) $this->email()->getTextBody());
    }

    /**
     * Every page fails then, and so does Bolt's Config, which knows the name of the site.
     */
    public function testAMistakeInBoltsOwnConfig(): void
    {
        file_put_contents(self::$directory . '/config/bolt/menu.yaml', "main: [\n");

        $this->runProcesses(['/fail/nothing']);

        self::assertStringStartsWith('[Bolt Error for Test site]: ParseException: ', (string) $this->email()->getSubject());
        self::assertNull($this->email()->getHtmlBody(), 'Twig needs that config');
    }

    public function testNothingIsSentWhileNobodyIsToGetIt(): void
    {
        $this->configure('');

        self::assertSame('', self::errorLogOf(fn (): Response => $this->request('/fail/exception')));
        self::assertSame([], $this->emails());
    }

    /**
     * The emails are an addition: pages, exit codes and log files are the same without the extension, also
     * when the emails can't be sent.
     */
    public function testEverythingElseIsAsWithoutTheExtension(): void
    {
        $runs = [
            ['/fail/nothing'],
            ['/fail/exception'],
            ['/fail/cause'],
            ['/fail/log'],
            ['/fail/unavailable'],
            ['/fail/bad-input'],
            ['/fail/forbidden'],
            ['/no/such/page'],
            ['/fail/exit'],
            ['/fail/time'],
            ['test:fail now hunter2'],
            ['test:fial'],
        ];
        $without = TestKernel::createProject(false);

        try {
            $expected = $this->runEverything($without, $runs, 'outbox://default', false);
        } finally {
            (new Filesystem())->remove($without);
        }
        $log = implode("\n", $expected['log']);
        foreach (['request.CRITICAL', 'shop.CRITICAL', 'console.CRITICAL', 'Payment of jan@example.com failed: password=hunter2', 'Gone without a goodbye', 'Maximum execution time'] as $entry) {
            self::assertStringContainsString($entry, $log);
        }

        foreach (['outbox://default', 'smtp://127.0.0.1:1', null] as $dsn) {
            $actual = $this->runEverything(self::$directory, $runs, $dsn, true);

            self::assertSame($expected['processes'], $actual['processes'], 'MAILER_DSN: ' . $dsn);
            self::assertSame($expected['log'], $actual['log'], 'MAILER_DSN: ' . $dsn);
            // It did try.
            if ($dsn === 'outbox://default') {
                self::assertNotSame([], $this->emails());
            } else {
                self::assertStringContainsString('Error Alerts could not send an email', (string) file_get_contents(self::$directory . '/var/php.log'));
            }
        }
    }

    /**
     * Functions that hosts disable. Symfony itself needs neither.
     */
    public function testWithDisabledFunctions(): void
    {
        TestKernel::setEnvironment([
            'MAILER_DSN' => 'smtp://localhost',
        ]);

        $processes = $this->runProcesses(
            ['/fail/exit', '-d', 'disable_functions=error_log,stream_socket_client'],
            ['test:fail now', '-d', 'disable_functions=error_log,stream_socket_client'],
            ['error-alerts:test', '-d', 'disable_functions=error_log,stream_socket_client'],
        );

        self::assertSame([0, 'Gone'], $processes['/fail/exit']);
        self::assertSame(1, $processes['test:fail now'][0]);
        self::assertStringNotContainsString('undefined function error_log', $processes['test:fail now'][1]);
        self::assertSame(1, $processes['error-alerts:test'][0]);
        self::assertStringContainsString('The email could not be sent.', $processes['error-alerts:test'][1]);
    }

    /**
     * The theme's error page needs memory too, and there is enough: one allocation was just too big.
     */
    public function testOneBigAllocationLeavesTheErrorPageItsMemory(): void
    {
        $this->editBoltConfig('helpers/page_500.html.twig', 'broken.twig');

        $page = $this->runProcesses(['/fail/allocation', '-d', 'memory_limit=256M'])['/fail/allocation'][1];

        self::assertStringContainsString('Our own error page: 60000000', $page);
        self::assertStringContainsString('OutOfMemoryError', (string) $this->email()->getSubject());
    }

    /**
     * Errors that end a process, and commands: each in a process of its own, and one after the other, as
     * one email is sent at a time.
     */
    public function testErrorsThatEndTheProcess(): void
    {
        $this->configure(self::CONFIG . "max_per_hour: 60\n");

        foreach ([
            // Many small pieces leave no room at all.
            ['/fail/memory/100', '-d', 'memory_limit=96M'],
            ['/fail/time'],
            ['/fail/exit'],
            ['test:fail memory hunter2', '-d', 'memory_limit=96M'],
            ['test:fail now hunter2'],
            ['test:fial'],
            ['test:fail'],
        ] as $run) {
            $this->runProcesses($run);
        }

        $found = [];
        foreach ($this->emails() as $email) {
            self::assertStringNotContainsString('hunter2', $email->toString());
            preg_match('~^(?:Request|Command): .*$~m', (string) $email->getTextBody(), $matches);
            $found[] = ($matches[0] ?? '') . ' = ' . preg_replace('~^\[Bolt Error for Test site]: |: .*$~', '', (string) $email->getSubject());
        }
        sort($found);

        self::assertSame([
            'Command: test:fail = OutOfMemoryError',
            'Command: test:fail = RuntimeException',
            'Request: GET /fail/exit = Gone without a goodbye',
            'Request: GET /fail/memory/*** = OutOfMemoryError',
            'Request: GET /fail/time = FatalError',
        ], $found);
    }

    public function testCommandSendsATestEmail(): void
    {
        $tester = $this->testCommand();

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('Sent to admin@example.com.', $tester->getDisplay());
        self::assertStringNotContainsString('[WARNING]', $tester->getDisplay());
        self::assertStringNotContainsString('[NOTE]', $tester->getDisplay());
        self::assertSame('[Bolt Error for Test site]: This is a test of Error Alerts', $this->email()->getSubject());
    }

    public function testCommandSaysWhatIsWrong(): void
    {
        $this->configure('');

        $tester = $this->testCommand();

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('Nobody gets the alerts. Set `to`', $tester->getDisplay());
        self::assertSame([], $this->emails());
    }

    public function testCommandShowsTheErrorOfTheMailServer(): void
    {
        TestKernel::setEnvironment([
            'MAILER_DSN' => 'smtp://user:hunter2@127.0.0.1:1',
        ]);

        $tester = $this->testCommand();

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('Connection could not be established', $tester->getDisplay());
        self::assertStringNotContainsString('hunter2', $tester->getDisplay());
    }

    public function testDashboardShowsWhatIsWrong(): void
    {
        self::assertStringNotContainsString('need your attention', $this->dashboard());

        $this->configure('');

        $html = $this->dashboard();
        self::assertStringContainsString('The emails about errors on this site need your attention:', $html);
        self::assertStringContainsString('Nobody gets the alerts. Set `to`', $html);
    }

    private function request(string $path): Response
    {
        $request = Request::create('https://example.com' . $path);
        $response = $this->kernel->handle($request);
        $this->kernel->terminate($request, $response);

        return $response;
    }

    private function dashboard(): string
    {
        $this->kernel->boot();
        $manager = $this->kernel->getContainer()
            ->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $manager);
        $user = $manager->getRepository(User::class)
            ->findOneBy([
                'username' => 'editor',
            ]);
        if (! $user instanceof User) {
            $user = new User();
            $user->setUsername('editor');
            $user->setDisplayName('Editor');
            $user->setEmail('editor@example.org');
            $user->setPassword('x');
            $user->setRoles(['ROLE_ADMIN']);
            $user->setStatus(UserStatus::ENABLED);
            $user->setLocale('en');
            $manager->persist($user);
            $manager->flush();
        }

        $sessions = $this->kernel->getContainer()
            ->get('session.factory');
        self::assertInstanceOf(SessionFactoryInterface::class, $sessions);
        $session = $sessions->createSession();
        $session->set('_security_main', serialize(new UsernamePasswordToken($user, 'main', $user->getRoles())));
        $session->save();

        $request = Request::create('https://example.com/bolt/');
        $request->cookies->set($session->getName(), $session->getId());
        $response = $this->kernel->handle($request);
        $this->kernel->terminate($request, $response);
        self::assertSame(Response::HTTP_OK, $response->getStatusCode(), $response->headers->get('Location') ?? mb_substr(strip_tags((string) $response->getContent()), 0, 1000));

        return (string) $response->getContent();
    }

    private function testCommand(): CommandTester
    {
        $tester = new CommandTester((new Application($this->kernel))->find('error-alerts:test'));
        // Wide enough for every message to stay on one line.
        putenv('COLUMNS=400');
        $tester->execute([]);
        putenv('COLUMNS');

        return $tester;
    }

    /**
     * Runs run.php at the same time, once for each list of arguments: what to run, then options of PHP.
     *
     * @param list<string> ...$runs
     *
     * @return array<string, array{int, string}> exit code and output of each
     */
    private function runProcesses(array ...$runs): array
    {
        $processes = [];
        foreach ($runs as $run) {
            $output = (string) tempnam(sys_get_temp_dir(), 'error-alerts-output');
            // PHP 8.5 prints where exactly the time was over.
            $command = [PHP_BINARY, '-d', 'error_log=' . getenv('ERROR_ALERTS_TEST_PROJECT') . '/var/php.log', '-d', 'fatal_error_backtraces=0', ...array_slice($run, 1), __DIR__ . '/run.php', ...explode(' ', $run[0])];
            $process = proc_open($command, [['file', '/dev/null', 'r'], ['file', $output, 'w'], ['file', $output, 'a']], $pipes);
            self::assertIsResource($process);
            $processes[$run[0]] = [$process, $output];
        }

        return array_map(static function (array $process): array {
            $code = proc_close($process[0]);
            $output = (string) file_get_contents($process[1]);
            unlink($process[1]);

            return [$code, $output];
        }, $processes);
    }

    /**
     * What the processes print and log, without what differs every time.
     *
     * @param list<list<string>> $runs
     *
     * @return array{processes: array<string, array{int, string}>, log: list<string>}
     */
    private function runEverything(string $directory, array $runs, ?string $dsn, bool $withExtension): array
    {
        TestKernel::useProject($directory, $withExtension);
        TestKernel::setEnvironment([
            'MAILER_DSN' => $dsn,
        ]);
        // Compiles the container once, for all of them.
        $this->runProcesses(['/fail/nothing']);
        // Without a pause because of the last mail server.
        (new Filesystem())->remove([$directory . '/var/log', $directory . '/var/php.log', $directory . '/var/outbox', ...$this->files('/var/cache/prod/error_alerts.*')]);

        $processes = $this->runProcesses(...$runs);
        $log = file($directory . '/var/log/prod.log', FILE_IGNORE_NEW_LINES);
        self::assertIsArray($log);
        // Twig's, from whichever process compiles a template first, and those of Symfony's mailer about sending.
        $log = array_filter($log, static fn (string $line): bool => ! str_contains($line, 'User Deprecated: Since twig/twig') && ! str_contains($line, '] mailer.DEBUG: '));
        $log = array_map(static fn (string $line): string => (string) preg_replace('~^\[[^]]+] ~', '', str_replace($directory, '', $line)), $log);
        // They wrote at the same time.
        sort($log);

        return [
            'processes' => array_map(static fn (array $process): array => [$process[0], (string) preg_replace('~^\d\d:\d\d:\d\d ~m', '', str_replace($directory, '', $process[1]))], $processes),
            'log' => $log,
        ];
    }

    private function configure(string $yaml): void
    {
        file_put_contents(self::$directory . '/config/extensions/tomvondracek-erroralerts.yaml', $yaml);
    }

    private function editBoltConfig(string $search, string $replace): void
    {
        $file = self::$directory . '/config/bolt/config.yaml';
        file_put_contents($file, str_replace($search, $replace, (string) file_get_contents($file)));
        (new Filesystem())->remove(self::$directory . '/var/cache/prod/pools');
    }

    private function email(): Email
    {
        self::assertCount(1, $this->emails());

        return $this->emails()[0];
    }

    /**
     * @return list<Email> in the order in which they were sent
     */
    private function emails(): array
    {
        return array_map(static function (string $file): Email {
            $email = unserialize((string) file_get_contents($file));
            self::assertInstanceOf(Email::class, $email);

            return $email;
        }, $this->files('/var/outbox/*'));
    }

    /**
     * @return list<string>
     */
    private function files(string $pattern): array
    {
        $files = glob(self::$directory . $pattern);

        return $files === false ? [] : $files;
    }
}
