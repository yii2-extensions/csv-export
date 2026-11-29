<?php

declare(strict_types=1);

namespace yii2\extensions\csvexport\tests;

use yii2\extensions\csvexport\CsvFile;
use yii2\extensions\csvexport\tests\support\FilesystemFaults;

use function strlen;

/**
 * Tests the export behavior of {@see CsvFile}.
 */
class CsvFileTest extends TestCase
{
    public function testCsvRoundTrip(): void
    {
        $csvFile = $this->createCsvFile();

        $rows = [
            ['0', '', 'niñez', '00101'],
            ['comma,inside', 'a "quote"', "first\r\nsecond", 'c:\\notes'],
        ];

        foreach ($rows as $row) {
            $csvFile->writeRow($row);
        }

        $csvFile->close();

        self::assertSame(
            $rows,
            $this->readCsv($csvFile->name),
            'The parser must recover every field verbatim.',
        );
    }

    public function testEscapeValue(): void
    {
        $csvFile = $this->createCsvFile();

        $csvFile->writeRow(['"quoted"']);
        $csvFile->close();

        $expectedContent = '"""quoted"""';

        self::assertSame(
            $expectedContent,
            file_get_contents($csvFile->name),
            'Embedded quotes must be doubled.',
        );
    }

    public function testWriteBom(): void
    {
        $csvFile = $this->createCsvFile();

        $csvFile->writeBom = true;

        $csvFile->writeRow(
            [
                'cell-1',
                'cell-2',
            ],
        );
        $csvFile->writeRow(
            [
                'cell-1',
                'cell-2',
            ],
        );
        $csvFile->close();

        $expectedContent = pack('CCC', 0xef, 0xbb, 0xbf) . '"cell-1","cell-2"' . "\r\n" . '"cell-1","cell-2"';

        self::assertSame(
            $expectedContent,
            file_get_contents($csvFile->name),
            'The UTF-8 BOM must appear exactly once.',
        );

        $csvFile = $this->createCsvFile();

        $csvFile->writeBom = 'BOM';

        $csvFile->writeRow(
            [
                'cell-1',
                'cell-2',
            ],
        );
        $csvFile->writeRow(
            [
                'cell-1',
                'cell-2',
            ],
        );
        $csvFile->close();

        $expectedContent = "BOM\"cell-1\",\"cell-2\"\r\n\"cell-1\",\"cell-2\"";

        self::assertSame(
            $expectedContent,
            file_get_contents($csvFile->name),
            'The configured BOM must appear exactly once.',
        );
    }

    public function testWriteRow(): void
    {
        $csvFile = $this->createCsvFile();

        $expectedContent = '"cell-1","cell-2"';

        FilesystemFaults::$writeByteBudget = strlen($expectedContent);

        try {
            $csvFile->writeRow(['cell-1', 'cell-2']);
            $csvFile->close();

            self::assertSame(
                0,
                FilesystemFaults::$writeByteBudget,
                'A row must write exactly its encoded byte count.',
            );
        } finally {
            FilesystemFaults::reset();
        }

        self::assertSame(
            1,
            $csvFile->entriesCount,
            'One write must count as one entry.',
        );
        self::assertFileExists(
            $csvFile->name,
            'The row must be saved to disk.',
        );
        self::assertSame(
            $expectedContent,
            file_get_contents($csvFile->name),
            'The file must contain both fields.',
        );
    }
    /**
     * @return CsvFile CSV file instance.
     */
    protected function createCsvFile(): CsvFile
    {
        $file = new CsvFile();

        $file->name = $this->getTestFilePath() . DIRECTORY_SEPARATOR . 'test.csv';

        return $file;
    }
}
