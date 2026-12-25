<?php

declare(strict_types=1);

namespace Tomvondracek\ErrorAlerts\Tests\Delivery;

/**
 * A stream wrapper: files can be opened and locked, but there is no space for their content.
 */
final class FullDisk
{
    /** @var resource|null set by PHP */
    public $context;

    public function stream_open(): bool
    {
        return true;
    }

    public function stream_lock(): bool
    {
        return true;
    }

    public function stream_read(): string
    {
        return '';
    }

    public function stream_eof(): bool
    {
        return true;
    }

    /**
     * @return array<string, int>
     */
    public function stream_stat(): array
    {
        return [];
    }

    public function stream_seek(): bool
    {
        return true;
    }

    public function stream_tell(): int
    {
        return 0;
    }

    public function stream_write(): int
    {
        return 0;
    }

    public function stream_flush(): bool
    {
        return true;
    }
}
