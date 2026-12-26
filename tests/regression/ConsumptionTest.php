<?php

declare(strict_types=1);

namespace yii2\extensions\csvexport\tests\regression;

use LogicException;
use PHPUnit\Framework\Attributes\TestWith;
use Yii;
use yii\base\InvalidConfigException;
use yii\data\ArrayDataProvider;
use yii\db\Query;
use yii\web\{Application, Response};
use yii2\extensions\csvexport\{Column, CsvExporter, CsvFile, ExportResult};
use yii2\extensions\csvexport\tests\support\stub\SelectCounter;
use yii2\extensions\csvexport\tests\TestCase;

use function strlen;

/**
 * Verifies CSV and download behavior with independent readers and a Yii web response.
 */
final class ConsumptionTest extends TestCase
{
    public function testCleanupReturnsZeroForAnAbsentParent(): void
    {
        $missing = $this->getTestFilePath() . '/missing';

        self::assertSame(
            0,
            ExportResult::purgeExpired($missing, 60),
            'An absent parent must have no expired exports.',
        );
        self::assertDirectoryDoesNotExist(
            $missing,
            'Cleanup must not create the configured directory.',
        );
    }

    public function testExpiredCleanupPreservesActiveAndUnrelatedDirectories(): void
    {
        $base = $this->getTestFilePath();

        $active = new ExportResult(['basePath' => $base]);

        $activePath = $active->getDirName();

        $expiredPath = "{$base}/export-" . str_repeat('a', 32);
        $unrelatedPath = "{$base}/export-" . str_repeat('b', 32);

        mkdir($expiredPath);
        mkdir($unrelatedPath);
        file_put_contents("{$expiredPath}/.csv-grid.lock", '');
        touch("{$expiredPath}/.csv-grid.lock", time() - 120);
        touch("{$activePath}/.csv-grid.lock", time() - 120);
        clearstatcache();

        self::assertSame(
            1,
            ExportResult::purgeExpired($base, 60),
            'Exactly the expired unlocked lease must be removed.',
        );
        self::assertDirectoryDoesNotExist(
            $expiredPath,
            'The expired workspace must be removed.',
        );
        self::assertDirectoryExists(
            $activePath,
            'A locked workspace must be preserved.',
        );
        self::assertDirectoryExists(
            $unrelatedPath,
            'A directory without a lease must be preserved.',
        );
    }

    public function testFileLimitCountsHeaderAndFooterAtExactBoundary(): void
    {
        $grid = new CsvExporter(
            [
                'dataProvider' => new ArrayDataProvider(['allModels' => [['id' => 1], ['id' => 2]]]),
                'columns' => ['id', ['class' => Column::class]],
                'showFooter' => true,
                'maxEntriesPerFile' => 3,
            ],
        );

        $result = $grid->export();

        self::assertCount(
            2,
            $result->csvFiles,
            'An exact boundary must not add an empty file.',
        );

        foreach ($result->csvFiles as $position => $file) {
            self::assertSame(
                [['Id', ''], [(string) ($position + 1), ''], ['', '']],
                $this->readCsv($file->name),
                'Each file must hold exactly its header, data row and footer.',
            );
        }
    }

    public function testNativeQueryGetsLabelsWithoutAnotherSelectOrChangingGc(): void
    {
        $this->mockApplication();

        $db = Yii::$app->getDb();

        $db
            ->createCommand(
                <<<SQL
                CREATE TABLE sample (id INTEGER NOT NULL)
                SQL
            )
            ->execute();
        $db
            ->createCommand(
                <<<SQL
                INSERT INTO sample VALUES (3), (1), (2)
                SQL
            )->execute();

        $query = (new Query())
            ->from('sample')
            ->orderBy('id');
        $previousLogger = Yii::getLogger();

        $logger = new SelectCounter();

        Yii::setLogger($logger);

        $gcWasEnabled = gc_enabled();

        gc_disable();

        try {
            $result = (new CsvExporter(['query' => $query, 'batchSize' => 1]))->export();

            self::assertFalse(
                gc_enabled(),
                'An export must leave the consumer GC setting alone.',
            );
            self::assertSame(
                1,
                $logger->selects,
                'The native row cursor must be the only SELECT.',
            );
            self::assertSame(
                [['Id'], ['1'], ['2'], ['3']],
                $this->readCsv($result->getResultFileName()),
                'The rows must retain query ordering.',
            );
        } finally {
            Yii::setLogger($previousLogger);

            if ($gcWasEnabled) {
                gc_enable();
            }
        }
    }

