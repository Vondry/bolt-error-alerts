<?php

declare(strict_types=1);

namespace Tomvondracek\ErrorAlerts\Alert;

/**
 * Makes text from error messages and requests safe to send: one line of valid UTF-8, without
 * secrets and email addresses, and not too long. It rather masks too much than too little; the full
 * error is in the log on the server.
 */
final readonly class Scrubber
{
    public const MASK = '***';

    /**
     * Characters that are read of a text: a message may have many megabytes.
     */
    public const MAX_INPUT = 4000;

    /**
     * The longest word that is left out where a long text is cut. A longer one is no word, but text without
     * spaces, such as JSON.
     */
    private const MAX_WORD = 500;

    /**
     * What a secret is called. Followed by up to 30 more characters: `password_repeat`, `token-id`.
     */
    private const NAME = '(?:passw(?:or)?d|(?<![a-z])pass(?![a-z])|(?-i:(?<=[a-z])Pass(?![a-z]))|(?<![a-z])pw(?![a-z])|pwd|passphrase|secret|token'
        . '|(?:api|access|private|auth)[ _-]?key|(?<![a-z])auth(?==)|cookie|sess(?:ion)?[_-]?id|signature)[\w-]{0,30}';

    /**
     * In quotes. Without the second one, the text was cut there.
     */
    private const QUOTED = '"(?:[^"\\\\]|\\\\.)*+(?:"|$)|\'(?:[^\'\\\\]|\\\\.)*+(?:\'|$)';

    /**
     * In this order: the later ones must not see half of what an earlier one masks. All of them run
     * in linear time.
     */
    private const RULES = [
        // Keys in the PEM format, whatever is around them.
        '~-----BEGIN [A-Z0-9 ]{1,40}-----.*?(?:-----END [A-Z0-9 ]{1,40}-----|$)~u' => self::MASK,
        // user:password@ in a DSN or URL, up to the last @: the password may contain one.
        '~\b([a-z][a-z0-9+.-]{1,20}://)[^\s"\'<>]*@~iu' => '$1' . self::MASK . '@',
        // The same, cut before the @.
        '~(://[^\s"\'<>/@:]{0,100}:)[^\s"\'<>@…]*+…$~u' => '$1' . self::MASK,
        // Its path is the secret.
        '~\b(hooks\.slack\.com/)[^\s"\'<>]+~iu' => '$1' . self::MASK,
        // The query string of a URL.
        '~\b(https?://[^\s?"\'<>]+)\?[^\s"\'<>]+~iu' => '$1?' . self::MASK,
        // Authorization headers, whatever the scheme.
        '~\b(authorization["\']?\s{0,3}(?:=>|=|:)\s{0,3})(' . self::QUOTED . '|digest\s.*|(?:[\w-]{1,30}\s+)?[^\s,;"\']+)~iu' => '$1' . self::MASK,
        '~\b(Bearer|Basic)\s+[\w.+/=\~-]{8,}~iu' => '$1 ' . self::MASK,
        // Command lines: --password x, '--password' 'x', mysql -px, curl -u user:x.
        '~(\s[\'"]?--?(?:[\w-]{0,30}-)?(?:password|passwd|pass|token|secret|api-?key)(?:[\'"]\s+(?=[\'"])|\s+(?!-)))(\'[^\']*(?:\'|$)|"[^"]*(?:"|$)|\S+)~iu' => '$1' . self::MASK,
        '~\b((?:mysql|mariadb)[\w-]{0,20}[\'"]?\s(?:[^\s]{1,100}\s){0,20}[\'"]?-p)(?=[^\s\'"])[^\s\'"]+~iu' => '$1' . self::MASK,
        '~(\s[\'"]?(?:-u|--user)[\'"]?\s+[\'"]?[^\s:\'"]{1,100}:)[^\s\'"]+~iu' => '$1' . self::MASK,
        // print_r() and var_dump(): [password] => x, up to the next key or the end of the array.
        '~(' . self::NAME . '["\']?\]\s?=>\s)(?:Array \(.*?(?:\s\)|$)|.*?(?=\s\[[^\]]{0,50}\]\s?=>|\s[)}]|$))~iu' => '$1' . self::MASK,
        // Fields of a form: login[password]=x, also encoded.
        '~(' . self::NAME . '(?:\]|%5D)(?:(?:\[|%5B)[\w-]{0,30}(?:\]|%5D)){0,3}\s?=(?!>)\s?)(' . self::QUOTED . '|[^\s&]+)~iu' => '$1' . self::MASK,
        // XML: <ns:password>x</ns:password>.
        '~(<(?:[\w.-]{1,40}:)?[\w.-]{0,40}' . self::NAME . '(?:\s[^<>]{0,200})?>)[^<]+~iu' => '$1' . self::MASK,
        // Sentences: the option "token" with value "x", API key provided: x, API key "x".
        '~(' . self::NAME . '["\']?\s(?:with value|provided:)\s)(?!(?:null|true|false|array)\b)(' . self::QUOTED . '|\S+?(?=[).,;:]{0,3}(?:\s|$)))~iu' => '$1' . self::MASK,
        '~\b((?:api|access|private|secret|auth) key\s)(?!/)(?=["\']?[^\s"\']*\d)("[^\s"]{8,}"|\'[^\s\']{8,}\'|[^\s"\']{8,}?(?=[).,;:]{0,3}(?:\s|$)))~iu' => '$1' . self::MASK,
        // password=…, "api_key": "…", token => '…', also in JSON inside of JSON; not Token::method(), nor
        // MySQL's "(using password: YES)".
        '~(' . self::NAME . '\\\\{0,3}["\']?\s{0,3}(?:=>|=|:(?!:))\s{0,3})(?!(?:YES|NO)\))(' . self::QUOTED . '|\\\\{1,3}["\'][^"\'\\\\]*+(?:\\\\{1,3}["\'])?|[^\s&]+?(?=[)\]}.,;:"\']{0,5}(?:[\s&]|$)))~iu' => '$1' . self::MASK,
        // Values of a unique column, or a whole row of PostgreSQL: a name, an address, a phone number.
        '~(Duplicate entry |Incorrect [\w ]{1,20} value: )\'.*?(?:\'(?= for )|$)~iu' => '$1\'' . self::MASK . '\'',
        '~(Key \([^)]{1,100}\)=)\(.*?(?:\)(?= (?:already|is|conflicts))|$)~iu' => '$1(' . self::MASK . ')',
        '~(Failing row contains )\(.*~iu' => '$1(' . self::MASK . ')',
        // Hashes of passwords: bcrypt, Argon2 and crypt().
        '~\$(?:2[abxy]|argon2id?|[156])\$[\w./$=,+-]{20,}~u' => self::MASK,
        // JSON Web Tokens, and keys with a well-known prefix.
        '~\beyJ[\w-]+\.[\w-]+(?:\.[\w-]*)?~u' => self::MASK,
        '~\b(?:(?:sk|pk|rk|gh[a-z]|glpat|xox[a-z])[_-][\w-]{16,}|AKIA[A-Z0-9]{16}|AIza[\w-]{30,}|SG\.[\w-]{16,}\.[\w-]{16,})~u' => self::MASK,
        // UUIDs, which are used as tokens as well.
        '~\b[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\b~i' => self::MASK,
        // Anything long and random: hashes, tokens of password reset links, session ids.
        '~(?<![\w-])(?=[\w-]*\d)(?=[\w-]*[A-Z])(?=[\w-]*[a-z])[\w-]{32,}+~' => self::MASK,
        '~(?<![A-Za-z0-9_])(?=[A-Za-z_]*\d)(?=[0-9_]*[A-Za-z])[A-Za-z0-9_]{32,}+~' => self::MASK,
        // Card numbers.
        '~(?<![\w.-])\d(?:[ -]?\d){12,18}(?![\w-])~' => self::MASK,
        // Email addresses, also in a URL.
        '~(?<![\w.+-])[\w.+-]++(?:@|%40)[\w-]+(?:\.[\w-]+)+~iu' => self::MASK . '@' . self::MASK,
    ];

    public function scrub(string $text, int $maxLength = 1000): string
    {
        $text = self::shorten($text);
        // Line breaks could fake lines of the email; invisible and right-to-left marks its content.
        $text = preg_replace('~[\s\p{C}]+~u', ' ', $text);
        if ($text !== null) {
            $text = preg_replace(array_keys(self::RULES), array_values(self::RULES), $text);
        }

        if ($text === null) {
            return '(message withheld: it could not be checked for secrets)';
        }

        $text = mb_trim($text);

        return mb_strlen($text) > $maxLength ? mb_substr($text, 0, $maxLength - 1) . '…' : $text;
    }

    /**
     * As much of a text as is read, as valid UTF-8. Without the word that the cut would go through: no rule
     * knows half of a secret.
     */
    public static function shorten(string $text): string
    {
        $bytes = 4 * self::MAX_INPUT;
        $short = mb_scrub(mb_strcut($text, 0, $bytes, 'UTF-8'), 'UTF-8');
        if (mb_strlen($text, '8bit') <= $bytes && mb_strlen($short, 'UTF-8') <= self::MAX_INPUT) {
            return $short;
        }

        $short = mb_substr($short, 0, self::MAX_INPUT - 1, 'UTF-8');
        $reversed = strrev($short);
        $word = strcspn($reversed, " \t\r\n");
        if ($word > self::MAX_WORD) {
            $word = strcspn($reversed, " \t\r\n\"'<>,;&=:()[]{}|");
        }

        return mb_strcut($short, 0, mb_strlen($short, '8bit') - $word, 'UTF-8') . '…';
    }
}
