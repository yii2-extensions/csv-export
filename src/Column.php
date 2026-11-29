<?php

declare(strict_types=1);

namespace yii2\extensions\csvexport;

use yii\base\{BaseObject, InvalidConfigException};
use yii2\extensions\csvexport\exception\Message;

/**
 * Column is the base class of all {@see CsvExporter} column classes.
 *
 * @property CsvExporter $grid The exporter that owns this column.
 */
class Column extends BaseObject
{
    /**
     * @var (callable(mixed, mixed, int, Column): mixed)|null This is a callable that will be used to generate the
     * content of each cell. The signature of the function should be the following:
     * `function ($model, $key, $index, $column)`. Where `$model`, `$key`, and `$index` refer to the model, key and
     * index of the row currently being rendered and `$column` is a reference to the {@see Column} object.
     */
    public $content = null;
    /**
     * Footer cell content, or `null` to use the exporter fallback.
     */
    public string|null $footer = null;
    /**
     * Header cell content, or `null` to use the exporter fallback.
     */
    public string|null $header = null;
    /**
     * Whether this column is visible. Defaults to true.
     */
    public bool $visible = true;

    /**
     * The exporter that owns this column.
     */
    private CsvExporter|null $exporter = null;

    /**
     * Returns the exporter that owns this column.
     *
     * @throws InvalidConfigException if the column was not assigned to an exporter.
     *
     * @return CsvExporter The owning exporter.
     */
    public function getGrid(): CsvExporter
    {
        return $this->exporter ?? throw new InvalidConfigException(
            Message::COLUMN_EXPORTER_NOT_ASSIGNED->getMessage(),
        );
    }

    /**
     * Renders a data cell using the content callback or the exporter fallback.
     *
     * @param mixed $model Data row from the effective source.
     * @param mixed $key Key associated with the data row.
     * @param int $index Zero-based row index across the export.
     *
     * @throws InvalidConfigException if the fallback is needed and the column has no exporter.
     *
     * @return mixed The result of `content`, or the exporter's empty-cell value when `content` is unset.
     */
    public function renderDataCellContent(mixed $model, mixed $key, int $index): mixed
    {
        if ($this->content !== null) {
            return ($this->content)($model, $key, $index, $this);
        } else {
            return $this->grid->emptyCell;
        }
    }

    /**
     * Renders the footer cell using configured text or the exporter fallback.
     *
     * @throws InvalidConfigException if the fallback is needed and the column has no exporter.
     *
     * @return string The footer text, or the exporter's empty-cell value when the footer is unset or blank.
     */
    public function renderFooterCellContent(): string
    {
        return trim($this->footer ?? '') !== '' ? $this->footer : $this->grid->emptyCell;
    }

    /**
     * Renders the header cell using configured text or the exporter fallback.
     *
     * @throws InvalidConfigException if the fallback is needed and the column has no exporter.
     *
     * @return string The header text, or the exporter's empty-cell value when the header is unset or blank.
     */
    public function renderHeaderCellContent(): string
    {
        return trim($this->header ?? '') !== '' ? $this->header : $this->grid->emptyCell;
    }

    /**
     * Sets the exporter that owns this column.
     *
     * @param CsvExporter $grid Exporter that renders this column.
     */
    public function setGrid(CsvExporter $grid): void
    {
        $this->exporter = $grid;
    }
}