    /**
     * @param list<string> $expected
     */
    #[TestWith([false, ['=1+1', '-42', '-42', ' @example', '001']])]
    #[TestWith([true, ["'=1+1", '-42', "'-42", "' @example", '001']])]
    public function testSpreadsheetPolicyPreservesNumericValues(bool $safe, array $expected): void
    {
        $file = new CsvFile(
            [
                'name' => $this->getTestFilePath() . '/policy.csv',
                'spreadsheetSafe' => $safe,
            ],
        );

        $file->writeRow(['=1+1', -42, '-42', ' @example', '001']);
        $file->close();

        self::assertSame(
            [$expected],
            $this->readCsv($file->name),
            'Only opted-in formula-like text must change.',
        );
    }

    public function testThrowInvalidConfigExceptionWhenBomUsesDifferentEncoding(): void
    {
        $file = new CsvFile(
            [
                'name' => $this->getTestFilePath() . '/error.csv',
                'writeBom' => "\xFE\xFF",
            ],
        );

        $this->expectException(InvalidConfigException::class);

        $file->writeRow(['text']);
    }

    public function testThrowInvalidConfigExceptionWhenCellIsAnArray(): void
    {
        $file = new CsvFile(['name' => $this->getTestFilePath() . '/error.csv']);

        $this->expectException(InvalidConfigException::class);

        $file->writeRow([['one']]);
    }

    public function testThrowInvalidConfigExceptionWhenDownloadNameHasPathSeparators(): void
    {
        $this->mockApplication(
            ['components' => ['request' => ['scriptUrl' => '/index.php']]],
            Application::class,
        );

        $result = new ExportResult(['basePath' => $this->getTestFilePath()]);

        $file = $result->newCsvFile();

        $file->writeRow(['row']);
        $file->close();

        $this->expectException(InvalidConfigException::class);

        try {
            $result->send('folder/report.csv');
        } finally {
            self::assertFileExists(
                $file->name,
                'An invalid download name must preserve the completed result.',
            );
        }
    }

    public function testThrowInvalidConfigExceptionWhenLimitCannotFitOneRecord(): void
    {
        $grid = new CsvExporter(
            [
                'dataProvider' => new ArrayDataProvider(),
                'showFooter' => true,
                'maxEntriesPerFile' => 2,
            ],
        );

        $this->expectException(InvalidConfigException::class);

        $grid->export();
    }

    public function testThrowInvalidConfigExceptionWhenRetentionIsZero(): void
    {
        $this->expectException(InvalidConfigException::class);

        ExportResult::purgeExpired($this->getTestFilePath(), 0);
    }

    public function testThrowInvalidConfigExceptionWhenUnquotedCellContainsDelimiter(): void
    {
        $file = new CsvFile(
            [
                'name' => $this->getTestFilePath() . '/error.tsv',
                'enclosure' => '',
                'cellDelimiter' => "\t",
            ],
        );

        $this->expectException(InvalidConfigException::class);

        $file->writeRow(["two\tfields"]);
    }

    public function testThrowLogicExceptionWhenSendingAnEmptyWebResult(): void
    {
        $this->mockApplication(
            ['components' => ['request' => ['scriptUrl' => '/index.php']]],
            Application::class,
        );

        $this->expectException(LogicException::class);

        (new ExportResult())->send();
    }

