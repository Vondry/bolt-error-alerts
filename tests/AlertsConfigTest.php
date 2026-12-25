<?php

declare(strict_types=1);

namespace Tomvondracek\ErrorAlerts\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mime\Address;
use Tomvondracek\ErrorAlerts\AlertsConfig;
use Tomvondracek\ErrorAlerts\Exception\InvalidConfigurationException;

final class AlertsConfigTest extends TestCase
{
    public function testDefaults(): void
    {
        foreach ([
            [],
            [
                'enabled' => null,
                'to' => null,
                'from' => null,
                'repeat_after' => null,
                'max_per_hour' => null,
            ],
            [
                'to' => '',
                'from' => '',
                'subject' => ' ',
                'template' => '',
            ],
        ] as $raw) {
            $config = AlertsConfig::fromArray($raw);

            self::assertTrue($config->enabled);
            self::assertSame([], $config->to);
            self::assertNull($config->from);
            self::assertSame('[Bolt Error for {name}]: {title}', $config->subject);
            self::assertNull($config->template);
            self::assertSame(60, $config->repeatAfter);
            self::assertSame(10, $config->maxPerHour);
        }
    }

    public function testValues(): void
    {
        $config = AlertsConfig::fromArray([
            'enabled' => false,
            'to' => ['admin@example.com', 'Agency <support@example.com>'],
            'from' => 'Site <site@example.com>',
            'subject' => "{host}:\n {title}",
            'template' => '@theme/emails/error.html.twig',
            'repeat_after' => 1440,
            'max_per_hour' => 1,
        ]);

        self::assertFalse($config->enabled);
        self::assertEquals([new Address('admin@example.com'), new Address('support@example.com', 'Agency')], $config->to);
        self::assertEquals(new Address('site@example.com', 'Site'), $config->from);
        self::assertSame('{host}: {title}', $config->subject, 'one line');
        self::assertSame('@theme/emails/error.html.twig', $config->template);
        self::assertSame(1440, $config->repeatAfter);
        self::assertSame(1, $config->maxPerHour);
    }

    public function testOneRecipientNeedsNoList(): void
    {
        self::assertEquals([new Address('admin@example.com')], AlertsConfig::fromArray([
            'to' => 'admin@example.com',
        ])->to);
    }

    /**
     * @param array<string, mixed> $config
     */
    #[DataProvider('invalidValues')]
    public function testAMistakeIsNamed(array $config, string $message): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage($message);

        AlertsConfig::fromArray($config);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function invalidValues(): iterable
    {
        yield 'unknown key' => [['too' => 'admin@example.com'], 'Unknown Error Alerts config key(s) "too"'];
        yield 'enabled' => [['enabled' => 'yes'], "`enabled` must be true or false, 'yes' given"];
        yield 'to is no address' => [['to' => ['admin']], "`to` must be an email address or a list of them, 'admin' given"];
        yield 'to is a map' => [['to' => [['admin@example.com']]], '`to` must be an email address or a list of them, array given'];
        yield 'two addresses in one' => [['to' => 'a@example.com, b@example.com'], '`to` must be an email address'];
        yield 'header injection' => [['to' => "a@example.com\r\nBcc: b@example.com"], '`to` must be an email address'];
        yield 'from' => [['from' => 5], '`from` must be an email address, 5 given'];
        yield 'subject' => [['subject' => ['x']], '`subject` must be a text, array given'];
        yield 'unknown placeholder' => [['subject' => '{titel}'], "`subject` must be a text with no other placeholders than {name}, {host}, {title}, '{titel}' given"];
        yield 'template' => [['template' => true], '`template` must be a text, true given'];
        yield 'repeat_after is text' => [['repeat_after' => '1h'], "`repeat_after` must be a whole number from 1 to 1440, '1h' given"];
        yield 'repeat_after is off' => [['repeat_after' => 0], '`repeat_after` must be a whole number from 1 to 1440, 0 given'];
        yield 'max_per_hour' => [['max_per_hour' => 61], '`max_per_hour` must be a whole number from 1 to 60, 61 given'];
    }
}
