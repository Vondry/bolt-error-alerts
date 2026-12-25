<?php

declare(strict_types=1);

namespace Tomvondracek\ErrorAlerts\Tests\Docker;

use RuntimeException;

/**
 * An email as an email client reads it.
 */
final readonly class ReceivedEmail
{
    private function __construct(
        /** @var array<string, string> */
        private array $headers,
        public string $text,
        public string $html,
    ) {
    }

    public static function fromSource(string $source): self
    {
        [$header, $body] = self::split($source);
        $headers = self::headers($header);
        if (preg_match('~^multipart/alternative;.*\bboundary="?([^";]+)~i', $headers['content-type'] ?? '', $matches) !== 1) {
            throw new RuntimeException('This email has no text and HTML version: ' . $source);
        }

        $parts = [];
        // Before the first boundary and after the last one is nothing.
        foreach (array_slice(explode('--' . $matches[1], $body), 1, -1) as $part) {
            [$partHeader, $content] = self::split(mb_ltrim($part, "\r\n"));
            $partHeaders = self::headers($partHeader);
            $type = explode(';', $partHeaders['content-type'] ?? '')[0];
            $parts[$type] = str_replace("\r\n", "\n", match (mb_strtolower($partHeaders['content-transfer-encoding'] ?? '')) {
                'quoted-printable' => quoted_printable_decode($content),
                'base64' => (string) base64_decode($content, true),
                default => $content,
            });
        }

        return new self($headers, $parts['text/plain'] ?? '', $parts['text/html'] ?? '');
    }

    public function header(string $name): string
    {
        return $this->headers[mb_strtolower($name)] ?? '';
    }

    /**
     * Everything that is readable in it.
     */
    public function content(): string
    {
        return implode("\n", [...$this->headers, $this->text, html_entity_decode(strip_tags($this->html)), $this->html]);
    }

    /**
     * @return array{string, string} header and body
     */
    private static function split(string $source): array
    {
        $parts = explode("\r\n\r\n", $source, 2);

        return [$parts[0], $parts[1] ?? ''];
    }

    /**
     * @return array<string, string> by name in lower case
     */
    private static function headers(string $header): array
    {
        $headers = [];
        foreach ((array) iconv_mime_decode_headers($header, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8') as $name => $value) {
            $headers[mb_strtolower((string) $name)] = implode("\n", array_filter((array) $value, is_string(...)));
        }

        return $headers;
    }
}
