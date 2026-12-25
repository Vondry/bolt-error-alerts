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
     * In this order: the later ones must not see half of what an earlier one masks. All of them run
     * in linear time.
     */
    private const RULES = [
        // user:password@ in a DSN or URL, up to the last @: the password may contain one.
        '~\b([a-z][a-z0-9+.-]{1,20}://)[^\s"\'<>]*@~iu' => '$1' . self::MASK . '@',
        // The query string of a URL.
        '~\b(https?://[^\s?"\'<>]+)\?[^\s"\'<>]+~iu' => '$1?' . self::MASK,
        // Authorization headers, whatever the scheme.
        '~\b(authorization["\']?\s{0,3}(?:=>|=|:)\s{0,3})("(?:[^"\\\\]|\\\\.)*+"|\'(?:[^\'\\\\]|\\\\.)*+\'|digest\s.*|(?:[\w-]{1,30}\s+)?[^\s,;"\']+)~iu' => '$1' . self::MASK,
        '~\b(Bearer|Basic)\s+[\w.+/=\~-]{8,}~iu' => '$1 ' . self::MASK,
        // Command lines: --password x, '--password' 'x', mysql -px, curl -u user:x.
        '~(\s[\'"]?--?(?:[\w-]{0,30}-)?(?:password|passwd|pass|token|secret|api-?key)(?:[\'"]\s+(?=[\'"])|\s+(?![\'"-])))(\'[^\']*\'|"[^"]*"|\S+)~iu' => '$1' . self::MASK,
        '~\b((?:mysql|mariadb)[\w-]{0,20}[\'"]?\s(?:[^\s]{1,100}\s){0,20}[\'"]?-p)(?=[^\s\'"])[^\s\'"]+~iu' => '$1' . self::MASK,
        '~(\s[\'"]?(?:-u|--user)[\'"]?\s+[\'"]?[^\s:\'"]{1,100}:)[^\s\'"]+~iu' => '$1' . self::MASK,
        // password=…, "api_key": "…", token => '…', also in JSON inside of JSON; not Token::method(), nor
        // MySQL's "(using password: YES)".
        '~((?:passw(?:or)?d|(?<![a-z])pass(?![a-z])|pwd|passphrase|secret|token|api[_-]?key|access[_-]?key|private[_-]?key|cookie|sess(?:ion)?[_-]?id|signature)[\w-]{0,30}\\\\{0,3}["\']?\s{0,3}(?:=>|=|:(?!:))\s{0,3})(?!(?:YES|NO)\))("(?:[^"\\\\]|\\\\.)*+"|\'(?:[^\'\\\\]|\\\\.)*+\'|\\\\{1,3}["\'][^"\'\\\\]*+(?:\\\\{1,3}["\'])?|[^\s&]+?(?=[)\]}.,;:"\']{0,5}(?:[\s&]|$)))~iu' => '$1' . self::MASK,
        // Values of a unique column: a name, an address, a phone number.
        '~(Duplicate entry |Incorrect [\w ]{1,20} value: )\'.*?\'(?= for )~iu' => '$1\'' . self::MASK . '\'',
        '~(Key \([^)]{1,100}\)=)\(.*?\)(?= (?:already|is|conflicts))~iu' => '$1(' . self::MASK . ')',
        // JSON Web Tokens, and keys with a well-known prefix.
        '~\beyJ[\w-]+\.[\w-]+(?:\.[\w-]*)?~u' => self::MASK,
        '~\b(?:(?:sk|pk|rk|gh[a-z]|glpat|xox[a-z])[_-][\w-]{16,}|AKIA[A-Z0-9]{16}|AIza[\w-]{30,}|SG\.[\w-]{16,}\.[\w-]{16,})~u' => self::MASK,
        // UUIDs, which are used as tokens as well.
        '~\b[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\b~i' => self::MASK,
        // Anything long and random: hashes, tokens of password reset links, session ids.
        '~(?<![A-Za-z0-9_])(?=[A-Za-z_]*\d)(?=[0-9_]*[A-Za-z])[A-Za-z0-9_]{32,}+~' => self::MASK,
        '~(?<![\w-])(?=[\w-]*\d)(?=[\w-]*[A-Z])(?=[\w-]*[a-z])[\w-]{32,}+~' => self::MASK,
        // Card numbers.
        '~(?<![\w.-])\d(?:[ -]?\d){12,18}(?![\w-])~' => self::MASK,
        // Email addresses, also in a URL.
        '~(?<![\w.+-])[\w.+-]++(?:@|%40)[\w-]+(?:\.[\w-]+)+~iu' => self::MASK . '@' . self::MASK,
    ];

    public function scrub(string $text, int $maxLength = 1000): string
    {
        $text = mb_substr(mb_scrub(mb_strcut($text, 0, 4 * self::MAX_INPUT, 'UTF-8'), 'UTF-8'), 0, self::MAX_INPUT, 'UTF-8');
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
}
