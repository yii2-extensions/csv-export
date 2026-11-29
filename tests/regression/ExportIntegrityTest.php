<?php

declare(strict_types=1);

namespace yii2\extensions\csvexport\tests\regression;

use ErrorException;

use LogicException;
use PHPUnit\Framework\Attributes\TestWith;
use yii\base\Exception;
use yii2\extensions\csvexport\{CsvFile, ExportResult};
use yii2\extensions\csvexport\tests\support\stub\LimitedWriteStream;
use yii2\extensions\csvexport\tests\TestCase;
use ZipArchive;

/**
 * Tests byte and artifact integrity in {@see CsvFile} and {@see ExportResult}.
 */
final class ExportIntegrityTest extends TestCase
{
    public function testCustomArchiverMayReturnAnAlternateSpellingOfItsArchive(): void
    {
        $result = new ExportResult(
            [
                'basePath' => $this->getTestFilePath(),
                'forceArchive' => true,
                'archiver' => static function (array $files, string $directory): string {
                    file_put_contents("{$directory}/custom.zip", 'archive');

                    return "{$directory}/./custom.zip";
                },
            ],
        );

        $this->writeFile($result, 'source');

        self::assertSame(
            $result->getDirName() . '/./custom.zip',
            $result->getResultFileName(),
            'A separate archive must be accepted under any spelling.',
        );
    }

    public function testDeletePreservesTheConfiguredParent(): void
    {
        $base = $this->getTestFilePath();

        file_put_contents("{$base}/sentinel.txt", 'keep');

        $result = new ExportResult();

        $result->setDirName($base);

        $source = $this->writeFile($result, 'row');

        self::assertSame(
            $base,
            dirname(dirname($source)),
            'The export must use a private child of the configured parent.',
        );
        self::assertMatchesRegularExpression(
            '/^export-[0-9a-f]{32}$/D',
            basename(dirname($source)),
            'Workspaces must have the lease discovery format.',
        );

        if (DIRECTORY_SEPARATOR === '/') {
            self::assertSame(
                0o700,
                fileperms(dirname($source)) & 0o777,
                'The workspace must be owner-only.',
            );
        }

        self::assertTrue(
            $result->delete(),
            'The owned workspace must be removable.',
        );
        self::assertSame(
            'keep',
            file_get_contents($base . '/sentinel.txt'),
            'Cleanup must preserve unrelated files.',
        );
    }

    public function testDeliveryAcceptsSiblingDirectoryWithSamePrefix(): void
    {
        $result = $this->createResult();

        $this->writeFile($result, 'source');

        $destination = $result->getDirName() . '-sibling/delivered.csv';

        self::assertTrue(
            $result->move($destination),
            'A sibling path must remain a valid destination.',
        );
        self::assertSame(
            [['source']],
            $this->readCsv($destination),
            'The sibling directory must retain the full output.',
        );
    }

    #[TestWith([false], 'PHP warning')]
    #[TestWith([true], 'warning converted to exception')]
    public function testFailedMovePreservesTheOnlyCopy(bool $throwOnRenameWarning): void
    {
        $result = $this->createResult();
        $source = $this->writeFile($result, 'source');
        $destination = $this->getTestFilePath() . '/occupied';

        mkdir($destination, 0o700);
        file_put_contents($destination . '/sentinel.txt', 'untouched');

        set_error_handler(
            static function (int $severity, string $message) use ($throwOnRenameWarning): bool {
                if (!str_starts_with($message, 'rename(')) {
                    return false;
                }

                if ($throwOnRenameWarning) {
                    throw new ErrorException($message, 0, $severity);
                }

                return true;
            },
            E_WARNING,
        );

        try {
            self::assertFalse(
                $result->move($destination),
                'A directory cannot be replaced by a CSV file.',
            );
        } catch (ErrorException|Exception $failure) {
            self::assertNotSame(
                '',
                $failure->getMessage(),
                'The destination failure must report a reason.',
            );
        } finally {
            restore_error_handler();
        }

        self::assertFileExists(
            $source,
            'A failed move must leave the source file on disk.',
        );
        self::assertSame(
            [['source']],
            $this->readCsv($source),
            'The only complete copy must survive a failed move.',
        );
        self::assertSame(
            'untouched',
            file_get_contents($destination . '/sentinel.txt'),
            'The destination directory must retain its original contents.',
        );
        self::assertSame(
            [],
            glob($this->getTestFilePath() . '/.csv-grid-*'),
            'A failed move must remove its staged copy.',
        );

        $retry = $this->getTestFilePath() . '/retry.csv';

        self::assertTrue(
            $result->move($retry),
            'A valid destination must accept a retry.',
        );
        self::assertSame(
            [['source']],
            $this->readCsv($retry),
            'The retry must deliver the original rows.',
        );
    }

