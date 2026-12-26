<?php

declare(strict_types=1);

namespace yii2\extensions\csvexport\tests\regression;

use ArrayIterator;
use Generator;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use stdClass;
use Yii;
use yii\base\InvalidConfigException;
use yii\data\{ActiveDataProvider, ArrayDataProvider, DataProviderInterface, Pagination};
use yii\db\{Query, QueryInterface};
use yii\i18n\Formatter;
use yii2\extensions\csvexport\{Column, CsvExporter, CsvFile, DataColumn, ExportResult};
use yii2\extensions\csvexport\tests\support\stub\{LabelledExportRow, LabelledRecord, UncheckedBatchQuery};
use yii2\extensions\csvexport\tests\TestCase;

use function array_key_exists;

/**
 * Exercises configuration and boundary behavior for the CSV export pipeline.
 */
final class ConfigurationTest extends TestCase
{
    public function testBlankDataColumnRendersEmptyHeaderAndConfiguredNullDisplay(): void
    {
        $result = (
            new CsvExporter(
                [
                    'dataProvider' => new ArrayDataProvider(['allModels' => [['id' => 1], 'scalar']]),
                    'columns' => [['class' => DataColumn::class]],
                    'emptyCell' => 'empty',
                    'nullDisplay' => 'null',
                ],
            )
        )->export();

        self::assertSame(
            [['empty'], ['null'], ['null']],
            $this->readCsv($result->getResultFileName()),
            'The header and missing values must use their configured text, whatever the row type.',
        );
    }

    public function testConfiguredFormatterAndColumnsKeepTheirRoles(): void
    {
        $grid = new CsvExporter(
            [
                'dataProvider' => new ArrayDataProvider(
                    ['allModels' => [new LabelledExportRow()], 'pagination' => false],
                ),
                'formatter' => ['class' => Formatter::class],
                'columns' => [
                    'id::Custom ID',
                    ['attribute' => 'text'],
                    ['attribute' => 'text', 'value' => 'id', 'header' => 'Alternate'],
                    ['class' => DataColumn::class, 'label' => 'Override', 'content' => static fn(): string => 'custom'],
                    ['class' => Column::class, 'visible' => false],
                ],
            ],
        );

        $result = $grid->export();

        self::assertSame(
            [['Custom ID', 'Row label', 'Alternate', 'Override'], ['100', 'original', '100', 'custom']],
            $this->readCsv($result->getResultFileName()),
            'The model label, explicit configuration and callback must each be honored.',
        );
        self::assertSame(
            $grid->getFormatter(),
            $grid->getFormatter(),
            'The configured formatter must be cached.',
        );
        self::assertNotSame(
            Yii::$app->getFormatter(),
            $grid->getFormatter(),
            'Configuration must win over the app.',
        );
    }

    #[TestWith([false], 'native query')]
    #[TestWith([true], 'active provider')]
    public function testEmptyActiveQueryUsesRecordLabel(bool $provider): void
    {
        $db = Yii::$app->getDb();

        $db
            ->createCommand(
                <<<SQL
                CREATE TABLE export_test (id INTEGER PRIMARY KEY)
                SQL,
            )
            ->execute();

        $query = LabelledRecord::find()->asArray();

        $source = $provider ? ['dataProvider' => new ActiveDataProvider(['query' => $query])] : ['query' => $query];

        $result = (new CsvExporter($source + ['columns' => ['id']]))->export();

        self::assertSame(
            [['Record identifier']],
            $this->readCsv($result->getResultFileName()),
            'An empty ActiveQuery must use model labels.',
        );
    }

    public function testEmptyResultCannotBeDelivered(): void
    {
        $result = new ExportResult();

        $path = $this->getTestFilePath() . '/target';

        self::assertFalse(
            $result->saveAs($path, false),
            'An empty result cannot create a destination.',
        );
        self::assertFileDoesNotExist(
            $path,
            'The destination must remain absent.',
        );
    }

