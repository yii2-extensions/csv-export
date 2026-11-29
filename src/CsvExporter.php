<?php

declare(strict_types=1);

namespace yii2\extensions\csvexport;

use Generator;
use Traversable;
use Yii;
use yii\base\{Component, InvalidConfigException, Model};
use yii\data\{ActiveDataProvider,BaseDataProvider, DataProviderInterface, Sort};
use yii\db\{ActiveQuery, Query, QueryInterface};
use yii\di\Instance;
use yii\i18n\Formatter;
use yii2\extensions\csvexport\exception\Message;

use function count;
use function is_array;
use function is_int;
use function is_object;
use function is_string;

/**
 * CsvExporter allows export of data into CSV files.
 *
 * It supports exporting of the {@see \yii\data\DataProviderInterface} and {@see \yii\db\QueryInterface} instances.
 *
 * @property Formatter $formatter the formatter used to format model attribute values into displayable texts.
 */
class CsvExporter extends Component
{
    /**
     * The number of records to be fetched in each batch.
     *
     * This property takes effect only in case of {@see query} usage.
     */
    public int $batchSize = 100;
    /**
     * @var list<string|array<string, mixed>|Column> Grid column configuration. Each array element represents the
     * configuration for one particular grid column.
     *
     * If a column is of class {@see DataColumn}, the "class" element can be omitted.
     */
    public array $columns = [];
    /**
     * @var array<string, mixed> Configuration for {@see CsvFile} instances created in process.
     *
     * @see CsvFile
     */
    public array $csvFileConfig = [];
    /**
     * The data provider for the view.
     *
     * This property can be omitted in case {@see query} is set.
     */
    public DataProviderInterface|null $dataProvider = null;
    /**
     * The HTML display when the content of a cell is empty.
     *
     * This property is used to render cells that have no defined content, for example empty footer or filter cells.
     *
     * Note that this is not used by the {@see DataColumn} if a data item is `null`. In that case the {@see nullDisplay}
     * property will be used to indicate an empty data value.
     */
    public string $emptyCell = '';
    /**
     * The maximum entries count allowed in single file.
     *
     * You may use this parameter to split large export results into several smaller files.
     *
     * For example: 'Open Office' and 'MS Excel 97-2003' allows maximum 65536 rows per CSV file,
     * 'MS Excel 2007' - 1048576.
     *
     * In case several files are generated during export the results will be archived into a single file.
     *
     * If this value is empty - no limit checking will be performed.
     */
    public int|null $maxEntriesPerFile = null;
    /**
     * The text to be displayed when formatting a `null` data value.
     */
    public string $nullDisplay = '';
    /**
     * The data source query.
     *
     * Note: this field will be ignored in case {@see dataProvider} is set.
     */
    public QueryInterface|null $query = null;
    /**
     * @var array<string, mixed> Configuration for {@see ExportResult} instance created in process result.
     *
     * @see ExportResult
     */
    public array $resultConfig = [];
    /**
     * Whether to show the footer section of the sheet.
     */
    public bool $showFooter = false;
    /**
     * Whether to show the header section of the sheet.
     */
    public bool $showHeader = true;

    /**
     * @var array<string, mixed>|Formatter|null The formatter configuration or instance.
     */
    private array|Formatter|null $formatterDefinition = null;

    /**
     * Writes the configured data source to one or more finalized CSV files.
     *
     * @throws InvalidConfigException if the data source, columns, file limit, writer or result configuration is
     * invalid.
     *
     * @return ExportResult The result that owns the files and handles delivery.
     */
    public function export(): ExportResult
    {
        $class = $this->resultConfig['class'] ?? ExportResult::class;

        if (!is_string($class) || !is_a($class, ExportResult::class, true)) {
            throw new InvalidConfigException(
                Message::RESULT_CLASS_INVALID->getMessage(),
            );
        }

        $config = $this->resultConfig;

        unset($config['class']);

        $result = Yii::$container->get($class, [], $config);

        $columns = null;

        $maxEntriesPerFile = $this->entryLimit();

        $csvFile = null;

        foreach ($this->rows() as $rowIndex => [$model, $key]) {
            $columns ??= $this->initColumns($model);

            if ($columns === []) {
                break;
            }

            if ($csvFile === null) {
                $csvFile = $result->newCsvFile($this->csvFileConfig);

                if ($this->showHeader) {
                    $csvFile->writeRow($this->composeHeaderRow($columns));
                }
            }

            $csvFile->writeRow($this->composeBodyRow($columns, $model, $key, $rowIndex));

            if ($maxEntriesPerFile !== null && $csvFile->entriesCount >= $maxEntriesPerFile) {
                if ($this->showFooter) {
                    $csvFile->writeRow($this->composeFooterRow($columns));
                }

                $csvFile->close();

                $csvFile = null;
            }
        }

        if ($result->csvFiles === []) {
            $columns ??= $this->initColumns(null);

            $csvFile = $result->newCsvFile($this->csvFileConfig);

            $csvFile->open();

            if ($this->showHeader && $columns !== []) {
                $csvFile->writeRow($this->composeHeaderRow($columns));
            }
        }

        if ($csvFile !== null) {
            if ($this->showFooter && $columns !== []) {
                $csvFile->writeRow($this->composeFooterRow($columns));
            }

            $csvFile->close();
        }

        return $result;
    }

