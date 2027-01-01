<?php

declare(strict_types=1);

namespace Tomvondracek\ErrorAlerts\Tests\Alert;

use Bolt\Entity\User;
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
        yield 'command line with a quoted value' => ["app:import --password 'my hunter2' --force", 'app:import --password *** --force'];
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
        yield 'row of PostgreSQL' => ["ERROR: null value in column \"email\" violates not-null constraint\nDETAIL: Failing row contains (5, Jan (jr.) Novak, null, \$2y\$13\$abc, +420 777 123 456).", 'ERROR: null value in column "email" violates not-null constraint DETAIL: Failing row contains (***)'];
        yield 'bcrypt hash' => ['Hash $2y$13$' . str_repeat('aB1./cD2', 7) . ' is old', 'Hash *** is old'];
        yield 'argon hash' => ['Hash $argon2id$v=19$m=65536,t=4,p=1$' . str_repeat('aB1+/', 4) . '$' . str_repeat('cD2/', 8) . ' is old', 'Hash *** is old'];
        yield 'print_r' => ['Array ( [user] => jan [password] => my [old] hunter2 [id] => 5 )', 'Array ( [user] => jan [password] => *** [id] => 5 )'];
        yield 'print_r, at the end' => ['Array ( [id] => 5 [api_token] => hunt)er2 )', 'Array ( [id] => 5 [api_token] => *** )'];
        yield 'print_r of a repeated field' => ['Array ( [password] => Array ( [first] => hunter2 [second] => hunter2 ) [id] => 5 )', 'Array ( [password] => *** [id] => 5 )'];
        yield 'var_dump' => ['array(2) { ["password"]=> string(7) "hunter2" ["id"]=> int(5) }', 'array(2) { ["password"]=> *** ["id"]=> int(5) }'];
        yield 'form field' => ['login[password]=hunter2&login[remember]=1', 'login[password]=***&login[remember]=1'];
        yield 'repeated form field' => ['user[plainPassword][first]=hunter2&id=5', 'user[plainPassword][first]=***&id=5'];
        yield 'encoded form field' => ['login%5Bpassword%5D=hunter2&id=5', 'login%5Bpassword%5D=***&id=5'];
        yield 'XML' => ['<Login><Password>my hunter2</Password><Id>5</Id></Login>', '<Login><Password>***</Password><Id>5</Id></Login>'];
        yield 'SOAP' => ['<wsse:Password Type="http://example.com/#PasswordText">hunter2</wsse:Password>', '<wsse:Password Type="http://example.com/#PasswordText">***</wsse:Password>'];
        yield 'option' => ['The option "password" with value "hunter2" is expected to be of type "int", but is of type "string".', 'The option "password" with value *** is expected to be of type "int", but is of type "string".'];
        yield 'API key in a sentence' => ['Invalid API key: abc123def456', 'Invalid API key: ***'];
        yield 'API key that was provided' => ['Incorrect API key provided: abc123def456. Check it.', 'Incorrect API key provided: ***. Check it.'];
        yield 'API key in quotes' => ['The access key "abc123def456" is not valid', 'The access key *** is not valid'];
        yield 'webhook of Slack' => ['POST https://hooks.slack.com/services/team/bot/hunter2 returned 404', 'POST https://hooks.slack.com/*** returned 404'];
        yield 'token with long and short parts' => ['/webhooks/AbCdEf-' . str_repeat('gH1', 12) . '-iJkL2/x', '/webhooks/***/x'];
        yield 'private key' => ["Can't read \"-----BEGIN RSA PRIVATE KEY-----\nProc-Type: 4\n" . str_repeat("aB1/cD2+eF3\n", 60) . '-----END RSA PRIVATE KEY-----" at all', 'Can\'t read "***" at all'];
        yield 'other names' => ['DB_PW=hunter2 userPass: hunter3 redis://cache:6379?auth=hunter4 X-Auth-Key: hunter5', 'DB_PW=*** userPass: *** redis://cache:6379?auth=*** X-Auth-Key: ***'];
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
    #[TestWith(['Invalid CSRF token.'])]
    #[TestWith(['The token has expired, please sign in with your password again.'])]
    #[TestWith(['Wrong password for user 5: 3 attempts left'])]
    #[TestWith(['The API key is missing, see 2 services'])]
    #[TestWith(['The private key could not be read: error 5'])]
    #[TestWith(['Key "x" does not exist.'])]
    #[TestWith(['Key "password" for array with keys "id, token, api_key" does not exist in "@theme/user.html.twig" at line 12.'])]
    #[TestWith(['Undefined array key "password"'])]
    #[TestWith(['Environment variable not found: "API_KEY".'])]
    #[TestWith(['The required options "password", "token" are missing.'])]
    #[TestWith(['The option "token" with value null is expected to be of type "string", but is of type "null".'])]
    #[TestWith(['Neither the property "password" nor one of the methods "password()", "getpassword()" or "__call()" exist and have public access in class "' . User::class . '" in "page.twig" at line 3.'])]
    #[TestWith(['Some mandatory parameters are missing ("token") to generate a URL for route "bolt_reset_password".'])]
    #[TestWith(['No route found for "GET https://example.com/api/key": Method Not Allowed (Allow: POST)'])]
    #[TestWith(['App\Login::check(): Argument #1 ($password) must be of type string, null given, called in src/Login.php on line 5'])]
    #[TestWith(['Typed property App\Entity\User::$token must not be accessed before initialization'])]
    #[TestWith(["An exception occurred while executing a query: SQLSTATE[42S22]: Column not found: 1054 Unknown column 'u0_.password' in 'field list'"])]
    #[TestWith(['Integrity constraint violation: 1452 Cannot add or update a child row: a foreign key constraint fails (`bolt_field`, CONSTRAINT `FK_4A2EBBE584A0A3ED` FOREIGN KEY (`content_id`) REFERENCES `bolt_content` (`id`))'])]
    #[TestWith(['<label for="password">Password</label><input type="password" name="password"> is not valid HTML'])]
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
     * A long text is cut before it is checked, and half of a secret looks like nothing. It can be seen when the
     * rest gets shorter, like the indentation here.
     */
    #[TestWith(['jan.novak@example.com'])]
    #[TestWith(['mysql://bolt:jan,novak@db/bolt'])]
    #[TestWith(['password="jan novak jan novak" x'])]
    #[TestWith(["{'token' => 'jan novak'}"])]
    #[TestWith(["--password 'jan novak' x"])]
    #[TestWith(["Duplicate entry 'jan novak jan' for key 'name'"])]
    #[TestWith(['Key (name)=(jan novak jan) already exists.'])]
    #[TestWith(['Failing row contains (5, jan novak, jan).'])]
    #[TestWith(['[password] => jan novak jan [id] => 5'])]
    #[TestWith(['<password>jan novak jan</password>'])]
    #[TestWith(['The option "token" with value "jan novak jan" is wrong'])]
    #[TestWith(['Authorization: "Basic jan novak"'])]
    #[TestWith(['-----BEGIN PRIVATE KEY----- jan/novak+jan novak/jan+novak -----END PRIVATE KEY-----'])]
    #[TestWith(['{"a":"5,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,55,5","dsn":"mysql://bolt:jan,novak@db/bolt"}'])]
    #[TestWith(['{"a":"jan1NOVAKjan1NOVAKjan1NOVAKjan1NOVAK","b":5}'])]
    public function testASecretIsNotCutInHalf(string $text): void
    {
        for ($kept = 0; $kept <= mb_strlen($text); ++$kept) {
            $scrubbed = (new Scrubber())->scrub('Response:' . str_repeat(' ', Scrubber::MAX_INPUT - 9 - $kept) . $text . str_repeat(' and more', 100));

            self::assertStringStartsWith('Response:', $scrubbed);
            self::assertDoesNotMatchRegularExpression('~jan|nov~i', $scrubbed, sprintf('cut after %d characters', $kept));
        }
    }

    /**
     * Without a space to cut at, the message still says what it is about.
     */
    public function testALongTextWithoutSpacesIsNotLost(): void
    {
        $text = (new Scrubber())->scrub('{"error":"Broken","ids":[' . str_repeat('5,', 10_000) . ']}');

        self::assertStringStartsWith('{"error":"Broken","ids":[5,5,', $text);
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
    #[TestWith(['Failing row contains ('])]
    #[TestWith(['Failing row contains (a) '])]
    #[TestWith(['-----BEGIN A-----'])]
    #[TestWith(['-----BEGIN '])]
    #[TestWith(['$2y$'])]
    #[TestWith(['$2y$aaaaaaaaaaaaaaaaaaaaaaaa '])]
    #[TestWith(['hooks.slack.com/'])]
    #[TestWith(['[password] => '])]
    #[TestWith(['[password] => ['])]
    #[TestWith(['[password] => a [a '])]
    #[TestWith(['[password]=a'])]
    #[TestWith(['[password][a][a'])]
    #[TestWith(['password%5D%5Ba'])]
    #[TestWith(['<password>'])]
    #[TestWith(['<password a'])]
    #[TestWith(['<a-password-a-'])]
    #[TestWith(['<passwordpassword'])]
    #[TestWith(['password" with value "'])]
    #[TestWith(['password" with value '])]
    #[TestWith(['API key '])]
    #[TestWith(['API key: "'])]
    #[TestWith(['API key a'])]
    #[TestWith(['API key provided: a1'])]
    #[TestWith(['auth_key-'])]
    #[TestWith(["--pass '"])]
    #[TestWith(['authorization: "'])]
    #[TestWith(['a-A1'])]
    #[TestWith([','])]
    #[TestWith(['a,'])]
    public function testIsFastWithAnyText(string $part): void
    {
        $before = (string) ini_get('pcre.jit');

        try {
            // Some servers have no JIT, or not enough memory for it.
            foreach (['1', '0'] as $jit) {
                ini_set('pcre.jit', $jit);
                $start = hrtime(true);
                $text = (new Scrubber())->scrub(str_repeat($part, 100_000));

                self::assertNotSame('', $text);
                self::assertStringNotContainsString('withheld', $text);
                self::assertLessThan(0.5, (hrtime(true) - $start) / 1e9);
            }
        } finally {
            ini_set('pcre.jit', $before);
        }
    }
}
