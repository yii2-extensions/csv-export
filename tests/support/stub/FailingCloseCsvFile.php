<?php

declare(strict_types=1);

namespace yii2\extensions\csvexport\tests\support\stub;

use yii\base\Exception;
use yii2\extensions\csvexport\CsvFile;

/**
 * Finalizes the file like {@see CsvFile} and then reports the configured failure on every close.
 */
final class FailingCloseCsvFile extends CsvFile
{
    /**
     * Message of the exception thrown after closing.
     */
    public string $failure = '';

    public function close(): bool
    {
        parent::close();

        throw new Exception($this->failure);
    }
}
