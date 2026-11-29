<?php

declare(strict_types=1);

namespace yii2\extensions\csvexport\tests;

use yii\base\InvalidConfigException;
use yii\helpers\FileHelper;
use yii2\extensions\csvexport\ExportResult;
use ZipArchive;

use function sprintf;

/**
 * Tests the export behavior of {@see ExportResult}.
 */
class ExportResultTest extends TestCase
{
    public function testArchiveResultFileName(): void
    {
        $exportResult = $this->createExportResult();

        $file = $exportResult->newCsvFile();

        $file->writeRow(['first']);
        $file->close();

        $file = $exportResult->newCsvFile();

        $file->writeRow(['second']);
        $file->close();

        $archiveFile = $exportResult->getResultFileName();

        self::assertNotNull(
            $archiveFile,
            'The archive must have an output path.',
        );
        self::assertFileExists(
            $archiveFile,
            'The ZIP file must exist on disk.',
        );

        $archive = new ZipArchive();

        self::assertTrue(
            $archive->open($archiveFile, ZipArchive::CHECKCONS),
            'The ZIP must open consistently.',
        );

        try {
            self::assertSame(
                2,
                $archive->numFiles,
                'The ZIP must contain both registered members.',
            );
            self::assertSame(
                '"first"',
                $archive->getFromName('data-001.csv'),
                'The first member must contain its row.',
            );
            self::assertSame(
                '"second"',
                $archive->getFromName('data-002.csv'),
                'The second member must contain its row.',
            );
        } finally {
            $archive->close();
        }
    }

    public function testArchiveResultFileNameCallback(): void
    {
        $exportResult = $this->createExportResult();

        /** @param list<string> $files */
        $exportResult->archiver = static function (array $files, string $dirName): string {
            $output = $dirName . '/mock.archive';

            file_put_contents($output, implode("\n", array_map(self::memberName(...), $files)));

            return $output;
        };

        $file = $exportResult->newCsvFile();

        $file->writeRow(['first']);
        $file->close();

        $file = $exportResult->newCsvFile();

        $file->writeRow(['second']);
        $file->close();

        $archiveFile = $exportResult->getResultFileName();

        self::assertNotNull(
            $archiveFile,
            'The archive must have an output path.',
        );
        self::assertSame(
            'mock.archive',
            basename($archiveFile),
            'The configured archiver must supply the result path.',
        );
        self::assertSame(
            "data-001.csv\ndata-002.csv",
            file_get_contents($archiveFile),
            'Both files must reach the archiver.',
        );
    }

    public function testAutoDelete(): void
    {
        $exportResult = $this->createExportResult();

        $file = $exportResult->newCsvFile();

        $file->writeRow(['foo']);
        $file->close();

        $fileName = $file->name;
        $dirName = $exportResult->getDirName();

        unset($exportResult);

        self::assertDirectoryDoesNotExist(
            $dirName,
            'Destruction must remove the owned directory.',
        );
        self::assertFileDoesNotExist(
            $fileName,
            'Destruction must remove the owned CSV.',
        );
    }

    public function testCopy(): void
    {
        $exportResult = $this->createExportResult();

        $file = $exportResult->newCsvFile();

        $file->writeRow(['foo']);
        $file->close();

        $destinationFileName = $this->getTestFilePath() . '/destination.csv';

        self::assertTrue(
            $exportResult->copy($destinationFileName),
            'The destination must accept a copy.',
        );
        self::assertSame(
            [['foo']],
            $this->readCsv($destinationFileName),
            'The copy must contain the original row.',
        );
        self::assertFileExists(
            $file->name,
            'Copying must preserve the original file.',
        );
    }

    public function testDelete(): void
    {
        $exportResult = $this->createExportResult();

        $file = $exportResult->newCsvFile();

        $file->writeRow(['foo']);
        $file->close();

        $directory = $exportResult->getDirName();

        self::assertTrue(
            $exportResult->delete(),
            'Deleting an owned result must succeed.',
        );
        self::assertFileDoesNotExist(
            $file->name,
            'Deletion must remove the owned CSV.',
        );
        self::assertDirectoryDoesNotExist(
            $directory,
            'Deletion must remove the owned directory.',
        );
        self::assertNull(
            $exportResult->getResultFileName(),
            'A deleted result must not resolve a cached file.',
        );
        self::assertFalse(
            $exportResult->delete(),
            'Repeated cleanup must be a no-op.',
        );
    }

