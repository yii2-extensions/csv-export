<?php

declare(strict_types=1);

namespace yii2\extensions\csvexport;

/**
 * SerialColumn displays a column of row numbers (1-based).
 */
class SerialColumn extends Column
{
    /**
     * The header for the serial column.
     */
    public string|null $header = '#';

    /**
     * Renders the one-based row number.
     *
     * @param mixed $model Data row; not used.
     * @param mixed $key Key associated with the data row; not used.
     * @param int $index Zero-based row index across the export.
     *
     * @return int The row number, starting at 1 and continuing across batches and files.
     */
    public function renderDataCellContent(mixed $model, mixed $key, int $index): int
    {
        return $index + 1;
    }
}
