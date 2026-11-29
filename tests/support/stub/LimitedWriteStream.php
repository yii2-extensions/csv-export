<?php

declare(strict_types=1);

namespace yii2\extensions\csvexport\tests\support\stub;

use LogicException;

/**
 * Models a stream that stops accepting bytes after a small initial budget.
 */
final class LimitedWriteStream
{
    public mixed $context = null;
    private bool $flushFails = false;
    private int $remaining = 0;
    private int $writes = 0;

    public function stream_flush(): bool
    {
        return !$this->flushFails;
    }

    public function stream_open(string $path, string $mode, int $options, string|null &$openedPath): bool
    {
        $this->remaining = (int) parse_url($path, PHP_URL_HOST);
        $this->flushFails = str_ends_with($path, '/fail-flush');

        return true;
    }

    public function stream_write(string $data): int
    {
        if (++$this->writes > 32) {
            throw new LogicException(
                'The writer kept retrying without progress.',
            );
        }

        $accepted = min($this->remaining, strlen($data));

        $this->remaining -= $accepted;

        return $accepted;
    }
}