    public function testForceArchive(): void
    {
        $exportResult = $this->createExportResult();

        $exportResult->forceArchive = true;
        /** @param list<string> $files */
        $exportResult->archiver = static function (array $files, string $dirName): string {
            $output = $dirName . '/force.archive';

            file_put_contents($output, implode("\n", array_map(self::memberName(...), $files)));

            return $output;
        };

        $file = $exportResult->newCsvFile();

        $file->writeRow(['first']);
        $file->close();

        $archiveFile = $exportResult->getResultFileName();

        self::assertNotNull(
            $archiveFile,
            'The archive must have an output path.',
        );
        self::assertSame(
            'force.archive',
            basename($archiveFile),
            'A single member must go through the configured archiver.',
        );
    }

    public function testGeneratedDirectoryIsStableAndDistinctWithStrictTypes(): void
    {
        $first = $this->createExportResult();
        $second = $this->createExportResult();

        $directory = $first->getDirName();

        self::assertSame(
            $this->getTestFilePath(),
            dirname($directory),
            'The directory must use the configured base.',
        );
        self::assertSame(
            $directory,
            $first->getDirName(),
            'The result must retain its generated directory name.',
        );
        self::assertNotSame(
            $directory,
            $second->getDirName(),
            'Different results must have distinct directory names.',
        );
    }

    public function testMove(): void
    {
        $exportResult = $this->createExportResult();

        $file = $exportResult->newCsvFile();

        $file->writeRow(['foo']);
        $file->close();

        $destinationFileName = $this->getTestFilePath() . '/destination.csv';

        self::assertTrue(
            $exportResult->move($destinationFileName),
            'The destination must accept the move.',
        );
        self::assertSame(
            [['foo']],
            $this->readCsv($destinationFileName),
            'The destination must contain the original row.',
        );
        self::assertFileDoesNotExist(
            $file->name,
            'A successful move must remove the temporary copy.',
        );
    }

    public function testNewCsvFile(): void
    {
        $exportResult = $this->createExportResult();

        $file = $exportResult->newCsvFile(['cellDelimiter' => '#']);

        self::assertSame(
            '#',
            $file->cellDelimiter,
            'The writer must use the configured delimiter.',
        );

        $file->writeRow(['foo']);
        $file->close();

        $files = FileHelper::findFiles($exportResult->getDirName(), ['only' => ['*.csv']]);

        self::assertCount(
            1,
            $files,
            'The result directory must contain the created file.',
        );
    }

    public function testNewCsvFileUsesZeroPaddedSequenceWithStrictTypes(): void
    {
        $result = $this->createExportResult();

        $result->fileBaseName = 'export';

        for ($index = 1; $index <= 1000; $index++) {
            $file = $result->newCsvFile();

            if (in_array($index, [1, 9, 10, 99, 100, 999, 1000], true)) {
                self::assertSame(
                    sprintf('export-%03d.csv', $index),
                    basename($file->name),
                    'CSV sequence numbers must preserve padding without truncating four-digit indexes.',
                );
            }
        }
    }

    public function testResultFileName(): void
    {
        $exportResult = $this->createExportResult();

        $file = $exportResult->newCsvFile();

        $file->writeRow(['foo']);
        $file->close();

        self::assertSame(
            $file->name,
            $exportResult->getResultFileName(),
            'One CSV must be delivered directly.',
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid.
     *
     * @return ExportResult Export result instance.
     */
    protected function createExportResult(): ExportResult
    {
        $exportResult = new ExportResult();

        $exportResult->basePath = $this->getTestFilePath();

        return $exportResult;
    }
    private static function memberName(mixed $file): string
    {
        self::assertIsString(
            $file,
            'The archiver must receive member paths.',
        );

        return basename($file);
    }

}
