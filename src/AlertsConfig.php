<?php

declare(strict_types=1);

namespace Tomvondracek\ErrorAlerts;

use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Exception\ExceptionInterface;
use Tomvondracek\ErrorAlerts\Exception\InvalidConfigurationException;

/**
 * Typed, validated view of `config/extensions/tomvondracek-erroralerts.yaml`.
 *
 * A missing or empty value means the default; a value of the wrong type or an unknown key is a
 * configuration error, so a typo can't go unnoticed.
 */
final readonly class AlertsConfig
{
    public const DEFAULT_REPEAT_AFTER = 60;
    public const DEFAULT_MAX_PER_HOUR = 10;
    public const DEFAULT_SUBJECT = '[Bolt Error for {name}]: {title}';
    private const SUBJECT_PLACEHOLDERS = ['{name}', '{host}', '{title}'];
    private const KEYS = ['enabled', 'to', 'from', 'subject', 'template', 'repeat_after', 'max_per_hour'];

    /**
     * @param list<Address> $to
     */
    private function __construct(
        public bool $enabled,
        public array $to,
        /** Null = the sender of Bolt's password reset emails. */
        public ?Address $from,
        public string $subject,
        /** Twig template; null = the one of the extension. */
        public ?string $template,
        /** Minutes. */
        public int $repeatAfter,
        public int $maxPerHour,
    ) {
    }

    /**
     * @param array<array-key, mixed> $config raw (possibly partial) YAML config
     *
     * @throws InvalidConfigurationException for unknown keys and invalid values
     */
    public static function fromArray(array $config): self
    {
        $unknown = array_diff(array_map(strval(...), array_keys($config)), self::KEYS);
        if ($unknown !== []) {
            throw new InvalidConfigurationException(sprintf(
                'Unknown Error Alerts config key(s) "%s"; the known ones are "%s". Check config/extensions/%s.yaml.',
                implode('", "', $unknown),
                implode('", "', self::KEYS),
                AlertsConfigLoader::CONFIG_BASENAME
            ));
        }

        $enabled = $config['enabled'] ?? true;
        if (! is_bool($enabled)) {
            throw self::invalid('enabled', 'true or false', $enabled);
        }

        return new self(
            enabled: $enabled,
            to: self::recipients($config['to'] ?? []),
            from: in_array($config['from'] ?? null, [null, ''], true) ? null : self::address('from', $config['from']),
            subject: self::subject($config['subject'] ?? null),
            template: self::string('template', $config['template'] ?? null),
            repeatAfter: self::integer('repeat_after', $config['repeat_after'] ?? self::DEFAULT_REPEAT_AFTER, 1, 1440),
            maxPerHour: self::integer('max_per_hour', $config['max_per_hour'] ?? self::DEFAULT_MAX_PER_HOUR, 1, 60),
        );
    }

    /**
     * @return list<Address>
     */
    private static function recipients(mixed $value): array
    {
        return array_map(
            static fn (mixed $address): Address => self::address('to', $address),
            array_values(is_array($value) ? $value : array_filter([$value], static fn (mixed $address): bool => $address !== ''))
        );
    }

    /**
     * `info@example.com` or `Name <info@example.com>`.
     */
    private static function address(string $key, mixed $value): Address
    {
        if (is_string($value)) {
            try {
                return Address::create($value);
            } catch (ExceptionInterface) {
                // Reported below, with the name of the key.
            }
        }

        throw self::invalid($key, 'an email address' . ($key === 'to' ? ' or a list of them' : ''), $value);
    }

    private static function subject(mixed $value): string
    {
        $subject = self::string('subject', $value) ?? self::DEFAULT_SUBJECT;
        preg_match_all('~\{\w*}~', $subject, $matches);
        if (array_diff($matches[0], self::SUBJECT_PLACEHOLDERS) !== []) {
            throw self::invalid('subject', 'a text with no other placeholders than ' . implode(', ', self::SUBJECT_PLACEHOLDERS), $value);
        }

        return $subject;
    }

    /**
     * On one line; null when it is empty.
     */
    private static function string(string $key, mixed $value): ?string
    {
        if ($value !== null && ! is_string($value)) {
            throw self::invalid($key, 'a text', $value);
        }

        $string = mb_trim((string) preg_replace('~\s+~u', ' ', (string) $value));

        return $string === '' ? null : $string;
    }

    private static function integer(string $key, mixed $value, int $min, int $max): int
    {
        if (! is_int($value) || $value < $min || $value > $max) {
            throw self::invalid($key, sprintf('a whole number from %d to %d', $min, $max), $value);
        }

        return $value;
    }

    private static function invalid(string $key, string $expected, mixed $value): InvalidConfigurationException
    {
        return new InvalidConfigurationException(sprintf(
            'The Error Alerts `%s` must be %s, %s given. Check config/extensions/%s.yaml.',
            $key,
            $expected,
            is_scalar($value) ? var_export($value, true) : get_debug_type($value),
            AlertsConfigLoader::CONFIG_BASENAME
        ));
    }
}
