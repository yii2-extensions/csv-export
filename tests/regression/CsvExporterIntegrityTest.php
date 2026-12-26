<?php

declare(strict_types=1);

namespace yii2\extensions\csvexport\tests\regression;

use ArrayIterator;

use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Yii;
use yii\base\InvalidConfigException;
use yii\data\{ArrayDataProvider, Pagination};
use yii\db\Query;
use yii2\extensions\csvexport\{CsvExporter, DataColumn};
use yii2\extensions\csvexport\tests\support\stub\{CustomBatchQuery, RetryState};
use yii2\extensions\csvexport\tests\TestCase;

/**
 * Tests row, key, and schema integrity in {@see CsvExporter}.
 */
final class CsvExporterIntegrityTest extends TestCase
{
    public function testConfiguredColumnObjectRendersOnFirstExport(): void
    {
        $grid = new CsvExporter(['query' => $this->query()]);
        $grid->columns = [new DataColumn(['grid' => $grid, 'attribute' => 'id'])];

        $result = $grid->export();

        self::assertSame(
            [['Id'], ['101'], ['102'], ['103']],
            $this->readCsv($result->getResultFileName()),
            'The configured column must render every ID.',
        );
    }

    public function testConfiguredProviderSuppliesAllRowsWhenQueryAlsoExists(): void
    {
        $grid = new CsvExporter(
            [
                'dataProvider' => new ArrayDataProvider(['allModels' => [['id' => 99, 'name' => 'from provider']]]),
                'query' => $this->query(),
            ],
        );

        $result = $grid->export();

        self::assertSame(
            [['Id', 'Name'], ['99', 'from provider']],
            $this->readCsv($result->getResultFileName()),
            'Every exported row must come from the effective provider.',
        );
    }

    public function testCustomBatchIteratorKeepsItsFirstBatch(): void
    {
        $query = $this->createMock(CustomBatchQuery::class);

        $query
            ->expects(self::once())
            ->method('batch')
            ->willReturn(
                new ArrayIterator(
                    [
                        [['id' => 101]],
                        [['id' => 102]],
                    ],
                ),
            );

        $grid = new CsvExporter(
            [
                'query' => $query,
                'showHeader' => false,
                'columns' => ['id'],
            ],
        );

        $result = $grid->export();

        self::assertSame(
            [['101'], ['102']],
            $this->readCsv($result->getResultFileName()),
            'Both iterator batches must be emitted in order.',
        );
    }

    /**
     * @param list<list<string>> $expected
     */
    #[TestWith([true, false, [['Id', 'Name']]], 'header only')]
    #[TestWith([false, true, [['End', '']]], 'footer only')]
    #[TestWith([true, true, [['Id', 'Name'], ['End', '']]], 'header and footer')]
    public function testEmptyQueryRendersConfiguredSchema(bool $header, bool $footer, array $expected): void
    {
        $grid = new CsvExporter(
            [
                'query' => $this->query()->where(['id' => -1]),
                'columns' => [
                    ['attribute' => 'id', 'footer' => 'End'],
                    ['attribute' => 'name', 'footer' => ''],
                ],
                'showHeader' => $header,
                'showFooter' => $footer,
            ],
        );

        $result = $grid->export();

        self::assertSame(
            $expected,
            $this->readCsv($result->getResultFileName()),
            'An empty result must contain only the requested schema rows.',
        );
    }

    public function testInferredNamesWithColonsAreLiteral(): void
    {
        $grid = new CsvExporter([
            'dataProvider' => new ArrayDataProvider([
                'allModels' => [['created:at' => 'original value']],
            ]),
        ]);
        $result = $grid->export();

        self::assertSame(
            [['Created:at'], ['original value']],
            $this->readCsv($result->getResultFileName()),
            'The inferred column must retain its complete name and value.',
        );
    }

