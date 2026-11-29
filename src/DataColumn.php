<?php

declare(strict_types=1);

namespace yii2\extensions\csvexport;

use yii\base\{InvalidConfigException, Model};
use yii\helpers\{ArrayHelper, Inflector};
use yii2\extensions\csvexport\exception\Message;

use function is_array;
use function is_object;

/**
 * DataColumn is the default column type for {@see CsvExporter}.
 */
class DataColumn extends Column
{
    /**
     * The attribute name associated with this column. When neither {@see content} nor {@see value} is specified, the
     * value of the specified attribute will be retrieved from each data model and displayed.
     *
     * Also, if {@see label} is not specified, the label associated with the attribute will be displayed.
     */
    public string|null $attribute = null;
    /**
     * @var string|array<int, mixed> Yii formatter name or format with arguments, such as `['date', 'php:Y-m-d']`.
     * The default `raw` format leaves values unformatted.
     */
    public string|array $format = 'raw';
    /**
     * Header label when no explicit header is set. When unset, the column uses the label model's attribute label or
     * humanizes the attribute name.
     */
    public string|null $label = null;
    /**
     * @var string|(callable(mixed, mixed, int, DataColumn): mixed)|null an anonymous function or a string that is used
     * to determine the value to display in the current column.
     *
     * If this is an anonymous function, it will be called for each row and the return value will be used as the value to
     * display for every data model. The signature of this function should be: `function ($model, $key, $index, $column)`.
     * Where `$model`, `$key`, and `$index` refer to the model, key and index of the row currently being rendered
     * and `$column` is a reference to the {@see DataColumn} object.
     *
     * You may also set this property to a string representing the attribute name to be displayed in this column.
     *
     * If this is not set, `$model[$attribute]` will be used to obtain the value, where `$attribute` is the value of
     * {@see attribute}.
     */
    public $value = null;

    /**
     * The model whose attribute labels supply headers, or `null` to use humanized attribute names.
     */
    private Model|null $labelModel = null;

    /**
     * Returns the data cell value.
     *
     * @param mixed $model Data row from the effective source.
     * @param mixed $key Key associated with the data row.
     * @param int $index Zero-based row index across the export.
     *
     * @throws InvalidConfigException if an attribute is read from a row that is neither an array nor an object.
     *
     * @return mixed The unformatted value, or `null` when neither `value` nor `attribute` is set.
     */
    public function getDataCellValue(mixed $model, mixed $key, int $index): mixed
    {
        if ($this->value !== null && !is_string($this->value)) {
            return ($this->value)($model, $key, $index, $this);
        }

        $attribute = $this->value ?? $this->attribute;

        if ($attribute === null) {
            return null;
        }

        if (!is_array($model) && !is_object($model)) {
            throw new InvalidConfigException(Message::COLUMN_ROW_INVALID->getMessage());
        }

        return ArrayHelper::getValue($model, $attribute);
    }

    /**
     * Renders the formatted cell value, or the result of `content` when it is set.
     *
     * @param mixed $model Data row from the effective source.
     * @param mixed $key Key associated with the data row.
     * @param int $index Zero-based row index across the export.
     *
     * @throws InvalidConfigException if an attribute is read from a scalar row, or no exporter or formatter exists.
     *
     * @return mixed The formatted value, the exporter's `nullDisplay` for a `null` value, or the result of `content`.
     */
    public function renderDataCellContent(mixed $model, mixed $key, int $index): mixed
    {
        if ($this->content === null) {
            $value = $this->getDataCellValue($model, $key, $index);

            if ($value === null) {
                return $this->grid->nullDisplay;
            }

            return $this->grid->getFormatter()->format($value, $this->format);
        }

        return parent::renderDataCellContent($model, $key, $index);
    }

    /**
     * Renders the first available of `header`, `label`, the model's attribute label and a humanized attribute name.
     *
     * @throws InvalidConfigException if the fallback is needed and the column has no exporter.
     *
     * @return string The header text, or the exporter's empty-cell value when nothing names the column.
     */
    public function renderHeaderCellContent(): string
    {
        if ($this->header !== null) {
            return parent::renderHeaderCellContent();
        }

        if ($this->label !== null) {
            return $this->label;
        }

        if ($this->attribute === null) {
            return parent::renderHeaderCellContent();
        }

        return $this->labelModel?->getAttributeLabel($this->attribute) ?? Inflector::camel2words($this->attribute);
    }

    /**
     * Sets the label context from the effective source of this export.
     *
     * @param Model|null $model Model whose attribute labels supply headers, or `null` to use humanized attribute names.
     */
    public function setLabelModel(Model|null $model): void
    {
        $this->labelModel = $model;
    }
}