    public function testUnquotedDialectWritesLiteralFieldsWithoutChangingTheirBytes(): void
    {
        $path = $this->getTestFilePath() . '/unquoted.tsv';

        $file = new CsvFile(
            [
                'name' => $path,
                'enclosure' => '',
                'cellDelimiter' => "\t",
                'rowDelimiter' => "\n",
            ],
        );

        $file->writeRow(['first', '000']);
        $file->writeRow(['second', 'niñez']);
        $file->close();

        self::assertSame(
            "first\t000\nsecond\tniñez",
            file_get_contents($path),
            'Safe fields must use the chosen TSV dialect.',
        );
    }

    /**
     * @param non-empty-string $marker
     */
    #[TestWith(['UTF-16LE', "\xFF\xFE"])]
    #[TestWith(['UTF-16BE', "\xFE\xFF"])]
    public function testUtf16OutputMatchesItsBom(string $encoding, string $marker): void
    {
        $file = new CsvFile(
            [
                'name' => $this->getTestFilePath() . '/utf16.csv',
                'encoding' => $encoding,
                'writeBom' => true,
            ],
        );

        $written = $file->writeRow(['niñez', '漢字']);

        $file->close();

        $bytes = file_get_contents($file->name);

        self::assertIsString(
            $bytes,
            'The encoded file must be readable.',
        );
        self::assertStringStartsWith(
            $marker,
            $bytes,
            'The marker must identify the requested byte order.',
        );

        $encoded = substr($bytes, strlen($marker));

        self::assertSame(
            strlen($encoded),
            $written,
            'The byte count must exclude the BOM and include transcoding.',
        );

        $decoded = mb_convert_encoding($encoded, 'UTF-8', $encoding);

        self::assertIsString(
            $decoded,
            'The encoded row must decode as text.',
        );
        self::assertSame(
            ['niñez', '漢字'],
            str_getcsv($decoded, ',', '"', ''),
            'The encoded row must parse.',
        );
    }

    #[TestWith(['csv', 'text/csv', 'report.csv'])]
    #[TestWith(['zip', 'application/zip', 'report.csv.zip'])]
    #[TestWith(['bin', 'application/octet-stream', 'report.csv.bin'])]
    public function testWebDeliveryUsesTheArtifactNameAndMimeType(string $extension, string $type, string $name): void
    {
        $this->mockApplication(
            ['components' => ['request' => ['scriptUrl' => '/index.php']]],
            Application::class,
        );

        $result = new ExportResult(
            [
                'basePath' => $this->getTestFilePath(),
                'forceArchive' => $extension !== 'csv',
            ],
        );

        if ($extension === 'bin') {
            $result->archiver = static function (array $files, string $directory): string {
                $artifact = "{$directory}/custom.bin";

                file_put_contents($artifact, 'custom archive');

                return $artifact;
            };

        }
        $file = $result->newCsvFile();

        $file->writeRow(['row']);
        $file->close();

        $artifact = $result->getResultFileName();

        self::assertNotNull(
            $artifact,
            'The response must have an artifact to send.',
        );

        $response = $result->send('report.csv');

        self::assertSame(
            $type,
            $response->headers->get('Content-Type'),
            'The MIME type must match the artifact.',
        );

        $disposition = $response->headers->get('Content-Disposition');

        self::assertIsString(
            $disposition,
            'The response must set the download disposition.',
        );
        self::assertStringContainsString(
            "filename=\"{$name}\"",
            $disposition,
            'The name must match the artifact type.',
        );
        self::assertFileExists(
            $artifact,
            'The artifact must remain available until delivery.',
        );

        $stream = $response->stream;

        self::assertIsArray(
            $stream,
            'The response must stream the file.',
        );

        $handle = $stream[0] ?? null;

        self::assertIsResource(
            $handle,
            'The response stream must be an open resource.',
        );

        fclose($handle);

        $response->trigger(Response::EVENT_AFTER_SEND);

        self::assertFileDoesNotExist(
            $artifact,
            'Delivery completion must remove the owned artifact.',
        );
    }
}