    /**
     * @param list<list<string>> $expected
     */
    #[TestWith([false, [['101:0:0'], ['102:1:1'], ['103:2:2']]], 'implicit keys')]
    #[TestWith([true, [['101:101:0'], ['102:102:1'], ['103:103:2']]], 'indexBy keys')]
    public function testNativeQueryKeyAndRowIndex(bool $indexed, array $expected): void
    {
        $query = $this->query();

        if ($indexed) {
            $query->indexBy('id');
        }

        $grid = new CsvExporter(
            [
                'query' => $query,
                'batchSize' => 1,
                'showHeader' => false,
                'columns' => [$this->identityColumn()],
            ],
        );

        $result = $grid->export();

        self::assertSame(
            $expected,
            $this->readCsv($result->getResultFileName()),
            'Implicit keys must span batches and explicit keys must match indexBy.',
        );
    }

    public function testPreparedProviderKeepsItsPageModelsAndKeys(): void
    {
        $provider = $this->paginatedProvider();

        $pagination = $provider->getPagination();

        self::assertInstanceOf(
            Pagination::class,
            $pagination,
            'The fixture must enable pagination.',
        );

        $pagination->setPage(1);

        $models = $provider->getModels();
        $keys = $provider->getKeys();

        $grid = new CsvExporter(['dataProvider' => $provider]);

        $result = $grid->export();

        self::assertSame(
            [['Id'], ['101'], ['102'], ['103'], ['104'], ['105']],
            $this->readCsv($result->getResultFileName()),
            'A prepared provider must also export the complete collection.',
        );
        self::assertSame(
            [1, $models, $keys],
            [$pagination->getPage(), $provider->getModels(), $provider->getKeys()],
            'The caller must retain its original page, models, and keys.',
        );
    }

    public function testPreparedProviderKeepsStateWhenSecondPageFails(): void
    {
        $provider = $this->paginatedProvider();

        $pagination = $provider->getPagination();

        self::assertInstanceOf(
            Pagination::class,
            $pagination,
            'The fixture must enable pagination.',
        );

        $pagination->setPage(1);

        $models = $provider->getModels();
        $keys = $provider->getKeys();

        $failure = new RuntimeException(
            'Synthetic second-page failure.',
        );

        $grid = new CsvExporter(
            [
                'dataProvider' => $provider,
                'columns' => [[
                    'label' => 'Id',
                    'value' => static function (array $model) use ($failure): int {
                        $id = $model['id'] ?? null;

                        if ($id === 103) {
                            throw $failure;
                        }

                        self::assertIsInt(
                            $id,
                            'The model must have an integer ID.',
                        );

                        return $id;
                    },
                ]],
            ],
        );

        try {
            $grid->export();

            self::fail(
                'The second-page failure must reach the caller.',
            );
        } catch (RuntimeException $caught) {
            self::assertSame(
                $failure,
                $caught,
                'The callback exception must be preserved.',
            );
        }

        self::assertSame(
            [1, $models, $keys],
            [$pagination->getPage(), $provider->getModels(), $provider->getKeys()],
            'A failed export must preserve the prepared page and keys.',
        );
    }

    public function testProviderCallbackReceivesAuthoritativeKeys(): void
    {
        $grid = new CsvExporter(
            [
                'dataProvider' => new ArrayDataProvider(
                    [
                        'allModels' => [
                            'first' => ['id' => 101],
                            'second' => ['id' => 102],
                            'third' => ['id' => 103],
                        ],
                        'key' => 'id',
                        'pagination' => ['pageSize' => 1],
                    ],
                ),
                'showHeader' => false,
                'columns' => [$this->identityColumn()],
            ],
        );

        $result = $grid->export();

        self::assertSame(
            [['101:101:0'], ['102:102:1'], ['103:103:2']],
            $this->readCsv($result->getResultFileName()),
            'Model IDs must match provider keys while row indices remain consecutive.',
        );
    }