    /**
     * Resolves the configured formatter or uses the Yii application's formatter.
     *
     * @throws InvalidConfigException if no formatter can be resolved.
     *
     * @return Formatter The formatter, cached after the first resolution.
     */
    public function getFormatter(): Formatter
    {
        if ($this->formatterDefinition instanceof Formatter) {
            return $this->formatterDefinition;
        }

        if ($this->formatterDefinition !== null) {
            return $this->formatterDefinition = Instance::ensure($this->formatterDefinition, Formatter::class);
        }

        $application = Yii::$app;

        // @phpstan-ignore identical.alwaysFalse (The Yii static-analysis stub prohibits a null application.)
        if ($application === null) {
            throw new InvalidConfigException(
                Message::FORMATTER_NOT_CONFIGURED->getMessage(),
            );
        }

        return $this->formatterDefinition = $application->getFormatter();
    }

    /**
     * Sets the formatter for column values. Configuration is resolved on first use.
     *
     * @param array<string, mixed>|Formatter $formatter Formatter configuration or instance.
     */
    public function setFormatter(array|Formatter $formatter): void
    {
        $this->formatterDefinition = $formatter;
    }

    /**
     * Collects the rendered values of one data row in column order.
     *
     * @param list<Column> $columns Columns of this export.
     * @param mixed $model Data row from the effective source.
     * @param mixed $key Source key, when available.
     * @param int $index Zero-based row index across the export.
     *
     * @return list<mixed> One rendered cell for each column.
     */
    protected function composeBodyRow(array $columns, mixed $model, mixed $key, int $index): array
    {
        return array_map(
            static fn(Column $column): mixed => $column->renderDataCellContent($model, $key, $index),
            $columns,
        );
    }

    /**
     * Collects the footer cell values in column order.
     *
     * @param list<Column> $columns Columns of this export.
     *
     * @return list<string> One footer cell for each column.
     */
    protected function composeFooterRow(array $columns): array
    {
        return array_map(
            static fn(Column $column): string => $column->renderFooterCellContent(),
            $columns,
        );
    }

    /**
     * Collects the header cell values in column order.
     *
     * @param list<Column> $columns Columns of this export.
     *
     * @return list<string> One header cell for each column.
     */
    protected function composeHeaderRow(array $columns): array
    {
        return array_map(
            static fn(Column $column): string => $column->renderHeaderCellContent(),
            $columns,
        );
    }

    /**
     * Creates a {@see DataColumn} object based on a string in the format of "attribute:format:label".
     *
     * @param string $text The column specification string.
     *
     * @throws InvalidConfigException if the column specification is invalid.
     *
     * @return DataColumn The column instance
     */
    protected function createDataColumn(string $text): DataColumn
    {
        if (preg_match('/^([^:]+)(:(\w*))?(:(.*))?$/', $text, $matches) !== 1) {
            throw new InvalidConfigException(
                Message::COLUMN_FORMAT_INVALID->getMessage(),
            );
        }

        return new DataColumn(
            [
                'grid' => $this,
                'attribute' => $matches[1],
                'format' => ($matches[3] ?? '') !== '' ? $matches[3] : 'raw',
                'label' => $matches[5] ?? null,
            ],
        );
    }

    /**
     * Builds a separate schema for this export.
     *
     * @param mixed $model First data row, used to infer columns and labels, or `null` for an empty source.
     *
     * @throws InvalidConfigException if a column configuration or an inferred column name is invalid.
     *
     * @return list<Column> Visible columns bound to this exporter.
     */
    protected function initColumns(mixed $model): array
    {
        $configs = $this->columns;

        if ($configs === []) {
            $attributes = is_array($model) || $model instanceof Traversable
                ? $model
                : (is_object($model) ? get_object_vars($model) : []);
            foreach ($attributes as $name => $value) {
                if (!is_string($name) && !is_int($name)) {
                    throw new InvalidConfigException(
                        Message::INFERRED_COLUMN_NAME_INVALID->getMessage(),
                    );
                }

                $configs[] = ['attribute' => (string) $name];
            }
        }

        $columns = [];

        $labelModel = $this->showHeader ? $this->labelModel($model) : null;

        foreach ($configs as $config) {
            $column = match (true) {
                $config instanceof Column => clone $config,
                is_string($config) => $this->createDataColumn($config),
                default => $this->configuredColumn($config),
            };

            if ($column->visible) {
                $column->grid = $this;

                if ($column instanceof DataColumn) {
                    $column->setLabelModel($labelModel);
                }

                $columns[] = $column;
            }
        }

        return $columns;
    }

