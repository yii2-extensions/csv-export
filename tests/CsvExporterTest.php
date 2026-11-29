<?php

declare(strict_types=1);

namespace yii2\extensions\csvexport\tests;

use Yii;
use yii\data\ArrayDataProvider;
use yii\db\Query;
use yii\i18n\Formatter;
use yii2\extensions\csvexport\{CsvExporter, SerialColumn};
use yii2\extensions\csvexport\tests\support\stub\CustomExportResult;

/**
 * Tests the export behavior of {@see CsvExporter}.
 */
class CsvExporterTest extends TestCase
{
    public function testCustomExportResult(): void
    {
        $grid = $this->createCsvExporter(
            [
                'resultConfig' => [
                    'class' => CustomExportResult::class,
                ],
            ],
        );

        $result = $grid->export();

        self::assertInstanceOf(
            CustomExportResult::class,
            $result,
            'The configured result type must be used.',
        );
    }

    public function testEmptyResult(): void
    {
        // Data provider
        $grid = $this->createCsvExporter(
            [
                'maxEntriesPerFile' => 2,
                'dataProvider' => new ArrayDataProvider(['allModels' => []]),
            ],
        );

        $result = $grid->export();

        self::assertCount(
            1,
            $result->csvFiles,
            'The empty provider must produce one file.',
        );
        self::assertFileExists(
            $result->csvFiles[0]->name,
            'The provider result must exist on disk.',
        );

        // Query
        $this->setupTestDbData();

        $query = (new Query())
            ->from('Item')
            ->where('0=1');

        $grid = $this->createCsvExporter(
            [
                'maxEntriesPerFile' => 2,
                'query' => $query,
            ],
        );

        $result = $grid->export();

        self::assertCount(
            1,
            $result->csvFiles,
            'The empty query must produce one file.',
        );
        self::assertFileExists(
            $result->csvFiles[0]->name,
            'The query result must exist on disk.',
        );

        // no headers
        $grid = $this->createCsvExporter(
            [
                'showHeader' => false,
                'showFooter' => false,
                'dataProvider' => new ArrayDataProvider(['allModels' => []]),
            ],
        );

        $result = $grid->export();

        self::assertCount(
            1,
            $result->csvFiles,
            'A schema-less export must still produce one file.',
        );
        self::assertSame(
            [],
            $this->readCsv($result->csvFiles[0]->name),
            'The result must contain no records.',
        );
    }

    public function testExport(): void
    {
        $grid = $this->createCsvExporter(
            [
                'dataProvider' => new ArrayDataProvider(
                    [
                        'allModels' => [
                            [
                                'id' => 1,
                                'name' => 'first',
                            ],
                            [
                                'id' => 2,
                                'name' => 'second',
                            ],
                        ],
                    ],
                ),
            ],
        );

        $result = $grid->export();

        self::assertCount(
            1,
            $result->csvFiles,
            'An unsplit export must produce one file.',
        );
        self::assertSame(
            [['Id', 'Name'], ['1', 'first'], ['2', 'second']],
            $this->readCsv($result->getResultFileName()),
            'Inferred columns must contain both complete records.',
        );
    }

    public function testExportQuery(): void
    {
        $this->setupTestDbData();

        $query = (new Query())
            ->from('Item')
            ->orderBy('id');

        $grid = $this->createCsvExporter(
            [
                'query' => $query,
                'batchSize' => 2,
            ],
        );

        $result = $grid->export();

        self::assertSame(
            [['Id', 'Name', 'Number'], ['1', 'first', '1'], ['2', 'second', '2'], ['3', 'third', '3']],
            $this->readCsv($result->getResultFileName()),
            'Native batching must include the final partial batch.',
        );
    }

    public function testInitColumns(): void
    {
        $grid = $this->createCsvExporter(
            [
                'dataProvider' => new ArrayDataProvider(
                    [
                        'allModels' => [
                            [
                                'id' => 1,
                                'name' => '<first>',
                                'description' => 'first description',
                            ],
                            [
                                'id' => 2,
                                'name' => 'second',
                                'description' => 'second description',
                            ],
                        ],
                    ],
                ),
                'columns' => [
                    ['class' => SerialColumn::class],
                    'id',
                    'name:text',
                    ['attribute' => 'description'],
                ],
            ],
        );

        $result = $grid->export();

        self::assertSame(
            [
                ['#', 'Id', 'Name', 'Description'],
                ['1', '1', '&lt;first&gt;', 'first description'],
                ['2', '2', 'second', 'second description'],
            ],
            $this->readCsv($result->getResultFileName()),
            'Configured columns must render in their declared order.',
        );
    }

    public function testMaxEntriesPerFile(): void
    {
        $grid = $this->createCsvExporter(
            [
                'maxEntriesPerFile' => 2,
                'dataProvider' => new ArrayDataProvider(
                    [
                        'allModels' => [
                            [
                                'id' => 1,
                                'name' => 'first',
                            ],
                            [
                                'id' => 2,
                                'name' => 'second',
                            ],
                        ],
                    ],
                ),
            ],
        );

        $result = $grid->export();

        self::assertCount(
            2,
            $result->csvFiles,
            'Each piece must fit one header and one data row.',
        );
        self::assertSame(
            [['Id', 'Name'], ['1', 'first']],
            $this->readCsv($result->csvFiles[0]->name),
            'The first piece must contain the first record.',
        );
        self::assertSame(
            [['Id', 'Name'], ['2', 'second']],
            $this->readCsv($result->csvFiles[1]->name),
            'The second piece must repeat the header and contain the remaining record.',
        );
    }

    public function testSetupFormatter(): void
    {
        $grid = $this->createCsvExporter();

        $formatter = new Formatter();

        $grid->setFormatter($formatter);

        self::assertSame(
            $formatter,
            $grid->getFormatter(),
            'The configured formatter instance must be used.',
        );
    }

    /**
     * @param array<string, mixed> $config CSV exporter configuration.
     *
     * @return CsvExporter CSV exporter instance.
     */
    protected function createCsvExporter(array $config = []): CsvExporter
    {
        if (!isset($config['dataProvider']) && !isset($config['query'])) {
            $config['dataProvider'] = new ArrayDataProvider();
        }

        return new CsvExporter($config);
    }

    /**
     * Setup tables for test ActiveRecord
     */
    protected function setupTestDbData(): void
    {
        $db = Yii::$app->getDb();

        // Structure :

        $table = 'Item';

        $columns = [
            'id' => 'pk',
            'name' => 'string',
            'number' => 'integer',
        ];

        $db
            ->createCommand()
            ->createTable(
                $table,
                $columns,
            )
            ->execute();
        $db
            ->createCommand()
            ->batchInsert(
                $table,
                [
                    'name',
                    'number',
                ],
                [
                    ['first', 1],
                    ['second', 2],
                    ['third', 3],
                ],
            )->execute();
    }
}