    public function testRepeatedExportStartsWithOriginalConfiguration(): void
    {
        $grid = new CsvExporter(
            [
                'query' => $this->query(),
                'batchSize' => 1,
                'columns' => ['id'],
            ],
        );

        $first = $grid->export();
        $second = $grid->export();

        self::assertNotSame(
            $first->getResultFileName(),
            $second->getResultFileName(),
            'Separate exports must own separate files.',
        );

        $expected = [['Id'], ['101'], ['102'], ['103']];

        self::assertSame(
            $expected,
            $this->readCsv($first->getResultFileName()),
            'The first result must stay readable.',
        );
        self::assertSame(
            $expected,
            $this->readCsv($second->getResultFileName()),
            'The next export must restart at row one.',
        );
    }

    public function testRetryStartsOverAfterCallbackFailsInSecondBatch(): void
    {
        $failure = new RuntimeException(
            'Synthetic callback error.',
        );
        $state = new RetryState();
        $grid = new CsvExporter(
            [
                'query' => $this->query(),
                'batchSize' => 1,
                'columns' => [
                    [
                        'label' => 'Id',
                        'value' => static function (array $model, mixed $key, int $index) use ($state, $failure): int {
                            if ($index === 1 && $state->shouldFail) {
                                $state->shouldFail = false;
                                throw $failure;
                            }

                            $id = $model['id'] ?? null;

                            self::assertTrue(
                                is_numeric($id),
                                'The database must provide a numeric ID.',
                            );

                            return (int) $id;
                        },
                    ],
                ],
            ],
        );

        try {
            $grid->export();

            self::fail(
                'The second batch must surface the callback exception.',
            );
        } catch (RuntimeException $caught) {
            self::assertSame(
                $failure,
                $caught,
                'The original callback exception must reach the caller.',
            );
        }

        $result = $grid->export();

        self::assertSame(
            [['Id'], ['101'], ['102'], ['103']],
            $this->readCsv($result->getResultFileName()),
            'A retry must include all rows from the beginning.',
        );
    }

    public function testThrowInvalidConfigExceptionWhenSourceIsMissing(): void
    {
        $this->expectException(InvalidConfigException::class);

        (new CsvExporter())->export();
    }

    public function testUnpreparedProviderExportsEveryPageInOrder(): void
    {
        $provider = $this->paginatedProvider();

        $pagination = $provider->getPagination();

        self::assertInstanceOf(
            Pagination::class,
            $pagination,
            'The fixture must enable pagination.',
        );

        $pagination->setPage(2);

        $grid = new CsvExporter(['dataProvider' => $provider]);

        $result = $grid->export();

        self::assertSame(
            [['Id'], ['101'], ['102'], ['103'], ['104'], ['105']],
            $this->readCsv($result->getResultFileName()),
            'The first through final pages must appear once and in order.',
        );
    }

    /**
     * @return array{value: callable(array{id: int}, int|string, int): string}
     */
    private function identityColumn(): array
    {
        return [
            'value' => static function (array $model, int|string $key, int $index): string {
                return "{$model['id']}:{$key}:{$index}";
            },
        ];
    }

    private function paginatedProvider(): ArrayDataProvider
    {
        return new ArrayDataProvider(
            [
                'allModels' => [['id' => 101], ['id' => 102], ['id' => 103], ['id' => 104], ['id' => 105]],
                'key' => 'id',
                'pagination' => ['pageSize' => 2],
            ],
        );
    }

    private function query(): Query
    {
        $db = Yii::$app->getDb();

        $db
            ->createCommand()
            ->createTable(
                'items',
                ['id' => 'integer', 'name' => 'string'],
            )
            ->execute();
        $db
            ->createCommand()
            ->batchInsert(
                'items',
                ['id', 'name'],
                [
                    [103, 'third'],
                    [101, 'first'],
                    [102, 'second'],
                ],
            )
            ->execute();

        return (new Query())
            ->from('items')
            ->orderBy('id');
    }
}
