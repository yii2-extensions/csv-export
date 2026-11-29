<?php

declare(strict_types=1);

namespace yii2\extensions\csvexport\tests\support\stub;

use ZipArchive;

/**
 * Fails the configured `open` or `add` archive operation and delegates every other call.
 */
final class FaultyZip extends ZipArchive
{
    public function __construct(private readonly string $operation) {}

    public function addFile(
        string $filepath,
        string $entryname = '',
        int $start = 0,
        int $length = ZipArchive::LENGTH_TO_END,
        int $flags = ZipArchive::FL_OVERWRITE,
    ): bool {
        return $this->operation !== 'add' && parent::addFile($filepath, $entryname, $start, $length, $flags);
    }

    public function open(string $filename, int $flags = 0): int|bool
    {
        return $this->operation === 'open' ? ZipArchive::ER_OPEN : parent::open($filename, $flags);
    }
}