    public function testFailedOpenCanBeRetried(): void
    {
        $path = $this->getTestFilePath() . '/occupied';

        mkdir($path);

        $file = new CsvFile(['name' => $path]);

        try {
            $file->writeRow(['first']);

            self::fail(
                'A CSV cannot open a directory as a file.',
            );
        } catch (Exception $error) {
            self::assertSame(
                "Unable to open CSV \"{$path}\".",
                $error->getMessage(),
                'The error must identify the blocked path.',
            );
            self::assertSame(
                0,
                $file->entriesCount,
                'A failed open must leave the writer empty.',
            );
        }

        rmdir($path);

        $file->writeRow(['first']);
        $file->close();

        self::assertSame(
            [['first']],
            $this->readCsv($path),
            'The same writer must support a new open attempt.',
        );
    }

    public function testResultIncludesFilesAddedAfterResolvingSingleCsv(): void
    {
        $result = $this->createResult();
        $first = $this->writeFile($result, 'first');

        self::assertSame(
            $first,
            $result->getResultFileName(),
            'One member can be delivered directly.',
        );

        $this->writeFile($result, 'second');

        $path = $result->getResultFileName();

        self::assertNotSame(
            $first,
            $path,
            'A second member must invalidate the resolved single-file path.',
        );

        $archive = new ZipArchive();

        self::assertTrue(
            $archive->open($path, ZipArchive::CHECKCONS),
            'The updated result must be a consistent ZIP.',
        );

        try {
            self::assertSame(
                2,
                $archive->numFiles,
                'The updated ZIP must include all files.',
            );
            self::assertSame(
                '"first"',
                $archive->getFromName('data-001.csv'),
                'The original member must remain intact.',
            );
            self::assertSame(
                '"second"',
                $archive->getFromName('data-002.csv'),
                'The new member must contain its row.',
            );
        } finally {
            $archive->close();
        }
    }

    public function testThrowExceptionWhenCsvFlushFails(): void
    {
        $scheme = 'csvexportflush';

        self::assertTrue(
            stream_wrapper_register($scheme, LimitedWriteStream::class),
            'The flush fixture must register.',
        );

        try {
            $file = new class (['name' => $scheme . '://200/fail-flush']) extends CsvFile {
                public function open(): bool
                {
                    $stream = fopen($this->name, 'wb');

                    if ($stream === false) {
                        throw new Exception('The fixture could not be opened.');
                    }

                    $this->fileHandler = $stream;

                    return true;
                }
            };

            $file->writeRow(['row']);

            $this->expectException(Exception::class);
            $this->expectExceptionMessageMatches(
                '/^' . preg_quote('Unable to finalize CSV "' . $file->name . '".', '/') . '$/D',
            );

            $file->close();
        } finally {
            stream_wrapper_unregister($scheme);
        }
    }

    #[TestWith(['/', '/./'], 'dot segment in the archiver result')]
    #[TestWith(['/./', '/'], 'dot segment in the source name')]
    public function testThrowExceptionWhenCustomArchiverReturnsAnAlternateSpellingOfASource(
        string $sourceSeparator,
        string $resultSeparator,
    ): void {
        $result = new ExportResult(
            [
                'basePath' => $this->getTestFilePath(),
                'forceArchive' => true,
                'archiver' => static fn(array $files, string $directory): string => $directory
                    . $resultSeparator
                    . 'data-001.csv',
            ],
        );

        $file = $result->newCsvFile();

        $file->name = $result->getDirName() . $sourceSeparator . 'data-001.csv';

        $file->writeRow(['source']);
        $file->close();

        $this->expectException(Exception::class);
        $this->expectExceptionMessage(
            'The archiver must return a readable file in the private export directory.',
        );

        $result->getResultFileName();
    }

    public function testThrowExceptionWhenCustomArchiverReturnsAnotherDirectory(): void
    {
        $outside = $this->getTestFilePath() . '/other.zip';

        file_put_contents($outside, 'unrelated');

        $result = new ExportResult(
            [
                'basePath' => $this->getTestFilePath(),
                'forceArchive' => true,
                'archiver' => static fn(): string => $outside,
            ],
        );

        $this->writeFile($result, 'source');

        $this->expectException(Exception::class);

        $result->getResultFileName();
    }

    public function testThrowExceptionWhenOnlyMemberIsUnfinished(): void
    {
        $result = $this->createResult();

        $file = $result->newCsvFile();

        $file->writeRow(['not finalized']);

        $this->expectException(Exception::class);

        $result->getResultFileName();
    }

