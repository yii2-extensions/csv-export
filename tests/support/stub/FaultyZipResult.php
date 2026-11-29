<?php

declare(strict_types=1);

namespace yii2\extensions\csvexport\tests\support\stub;

use yii2\extensions\csvexport\ExportResult;
use ZipArchive;

/**
 * Creates a {@see FaultyZip} archive that fails at the configured operation.
 */
final class FaultyZipResult extends ExportResult
{
    public string $operation = '';

    protected function createZipArchive(): ZipArchive
    {
        return new FaultyZip($this->operation);
    }
}