    /**
     * Creates a column from a configuration array through the container.
     *
     * @param array<string, mixed> $config Column options, optionally including a `Column` subclass in `class`.
     *
     * @throws InvalidConfigException if `class` does not extend `Column`.
     *
     * @return Column The configured column, bound to this exporter.
     */
    private function configuredColumn(array $config): Column
    {
        $class = $config['class'] ?? DataColumn::class;

        if (!is_string($class) || !is_a($class, Column::class, true)) {
            throw new InvalidConfigException(
                Message::COLUMN_CLASS_INVALID->getMessage(),
            );
        }

        unset($config['class']);

        return Yii::$container->get($class, [], ['grid' => $this] + $config);
    }

    /**
     * Returns the number of header and data rows after which a file is finished.
     *
     * @throws InvalidConfigException if the limit cannot fit the header, the footer and one data row.
     *
     * @return int|null The row count that closes a file, before its footer, or `null` when splitting is disabled.
     */
    private function entryLimit(): int|null
    {
        $limit = $this->maxEntriesPerFile;

        if ($limit === null || $limit === 0) {
            return null;
        }

        if ($limit < 1 + (int) $this->showHeader + (int) $this->showFooter) {
            throw new InvalidConfigException(
                Message::FILE_ROW_LIMIT_TOO_SMALL->getMessage(),
            );
        }

        return $limit - (int) $this->showFooter;
    }

    /**
     * Finds the model that supplies attribute labels for the headers.
     *
     * @param mixed $model First data row, or `null` for an empty source.
     *
     * @return Model|null The row when it is a model, a new instance of the active query's model class, or `null`.
     */
    private function labelModel(mixed $model): Model|null
    {
        if ($model instanceof Model) {
            return $model;
        }

        $query = $this->dataProvider instanceof ActiveDataProvider
            ? $this->dataProvider->query
            : ($this->dataProvider === null ? $this->query : null);

        if ($query instanceof ActiveQuery && is_a($query->modelClass, Model::class, true)) {
            return new ($query->modelClass)();
        }

        return null;
    }

    /**
     * Yields the models of the provider's current page with their keys.
     *
     * @param DataProviderInterface $provider Provider whose current page is read.
     *
     * @throws InvalidConfigException if the provider does not return one key for each model.
     *
     * @return Generator<int, array{mixed, mixed}> Pairs of model and key.
     */
    private function providerRows(DataProviderInterface $provider): Generator
    {
        $models = $provider->getModels();

        $keys = array_values($provider->getKeys());

        if (count($models) !== count($keys)) {
            throw new InvalidConfigException(
                Message::DATA_PROVIDER_KEYS_MISMATCH->getMessage(),
            );
        }

        foreach (array_map(null, array_values($models), $keys) as [$model, $key]) {
            yield [$model, $key];
        }
    }

    /**
     * Yields every row of the configured source with its key, one batch or page at a time.
     *
     * @throws InvalidConfigException if the source, batch size, batches, pagination or keys are invalid.
     *
     * @return Generator<int, array{mixed, mixed}> Pairs of model and key, indexed by the row position in the export.
     */
    private function rows(): Generator
    {
        $provider = $this->dataProvider;

        if ($provider === null) {
            $query = $this->query;

            if ($query === null) {
                throw new InvalidConfigException(
                    Message::DATA_SOURCE_NOT_CONFIGURED->getMessage(),
                );
            }

            if ($this->batchSize < 1) {
                throw new InvalidConfigException(
                    Message::QUERY_BATCH_SIZE_NOT_POSITIVE->getMessage(),
                );
            }

            if (method_exists($query, 'batch')) {
                $index = 0;

                $indexed = !$query instanceof Query || $query->indexBy !== null;

                $batches = $query->batch($this->batchSize);

                if (!is_iterable($batches)) {
                    throw new InvalidConfigException(
                        Message::QUERY_BATCHES_NOT_ITERABLE->getMessage(),
                    );
                }

                foreach ($batches as $models) {
                    if (!is_iterable($models)) {
                        throw new InvalidConfigException(
                            Message::QUERY_BATCH_ROWS_NOT_ITERABLE->getMessage(),
                        );
                    }

                    foreach ($models as $key => $model) {
                        yield $index => [$model, $indexed ? $key : $index];
                        $index++;
                    }
                }

                return;
            }

            $provider = new ActiveDataProvider(
                [
                    'query' => $query,
                    'pagination' => ['pageSize' => $this->batchSize],
                ],
            );
        }

        $working = clone $provider;

        $pagination = $working->getPagination();

        if ($pagination === false) {
            foreach ($this->providerRows($working) as $row) {
                yield $row;
            }

            return;
        }

        if ($working instanceof BaseDataProvider) {
            $pagination = clone $pagination;

            $working->setPagination($pagination);

            $sort = $working->getSort();

            if ($sort instanceof Sort) {
                $working->setSort(clone $sort);
            }
        } elseif ($pagination === $provider->getPagination()) {
            throw new InvalidConfigException(
                Message::PAGINATION_NOT_CLONED->getMessage(),
            );
        }

        $pagination->params = [];

        for ($page = 0, $pages = 1; $page < $pages; $page++) {
            $pagination->setPage($page);
            $working->prepare(true);

            $pages = $pagination->getPageCount();

            foreach ($this->providerRows($working) as $row) {
                yield $row;
            }
        }
    }
}