    #[TestWith([0], 'zero-byte write')]
    #[TestWith([2], 'partial write followed by zero progress')]
    public function testThrowExceptionWhenWritingCannotComplete(int $writableBytes): void
    {
        $scheme = 'csvexporttestwrite';

        self::assertTrue(
            stream_wrapper_register($scheme, LimitedWriteStream::class),
            'The bounded write fixture must register.',
        );

        try {
            $file = new class (['name' => $scheme . '://' . $writableBytes]) extends CsvFile {
                public function open(): bool
                {
                    $stream = fopen($this->name, 'wb');
                    if ($stream === false) {
                        throw new Exception('The fixture could not be opened.');
                    }
                    $this->fileHandler = $stream;

                    return true;
                }
            };

            try {
                $written = $file->writeRow(['complete field']);

                self::fail(
                    "The write returned {$written} bytes instead of reporting an I/O failure.",
                );
            } catch (Exception $error) {
                self::assertSame(
                    "Unable to complete write to CSV \"{$file->name}\".",
                    $error->getMessage(),
                    'The error must identify the incomplete output.',
                );
                self::assertSame(
                    0,
                    $file->entriesCount,
                    'Only fully written rows count as entries.',
                );
            } finally {
                $file->close();
            }
        } finally {
            stream_wrapper_unregister($scheme);
        }
    }

    public function testThrowExceptionWhenZipCloseFails(): void
    {
        $result = new class (['basePath' => $this->getTestFilePath(), 'forceArchive' => true]) extends ExportResult {
            protected function createZipArchive(): ZipArchive
            {
                return new class extends ZipArchive {
                    public function close(): bool
                    {
                        parent::close();
                        return false;
                    }
                };
            }
        };

        $source = $this->writeFile($result, 'recoverable');

        try {
            $result->getResultFileName();

            self::fail(
                'A failed ZIP close must prevent publication.',
            );
        } catch (Exception $error) {
            self::assertSame(
                'Unable to finalize the export ZIP.',
                $error->getMessage(),
                'The ZIP close failure must surface.',
            );
            self::assertSame(
                [['recoverable']],
                $this->readCsv($source),
                'The source row must survive.',
            );
            self::assertSame(
                [],
                glob($result->getDirName() . '/*.zip'),
                'The destination ZIP must remain unpublished.',
            );
            self::assertSame(
                [],
                glob($result->getDirName() . '/.csv-grid-*'),
                'The staged ZIP must be removed.',
            );
        }
    }

    public function testThrowExceptionWhenZipMemberIsMissing(): void
    {
        $result = $this->createResult();
        $source = $this->writeFile($result, 'preserved');

        $missing = $result->newCsvFile()->name;

        self::assertFileDoesNotExist(
            $missing,
            'The second registered member must be absent.',
        );

        set_error_handler(
            static fn(int $severity, string $message): bool => str_starts_with($message, 'ZipArchive::addFile()'),
            E_WARNING,
        );

        try {
            $result->getResultFileName();

            self::fail(
                'The result must report the missing member instead of returning a ZIP path.',
            );
        } catch (Exception) {
            self::assertSame(
                [['preserved']],
                $this->readCsv($source),
                'Archiving must preserve the complete member.',
            );
            self::assertSame(
                [],
                glob($result->getDirName() . '/*.zip'),
                'A rejected ZIP must not leave an incomplete artifact.',
            );
        } finally {
            restore_error_handler();
        }
    }

    public function testThrowInvalidConfigExceptionWhenDeliveringInsideWorkspace(): void
    {
        $result = $this->createResult();

        $this->writeFile($result, 'source');

        $this->expectException(\yii\base\InvalidConfigException::class);

        $result->copy($result->getDirName() . '/nested/destination.csv');
    }

    public function testThrowLogicExceptionWhenWritingAfterClosingUnusedWriter(): void
    {
        $path = $this->getTestFilePath() . '/existing.csv';

        file_put_contents($path, 'untouched');

        $file = new CsvFile(['name' => $path]);

        $file->close();

        self::assertFalse(
            $file->isComplete(),
            'Closing an unused writer must not claim an existing file.',
        );

        $this->expectException(LogicException::class);

        try {
            $file->writeRow(['new']);
        } finally {
            self::assertSame(
                'untouched',
                file_get_contents($path),
                'A closed writer must not truncate the file.',
            );
        }
    }

    public function testThrowLogicExceptionWhenWritingToClosedCsv(): void
    {
        $file = new CsvFile(['name' => $this->getTestFilePath() . '/final.csv']);

        $file->writeRow(['committed']);
        $file->close();

        try {
            $file->writeRow(['new row']);

            self::fail(
                'A finalized CSV must reject further writes.',
            );
        } catch (LogicException) {
            self::assertSame(
                1,
                $file->entriesCount,
                'The finalized row count must remain stable.',
            );
            self::assertSame(
                [['committed']],
                $this->readCsv($file->name),
                'Closing must protect the finalized bytes.',
            );
        }
    }

    private function createResult(): ExportResult
    {
        return new ExportResult(['basePath' => $this->getTestFilePath()]);
    }

    private function writeFile(ExportResult $result, string $value): string
    {
        $file = $result->newCsvFile();

        $file->writeRow([$value]);
        $file->close();

        return $file->name;
    }
}
