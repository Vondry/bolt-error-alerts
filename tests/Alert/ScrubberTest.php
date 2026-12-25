<?php

declare(strict_types=1);

namespace Tomvondracek\ErrorAlerts\Tests\Alert;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Tomvondracek\ErrorAlerts\Alert\Scrubber;

final class ScrubberTest extends TestCase
{
    #[DataProvider('secrets')]
    public function testMasksSecrets(string $text, string $expected): void
    {
        self::assertSame($expected, (new Scrubber())->scrub($text));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function secrets(): iterable
    {
        yield 'DSN' => ['Can\'t use smtp://user:pa55@mail.example.com:587', 'Can\'t use smtp://***@mail.example.com:587'];
        yield 'DSN with special characters in the password' => ['mysql://web:a@b/c+d,e@127.0.0.1/db failed', 'mysql://***@127.0.0.1/db failed'];
        yield 'DSN with an address as the user' => ['smtp://info@example.com:x@smtp.example.com', 'smtp://***@smtp.example.com'];
        yield 'query string' => ['GET https://api.example.com/v1?user=1&sig=abc returned 500', 'GET https://api.example.com/v1?*** returned 500'];
        yield 'authorization header' => ['Sent Authorization: Bearer abc.def-ghi_jkl', 'Sent Authorization: ***'];
        yield 'bearer token' => ['with Bearer abc.def-ghi_jkl', 'with Bearer ***'];
        yield 'parameter' => ['password=hunter2&next=1', 'password=***&next=1'];
        yield 'environment variable' => ['MAILER_PASSWORD: hunter2 is wrong', 'MAILER_PASSWORD: *** is wrong'];
        yield 'short name' => ['DB_PASS=hunter2 pass: x "pass": "y z"', 'DB_PASS=*** pass: *** "pass": ***'];
        yield 'session cookie' => ['PHPSESSID=abc123', 'PHPSESSID=***'];
        yield 'UUID' => ['/invite/3f2504e0-4f89-41d3-9a0c-0305e82c3301/x', '/invite/***/x'];
        // Generated, or secret scanners would report these lines.
        yield 'key of AWS' => ['Key AKIA' . str_repeat('A1', 8) . ' failed', 'Key *** failed'];
        yield 'key of GitLab' => ['Key glpat-' . str_repeat('a1', 10) . ' failed', 'Key *** failed'];
        yield 'key of Google' => ['Key AIza' . str_repeat('a-', 17) . 'a failed', 'Key *** failed'];
        yield 'JSON' => ['{"api_key": "a \"b\" c", "id": 5}', '{"api_key": ***, "id": 5}'];
        yield 'PHP array' => ["['client_secret' => 'a b c', 'id' => 5]", "['client_secret' => ***, 'id' => 5]"];
        yield 'encoded email address' => ['GET https://api.example.com/users/jan.novak%40example.com', 'GET https://api.example.com/users/***@***'];
        yield 'authorization with another scheme' => ['Authorization: Token abc123def', 'Authorization: ***'];
        yield 'digest authorization' => ['Authorization: Digest username="jan", response="abc"', 'Authorization: ***'];
        yield 'JSON in JSON' => ['{\"password\":\"hunter2\",\"id\":5}', '{\"password\":***,\"id\":5}'];
        yield 'command line' => ['app:import --password hunter2 --force', 'app:import --password *** --force'];
        yield 'quoted command line' => ["The command \"'mysql' '--password' 'hunter2'\" failed", "The command \"'mysql' '--password' ***\" failed"];
        yield 'mysqldump' => ['mysqldump -u root -phunter2 shop', 'mysqldump -u root -p*** shop'];
        yield 'curl' => ['curl -u admin:hunter2 https://example.com', 'curl -u admin:*** https://example.com'];
        yield 'separators in a password' => ['(password=hunt,er;)2) next', '(password=***) next'];
        yield 'token with dashes' => ['/invite/aB3-dE6_gH9-jK2_mN5-pQ8_sT1-vW4_yZ', '/invite/***'];
        yield 'duplicate entry' => ["Duplicate entry 'Jan Novak-1985-04-12' for key 'name'", "Duplicate entry '***' for key 'name'"];
        yield 'duplicate key of PostgreSQL' => ['Key (name)=(Jan (jr.) Novak) already exists.', 'Key (name)=(***) already exists.'];
        yield 'card number' => ['Card 4111 1111 1111 1111 was declined', 'Card *** was declined'];
        yield 'JSON Web Token' => ['Invalid eyJhbGciOi.eyJzdWIi.SflKxw', 'Invalid ***'];
        yield 'key with a known prefix' => ['Key sk-ant-api03-abcdefghij is invalid', 'Key *** is invalid'];
        yield 'hash' => ['Session 5f4dcc3b5aa765d61d8327deb882cf99 expired', 'Session *** expired'];
        yield 'token of a password reset' => ['/reset/ZxNdUIyLT8zxpUIFTrvhpZ7vDMLeZ1ajvSdtMKYy', '/reset/***'];
        yield 'email address' => ['No answer from jan.novak+x@mail.example.com.', 'No answer from ***@***.'];
    }

    /**
     * What a developer needs to find the error.
     */
    #[TestWith(['Call to undefined method App\Security\Token::getFoo()'])]
    #[TestWith(['Call to a member function getValue() on null'])]
    #[TestWith(['3 tests passed: compass=north, passenger: Jan'])]
    #[TestWith(["SQLSTATE[HY000] [1045] Access denied for user 'web'@'localhost' (using password: YES)"])]
    #[TestWith(['Option "--token" does not exist.'])]
    #[TestWith(['/cs/clanky/jak-jsme-v-roce-2026-stavili-novou-halu-pro-minibagry'])]
    #[TestWith(['Order 1532 of 2026-12-25 14:32:07 failed after 30001 ms on 127.0.0.1:3306'])]
    #[TestWith(['Unexpected token "punctuation" of value "}" in "page.twig" at line 5.'])]
    #[TestWith(['Variable "record" does not exist in "a-long-name-of-a-template-without-digits.twig".'])]
    #[TestWith(['Příliš žluťoučký kůň: ?string given'])]
    public function testLeavesTheRest(string $text): void
    {
        self::assertSame($text, (new Scrubber())->scrub($text));
    }

    /**
     * An error message can't fake lines of the email, or turn its text around.
     */
    public function testIsOneLineOfValidText(): void
    {
        self::assertSame(
            'Failed Subject: x a b c?',
            (new Scrubber())->scrub(" Failed\r\nSubject: x\0a\u{202E}b\u{2028}c\xFF")
        );
    }

    public function testIsShort(): void
    {
        self::assertSame('ab…', (new Scrubber())->scrub('abcd', 3));
        self::assertSame('abc', (new Scrubber())->scrub('abc', 3));
        self::assertSame(1000, mb_strlen((new Scrubber())->scrub(str_repeat('ž ', 2_000_000))));
    }

    /**
     * Rather no message than one with a password in it.
     */
    public function testWithholdsATextThatCannotBeChecked(): void
    {
        $limits = [
            'pcre.jit' => '0',
            'pcre.backtrack_limit' => '1',
        ];
        $before = array_map(static fn (string $name): string => (string) ini_get($name), array_combine(array_keys($limits), array_keys($limits)));

        try {
            array_walk($limits, static fn (string $value, string $name): string|false => ini_set($name, $value));
            $text = (new Scrubber())->scrub('The password=hunter2 is wrong');
        } finally {
            array_walk($before, static fn (string $value, string $name): string|false => ini_set($name, $value));
        }

        self::assertSame('(message withheld: it could not be checked for secrets)', $text);
    }

    /**
     * Texts made to slow down the rules: a visitor may choose them.
     */
    #[TestWith(['a'])]
    #[TestWith(['a1'])]
    #[TestWith(['a@'])]
    #[TestWith(['a://'])]
    #[TestWith(['token'])]
    #[TestWith(['token="\\'])]
    #[TestWith(['eyJa.'])]
    #[TestWith(['Basic '])]
    #[TestWith(['password=)'])]
    #[TestWith(["Duplicate entry '"])]
    #[TestWith(['Key (a)=('])]
    #[TestWith(['mysql a '])]
    #[TestWith(['4-'])]
    #[TestWith(['a%40'])]
    public function testIsFastWithAnyText(string $part): void
    {
        $start = hrtime(true);
        $text = (new Scrubber())->scrub(str_repeat($part, 100_000));

        self::assertNotSame('', $text);
        self::assertLessThan(0.5, (hrtime(true) - $start) / 1e9);
    }
}