    public function testGridStopsReadingTheSourceWhenAllColumnsAreHidden(): void
    {
        $batches = (
            static function (): Generator {
                yield [['id' => 1]];
                throw new RuntimeException('An unnecessary batch was requested.');
            }
        )();

        $query = self::createStub(UncheckedBatchQuery::class);

        $query
            ->method('batch')
            ->willReturn($batches);

        $grid = new class (['query' => $query, 'columns' => [['attribute' => 'id', 'visible' => false]]]) extends CsvExporter {
            public int $initializations = 0;

            /** @return list<Column> */
            protected function initColumns(mixed $model): array
            {
                $this->initializations++;
                return parent::initColumns($model);
            }
        };

        $result = $grid->export();

        self::assertSame(
            1,
            $grid->initializations,
            'An empty schema must still be initialized only once.',
        );
        self::assertSame(
            [],
            $this->readCsv($result->getResultFileName()),
            'A hidden schema must produce a zero-record CSV.',
        );
    }

    public function testInactiveColumnsProduceAnEmptyFile(): void
    {
        $result = (
            new CsvExporter(
                [
                    'dataProvider' => new ArrayDataProvider(['allModels' => [['id' => 1]]]),
                    'columns' => [['attribute' => 'id', 'visible' => false]],
                    'showFooter' => true,
                ],
            )
        )->export();

        self::assertSame(
            [],
            $this->readCsv($result->getResultFileName()),
            'An export without visible columns must have no CSV records.',
        );
    }

    public function testInferredObjectsAndIterableRows(): void
    {
        $result = (
            new CsvExporter(
                [
                    'dataProvider' => new ArrayDataProvider(['allModels' => [(object) ['id' => 7]]]),
                ],
            )
        )->export();

        self::assertSame(
            [['Id'], ['7']],
            $this->readCsv($result->getResultFileName()),
            'Object properties must become literal inferred columns.',
        );

        $file = new CsvFile(['name' => $this->getTestFilePath() . '/iterable.csv', 'writeBom' => null]);

        $file->writeRow(
            new ArrayIterator(
                [
                    null,
                    new class implements \Stringable {
                        public function __toString(): string
                        {
                            return 'object field';
                        }
                    },
                ]
            )
        );

        $file->close();

        self::assertSame(
            [['', 'object field']],
            $this->readCsv($file->name),
            'The writer must accept iterable rows and supported cell values.',
        );
        self::assertTrue(
            $file->delete(),
            'A named standalone CSV must be deletable.',
        );
        self::assertTrue(
            $file->delete(),
            'Repeated deletion must be safe.',
        );
        self::assertFileDoesNotExist(
            $file->name,
            'The output file must be removed.',
        );
    }

    public function testQueryWithoutBatchUsesProviderFallback(): void
    {
        $query = self::createStub(QueryInterface::class);

        $limits = [];

        $query
            ->method('limit')
            ->willReturnCallback(
                static function (int $limit) use ($query, &$limits): QueryInterface {
                    $limits[] = $limit;

                    return $query;
                },
            );
        $query
            ->method('offset')
            ->willReturnSelf();
        $query
            ->method('orderBy')
            ->willReturnSelf();
        $query
            ->method('count')
            ->willReturn(2);
        $query
            ->method('all')
            ->willReturn([['id' => 10], ['id' => 20]]);

        $result = (new CsvExporter(['query' => $query, 'batchSize' => 2]))->export();

        self::assertSame(
            [['Id'], ['10'], ['20']],
            $this->readCsv($result->getResultFileName()),
            'Queries without cursors must still export their rows.',
        );
        self::assertSame(
            [-1, 2],
            $limits,
            'Only the count may bypass the configured batch size.',
        );
    }

    /**
     * @param array<string, mixed> $config
     */
    #[TestWith([['query' => null]], 'no source')]
    #[TestWith([['resultConfig' => ['class' => stdClass::class]]], 'invalid result class')]
    #[TestWith([['columns' => [['class' => stdClass::class]]]], 'invalid column class')]
    #[TestWith([['columns' => [':']]], 'invalid column shorthand')]
    public function testThrowInvalidConfigExceptionForGridConfig(array $config): void
    {
        if (!array_key_exists('query', $config)) {
            $config['dataProvider'] = new ArrayDataProvider(['allModels' => [['id' => 1]]]);
        }

        $this->expectException(InvalidConfigException::class);

        (new CsvExporter($config))->export();
    }

