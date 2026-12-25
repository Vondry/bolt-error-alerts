<?php

declare(strict_types=1);

namespace Tomvondracek\ErrorAlerts\Alert;

use Doctrine\DBAL\Exception\ConnectionException;
use Monolog\LogRecord;
use Monolog\Processor\PsrLogMessageProcessor;
use Symfony\Component\Console\Exception\ExceptionInterface as ConsoleException;
use Symfony\Component\Console\Exception\RunCommandFailedException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;
use Tomvondracek\ErrorAlerts\BoltSettings;

/**
 * Turns a log record into the text of an alert, from a fixed list of facts. What isn't on it is never
 * sent: request data, cookies, headers, the query string, the user, the IP address, the arguments in
 * a stack trace and those of a console command (`bolt:add-user` takes a password).
 */
final readonly class AlertFactory
{
    private const MAX_FRAMES = 15;
    private const MAX_CAUSES = 3;

    public function __construct(
        private RequestStack $requestStack,
        private BoltSettings $settings,
        private Scrubber $scrubber,
        #[Autowire(param: 'kernel.project_dir')]
        private string $projectDir,
    ) {
    }

    /**
     * Null when the error needs nobody's attention.
     */
    public function create(LogRecord $record): ?Alert
    {
        $exception = $record->context['exception'] ?? null;
        if (! $exception instanceof Throwable) {
            $message = $this->scrub((new PsrLogMessageProcessor())($record)->message);
            $level = $this->scrub($record->channel, 50) . '.' . $record->level->getName();

            return new Alert(
                self::fingerprint($record->channel, $record->message),
                mb_strimwidth($message, 0, 120, '…'),
                // Not even the message: a visitor's text may have been put into it without a placeholder.
                'Log message in ' . $level,
                $message === '' ? '(no message)' : $message,
                facts: $this->facts($record, null)
            );
        }

        if ($this->isExpected($record, $exception)) {
            return null;
        }

        $causes = [];
        $cause = $exception->getPrevious();
        while ($cause !== null && count($causes) < self::MAX_CAUSES) {
            $causes[] = [
                'class' => self::className($cause::class),
                'message' => $this->message($cause, 500),
                'location' => $this->location($cause),
            ];
            $cause = $cause->getPrevious();
        }

        $class = self::className($exception::class);
        $position = mb_strrpos($class, '\\');

        $shortClass = $position === false ? $class : mb_substr($class, $position + 1);
        $message = $this->message($exception);

        return new Alert(
            self::fingerprint($exception::class, $this->location($exception), $this->caller($exception)),
            mb_strimwidth($shortClass . ': ' . $message, 0, 120, '…'),
            sprintf('%s in %s', $shortClass, $this->location($exception)),
            $message,
            $class,
            $this->location($exception),
            $this->facts($record, $exception),
            $causes,
            $this->trace($exception)
        );
    }

    private function isExpected(LogRecord $record, Throwable $exception): bool
    {
        if ($exception instanceof HttpExceptionInterface) {
            $status = $exception->getStatusCode();

            // Bolt's maintenance mode answers every visitor with an uncaught 503.
            return $status < Response::HTTP_INTERNAL_SERVER_ERROR
                || ($status === Response::HTTP_SERVICE_UNAVAILABLE && $this->settings->isInMaintenance());
        }

        // A command that doesn't exist, a wrong option, a missing argument.
        return $record->channel === 'console'
            && $exception instanceof ConsoleException
            && ! $exception instanceof RunCommandFailedException;
    }

    /**
     * @return array<string, string>
     */
    private function facts(LogRecord $record, ?Throwable $exception): array
    {
        $facts = [
            'Time' => $record->datetime->format('Y-m-d H:i:s T'),
            'Log' => $this->scrub($record->channel, 50) . '.' . $record->level->getName(),
        ];

        $request = $this->requestStack->getMainRequest();
        if ($request !== null) {
            // Decoded, or an encoded email address would pass.
            $path = rawurldecode($request->getPathInfo());
            $parameters = $request->attributes->get('_route_params');
            foreach (is_array($parameters) ? $parameters : [] as $name => $value) {
                // Before the general rules: the link of a password reset, for example.
                if (is_string($value) && $value !== '' && preg_match('~token|hash|key|secret|signature~i', (string) $name) === 1) {
                    $path = str_replace(rawurldecode($value), Scrubber::MASK, $path);
                }
            }

            $facts['Request'] = $this->scrub($request->getRealMethod(), 20) . ' ' . $this->scrub($path, 300);

            $route = $request->attributes->get('_route');
            if (is_string($route)) {
                $facts['Route'] = $this->scrub($route, 100);
            }

            if ($exception instanceof Throwable) {
                $facts['Status'] = (string) ($exception instanceof HttpExceptionInterface ? $exception->getStatusCode() : Response::HTTP_INTERNAL_SERVER_ERROR);
            }
        }

        $command = $request === null ? self::commandName($record) : null;
        if ($command !== null) {
            $facts['Command'] = $this->scrub($command, 100);
        }

        // Symfony's own messages only repeat the exception, and the command line. Others say what
        // didn't work; their placeholders stay, the exception has the values.
        if ($exception instanceof Throwable && $record->channel !== 'console' && preg_match('~^(?:Uncaught|Fatal) ~', $record->message) !== 1) {
            $facts['Message'] = $this->scrub($record->message);
        }

        return $facts;
    }

    /**
     * Only the name: the rest of the command line may hold a password.
     */
    private static function commandName(LogRecord $record): ?string
    {
        // Symfony logs the command line with the exception of a command, but not with a fatal error.
        $line = $record->channel === 'console' ? $record->context['command'] ?? null : null;
        if (! is_string($line)) {
            $arguments = PHP_SAPI === 'cli' ? $_SERVER['argv'] ?? null : null;
            $line = is_array($arguments) ? implode(' ', array_filter(array_slice($arguments, 1), is_string(...))) : '';
        }

        return preg_match('~^(?:-\S*\s+)*\'?([\w:.][\w:.-]*)~', $line, $matches) === 1 ? $matches[1] : null;
    }

    private function message(Throwable $exception, int $maxLength = 1000): string
    {
        $message = $this->scrub($exception->getMessage(), $maxLength);

        return $message === '' ? '(no message)' : $message;
    }

    /**
     * Without arguments: they are what a function was called with, passwords included.
     *
     * @return list<array{call: string, location: string}>
     */
    private function trace(Throwable $exception): array
    {
        $calls = [];
        foreach (array_slice($exception->getTrace(), 0, self::MAX_FRAMES) as $frame) {
            $class = $frame['class'] ?? null;
            $calls[] = [
                'call' => ($class === null ? '' : self::className($class) . ($frame['type'] ?? '::')) . $this->relative(self::className($frame['function'])) . '()',
                'location' => isset($frame['file']) ? $this->relative($frame['file']) . ':' . ($frame['line'] ?? 0) : '[internal]',
            ];
        }

        return $calls;
    }

    /**
     * Who called the code that failed: the site itself, or else the first one of another vendor. Libraries
     * throw many errors from the same line: without this, one failed SQL query would hide all the others.
     */
    private function caller(Throwable $exception): string
    {
        // A database that is down is one problem, whoever notices it.
        if ($exception instanceof ConnectionException) {
            return '';
        }

        $thrower = self::vendor($this->relative($exception->getFile()));
        $library = '';
        foreach ($exception->getTrace() as $frame) {
            $file = $this->relative($frame['file'] ?? '');
            // Every request and command comes from there.
            if ($file === '' || in_array(basename($file), ['index.php', 'console', 'autoload_runtime.php'], true)) {
                continue;
            }

            $vendor = self::vendor($file);
            $place = $file . ':' . ($frame['line'] ?? 0);
            if ($vendor === null) {
                return $place;
            }

            if ($library === '' && $vendor !== $thrower) {
                $library = $place;
            }
        }

        return $library;
    }

    /**
     * `doctrine` for vendor/doctrine/dbal/…; null for the site's own files.
     */
    private static function vendor(string $file): ?string
    {
        return preg_match('~(?:^|/)vendor/([^/]+)/~', str_replace('\\', '/', $file), $matches) === 1 ? $matches[1] : null;
    }

    private function location(Throwable $exception): string
    {
        return $this->relative($exception->getFile()) . ':' . $exception->getLine();
    }

    private function scrub(string $text, int $maxLength = 1000): string
    {
        // More would be cut anyway, and a message can have many megabytes.
        return $this->scrubber->scrub($this->relative(mb_strcut($text, 0, 4 * Scrubber::MAX_INPUT)), $maxLength);
    }

    /**
     * Without the path of the project, which says nothing and often holds a user name.
     */
    private function relative(string $text): string
    {
        return str_replace($this->projectDir . DIRECTORY_SEPARATOR, '', $text);
    }

    /**
     * The name of an anonymous class or closure goes on with a NUL byte and its path.
     */
    private static function className(string $name): string
    {
        return explode("\0", $name, 2)[0];
    }

    private static function fingerprint(string ...$parts): string
    {
        // Starts with a letter: PHP would turn a key of digits only into an integer.
        return 'e' . mb_substr(hash('xxh128', implode("\0", $parts)), 0, 15);
    }
}