    /**
     * @param array<string, mixed> $options
     */
    #[TestWith([['encoding' => 'UTF-7'], 'normal'])]
    #[TestWith([['encoding' => 'UTF-16LE'], "\xFF"])]
    #[TestWith([['spreadsheetSafe' => true], "\xFF"])]
    #[TestWith([['enclosure' => ','], 'normal'])]
    public function testThrowInvalidConfigExceptionForInvalidWriterInput(array $options, string $value): void
    {
        $file = new CsvFile(['name' => $this->getTestFilePath() . '/writer.csv'] + $options);

        $this->expectException(InvalidConfigException::class);

        $file->writeRow([$value]);
    }

    #[TestWith([null])]
    #[TestWith([[3]])]
    public function testThrowInvalidConfigExceptionForMalformedBatches(mixed $batches): void
    {
        $query = self::createStub(UncheckedBatchQuery::class);

        $query
            ->method('batch')
            ->willReturn($batches);

        $this->expectException(InvalidConfigException::class);

        (new CsvExporter(['query' => $query]))->export();
    }

    public function testThrowInvalidConfigExceptionWhenAttributeReadsScalarRow(): void
    {
        $grid = new CsvExporter(
            [
                'dataProvider' => new ArrayDataProvider(['allModels' => [12]]),
                'columns' => ['id'],
            ],
        );

        $this->expectException(InvalidConfigException::class);

        $grid->export();
    }

    public function testThrowInvalidConfigExceptionWhenBatchSizeIsZero(): void
    {
        $grid = new CsvExporter(['query' => new Query(), 'batchSize' => 0]);

        $this->expectException(InvalidConfigException::class);

        $grid->export();
    }

    public function testThrowInvalidConfigExceptionWhenColumnHasNoExporter(): void
    {
        $this->expectException(InvalidConfigException::class);
        $this->expectExceptionMessage(
            'Assign the column to an exporter before rendering.',
        );

        (new Column())->getGrid();
    }

    public function testThrowInvalidConfigExceptionWhenFormatterHasNoApplication(): void
    {
        $application = Yii::$app;

        Yii::$app = null;

        $this->expectException(InvalidConfigException::class);

        try {
            (new CsvExporter())->getFormatter();
        } finally {
            Yii::$app = $application;
        }
    }

    public function testThrowInvalidConfigExceptionWhenInferredColumnKeyIsAnObject(): void
    {
        $model = (
            static function (): Generator {
                yield new stdClass() => 'data';
            }
        )();

        $grid = new CsvExporter(['dataProvider' => new ArrayDataProvider(['allModels' => [$model]])]);

        $this->expectException(InvalidConfigException::class);

        $grid->export();
    }

    public function testThrowInvalidConfigExceptionWhenNameContainsDirectory(): void
    {
        $this->expectException(InvalidConfigException::class);

        (new ExportResult(['fileBaseName' => '../outside']))->newCsvFile();
    }

    public function testThrowInvalidConfigExceptionWhenProviderKeysDoNotMatch(): void
    {
        $provider = self::createStub(DataProviderInterface::class);

        $provider
            ->method('getPagination')
            ->willReturn(false);
        $provider
            ->method('getModels')
            ->willReturn([['id' => 1]]);
        $provider
            ->method('getKeys')
            ->willReturn([]);

        $this->expectException(InvalidConfigException::class);

        (new CsvExporter(['dataProvider' => $provider]))->export();
    }

    public function testThrowInvalidConfigExceptionWhenProviderSharesPaginationOnClone(): void
    {
        $provider = self::createStub(DataProviderInterface::class);

        $provider
            ->method('getPagination')
            ->willReturn(new Pagination());

        $this->expectException(InvalidConfigException::class);

        (new CsvExporter(['dataProvider' => $provider]))->export();
    }

    public function testThrowInvalidConfigExceptionWhenSendingFromConsole(): void
    {
        $this->expectException(InvalidConfigException::class);

        (new ExportResult())->send();
    }
}
