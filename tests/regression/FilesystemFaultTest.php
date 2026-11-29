<?php

declare(strict_types=1);

namespace yii2\extensions\csvexport\tests\regression;

use ErrorException;
use LogicException;
use PHPUnit\Framework\Attributes\TestWith;
use yii\base\Exception;
use yii\base\InvalidConfigException;
use yii2\extensions\csvexport\{CsvFile, ExportResult};
use yii2\extensions\csvexport\tests\support\FilesystemFaults;
use yii2\extensions\csvexport\tests\support\stub\{FailingCloseCsvFile, FaultyZipResult};
use yii2\extensions\csvexport\tests\TestCase;
use ZipArchive;

use function strlen;

/**
 * Verifies recovery and ownership when a single filesystem operation fails during a real export.
 */
final class FilesystemFaultTest extends TestCase
{
    public function testDeleteClosesAnOpenWriterBeforeRemovingTheFile(): void
    {
        $path = $this->getTestFilePath() . '/writer.csv';

        $file = new CsvFile(['name' => $path]);

        $file->writeRow(['committed']);

        self::assertTrue(
            $file->delete(),
            'An open file must be removable.',
        );
        self::assertFileDoesNotExist(
            $path,
            'Deletion must remove the named file.',
        );

        $this->expectException(LogicException::class);

        $file->writeRow(['after deletion']);
    }

    public function testDestinationResolverCanBeOverridden(): void
    {
        $result = new class (['basePath' => $this->getTestFilePath()]) extends ExportResult {
            protected function prepareDestinationFileName(string $destinationFileName): string
            {
                return parent::prepareDestinationFileName($destinationFileName . '.csv');
            }
        };

        $this->writeSource($result);

        $parent = $this->getTestFilePath() . '/delivery';

        self::assertTrue(
            $result->copy("{$parent}/resolved"),
            'A custom resolver must supply the destination.'
        );
        self::assertSame(
            [['source']],
            $this->readCsv($parent . '/resolved.csv'),
            'Only the resolved name must receive the copy.',
        );

        if (DIRECTORY_SEPARATOR === '/') {
            self::assertSame(
                0o700,
                fileperms($parent) & 0o777,
                'An automatically created destination parent must be private.',
            );
        }
    }

    public function testDestructorContainsWorkspaceRemovalFailure(): void
    {
        $result = $this->createResult();

        $directory = $result->getDirName();

        FilesystemFaults::failOnce('rmdir', $directory);

        unset($result);

        self::assertDirectoryExists(
            $directory,
            'The simulated removal failure must leave the workspace on disk.',
        );
    }

    public function testDestructorContainsWriterFlushFailure(): void
    {
        $path = $this->getTestFilePath() . '/writer.csv';

        $file = new CsvFile(['name' => $path]);

        $file->writeRow(['committed']);

        FilesystemFaults::failOnce('fflush');

        unset($file);

        self::assertSame(
            [['committed']],
            $this->readCsv($path),
            'Destruction must release the file even when flushing reports a failure.',
        );
    }

    public function testFailedCopyOfAnEmptyCsvCannotReplaceExistingDestination(): void
    {
        $result = $this->createResult();

        $file = $result->newCsvFile();

        $file->open();
        $file->close();

        $destination = $this->getTestFilePath() . '/published.csv';

        file_put_contents($destination, 'previous');

        FilesystemFaults::failOnce('copy', $file->name);

        self::assertFalse(
            $result->move($destination),
            'An empty staged file cannot justify ignoring a copy failure.',
        );
        self::assertSame(
            'previous',
            file_get_contents($destination),
            'A failed copy must preserve an existing destination.',
        );
        self::assertFileExists(
            $file->name,
            'A failed copy must preserve the completed empty source.',
        );
    }

    #[TestWith(['filesize'])]
    #[TestWith(['copy'])]
    public function testFailedCopyPreservesAnExistingDestinationAndSource(string $operation): void
    {
        $result = $this->createResult();
        $source = $this->writeSource($result);

        $destination = $this->getTestFilePath() . '/published.csv';

        file_put_contents($destination, 'previous');

        FilesystemFaults::failOnce($operation, $source);

        self::assertFalse(
            $result->move($destination),
            'An incomplete move must report failure.',
        );
        self::assertSame(
            'previous',
            file_get_contents($destination),
            'A failed move must not replace the existing output.',
        );
        self::assertSame(
            [['source']],
            $this->readCsv($source),
            'A failed move must retain the complete source.',
        );
        self::assertSame(
            [],
            glob(dirname($destination) . '/.csv-grid-*'),
            'A failed copy must leave no provisional file.',
        );
    }

    public function testPositiveShortWritesAdvanceUntilTheRowIsComplete(): void
    {
        $result = $this->createResult();

        $file = $result->newCsvFile();

        $expectedBytes = strlen('"a multibyte row","niñez"');

        FilesystemFaults::$writeChunkBytes = 3;
        FilesystemFaults::$writeByteBudget = $expectedBytes;

        $written = $file->writeRow(['a multibyte row', 'niñez']);

        $file->close();

        self::assertSame(
            $expectedBytes,
            $written,
            'The write count must include every encoded byte.',
        );
        self::assertSame(
            0,
            FilesystemFaults::$writeByteBudget,
            'Short writes must consume only the expected bytes.',
        );
        self::assertSame(
            1,
            $file->entriesCount,
            'The short writes must create only one record.',
        );
        self::assertSame(
            [['a multibyte row', 'niñez']],
            $this->readCsv($result->getResultFileName()),
            'Each successive write must deliver the remaining bytes.',
        );
    }

    public function testPurgeContinuesPastFreshUnmarkedAndUnavailableEntries(): void
    {
        $parent = $this->getTestFilePath();

        $regularFile = "{$parent}/export-" . str_repeat('0', 32);

        file_put_contents($regularFile, 'ordinary file');

        $fresh = $this->createCandidate('a', time());
        $unmarked = $this->createCandidate('b', null);
        $busyMarker = $this->createCandidate('c', time() - 120);
        $expired = $this->createCandidate('d', time() - 120);

        FilesystemFaults::failOnce('fopen', $busyMarker . DIRECTORY_SEPARATOR . '.csv-grid.lock');

        self::assertSame(
            1,
            ExportResult::purgeExpired($parent, 60),
            'Only the expired and available workspace may be removed.',
        );
        self::assertDirectoryDoesNotExist(
            $expired,
            'A skipped workspace must not end the scan.',
        );
        self::assertDirectoryExists(
            $fresh,
            'A fresh workspace must remain.',
        );
        self::assertDirectoryExists(
            $unmarked,
            'A workspace without a marker must remain.',
        );
        self::assertDirectoryExists(
            $busyMarker,
            'An unavailable marker must leave its workspace in place.',
        );
        self::assertFileExists(
            $regularFile,
            'An ordinary file must be ignored.',
        );
    }

    #[TestWith([''], 'workspace directory')]
    #[TestWith([DIRECTORY_SEPARATOR . 'nested'], 'nested directory')]
    public function testPurgeRestoresTheMarkerWhenRemovalLeavesTheWorkspace(string $blocked): void
    {
        $parent = $this->getTestFilePath();
        $touched = time() - 120;
        $directory = $this->createNestedCandidate($touched);

        FilesystemFaults::failOnce('rmdir', $directory . $blocked);

        set_error_handler(
            static fn(int $severity, string $message): bool => str_starts_with($message, 'rmdir('),
            E_WARNING,
        );

        try {
            self::assertSame(
                0,
                ExportResult::purgeExpired($parent, 60),
                'A workspace left on disk must not be counted.',
            );
        } finally {
            restore_error_handler();
        }

        clearstatcache();

        self::assertSame(
            $touched,
            filemtime($directory . DIRECTORY_SEPARATOR . '.csv-grid.lock'),
            'The marker must be restored with its expiry time.',
        );
        self::assertSame(
            1,
            ExportResult::purgeExpired($parent, 60),
            'A later purge must retry the restored workspace.',
        );
        self::assertDirectoryDoesNotExist(
            $directory,
            'The retry must remove the workspace.',
        );
    }

    #[TestWith([false, false], 'default move')]
    #[TestWith([true, true], 'explicit copy')]
    public function testSaveAsSelectsMoveOrCopy(bool $useCopy, bool $sourceRemains): void
    {
        $result = $this->createResult();
        $source = $this->writeSource($result);

        $destination = $this->getTestFilePath() . '/published.csv';

        $saved = $useCopy ? $result->saveAs($destination, false) : $result->saveAs($destination);

        self::assertTrue(
            $saved,
            'A complete export must be saved.',
        );
        self::assertSame(
            $sourceRemains,
            is_file($source),
            'Only copying must keep the temporary source.',
        );
        self::assertSame(
            [['source']],
            $this->readCsv($destination),
            'Both modes must publish identical rows.',
        );
    }

    public function testThrowErrorExceptionWhenPurgeRemovalFailsUnderAnErrorHandler(): void
    {
        $parent = $this->getTestFilePath();
        $touched = time() - 120;
        $directory = $this->createNestedCandidate($touched);

        FilesystemFaults::failOnce('rmdir', $directory . DIRECTORY_SEPARATOR . 'nested');

        set_error_handler(
            static function (int $severity, string $message): bool {
                if (!str_starts_with($message, 'rmdir(')) {
                    return false;
                }

                throw new ErrorException($message, 0, $severity);
            },
            E_WARNING,
        );

        $this->expectException(ErrorException::class);

        try {
            ExportResult::purgeExpired($parent, 60);
        } finally {
            restore_error_handler();

            clearstatcache();

            self::assertSame(
                $touched,
                filemtime($directory . DIRECTORY_SEPARATOR . '.csv-grid.lock'),
                'The marker must be restored with its expiry time.',
            );
        }
    }

    #[TestWith(['open', 'Unable to open the export ZIP.'])]
    #[TestWith(['add', 'Unable to add a member to the export ZIP.'])]
    #[TestWith(['rename', 'Unable to publish the completed export ZIP.'])]
    public function testThrowExceptionWhenArchiveCannotBePublished(string $operation, string $message): void
    {
        $result = new FaultyZipResult(
            [
                'basePath' => $this->getTestFilePath(),
                'forceArchive' => true,
            ],
        );

        $result->operation = $operation;

        $source = $this->writeSource($result);

        $directory = $result->getDirName();

        if ($operation === 'rename') {
            FilesystemFaults::failOnce('rename', $directory . DIRECTORY_SEPARATOR . 'data.zip');
        }

        $this->expectException(Exception::class);
        $this->expectExceptionMessage($message);

        try {
            $result->getResultFileName();
        } finally {
            self::assertSame(
                [['source']],
                $this->readCsv($source),
                'An archive failure must retain the source rows.',
            );
            self::assertSame(
                [],
                glob($directory . '/*.zip'),
                'An archive failure must leave no published ZIP.',
            );
            self::assertSame(
                [],
                glob($directory . '/.csv-grid-*'),
                'An archive failure must leave no provisional ZIP.',
            );
        }
    }
    public function testThrowExceptionWhenCleanupAndWriterCloseBothFail(): void
    {
        $result = $this->createResult();

        $writer = $result->newCsvFile(['class' => FailingCloseCsvFile::class, 'failure' => 'close failure']);

        $writer->writeRow(['row']);

        $directory = $result->getDirName();

        FilesystemFaults::failOnce('rmdir', $directory);

        try {
            $result->delete();

            self::fail(
                'A failed cleanup must be reported.',
            );
        } catch (Exception $error) {
            self::assertSame(
                'Unable to remove the private export directory.',
                $error->getMessage(),
                'The cleanup failure must take precedence.',
            );
            self::assertSame(
                'close failure',
                $error->getPrevious()?->getMessage(),
                'The close failure must remain chained.',
            );
        }

        self::assertSame(
            $directory,
            $result->getDirName(),
            'A failed cleanup must keep the workspace for a retry.',
        );
    }

    public function testThrowExceptionWhenCustomArchiverResultCannotBeResolved(): void
    {
        $result = new ExportResult(
            [
                'basePath' => $this->getTestFilePath(),
                'forceArchive' => true,
                'archiver' => static function (array $files, string $directory): string {
                    file_put_contents("{$directory}/custom.zip", 'archive');

                    return "{$directory}/custom.zip";
                },
            ],
        );

        $this->writeSource($result);

        FilesystemFaults::failOnce('realpath', $result->getDirName() . '/custom.zip');

        $this->expectException(Exception::class);
        $this->expectExceptionMessage(
            'The archiver must return a readable file in the private export directory.',
        );

        $result->getResultFileName();
    }

    public function testThrowExceptionWhenDestinationCannotBeResolved(): void
    {
        $result = $this->createResult();
        $source = $this->writeSource($result);
        $parent = $this->getTestFilePath();

        FilesystemFaults::failOnce('realpath', $parent);

        $this->expectException(Exception::class);
        $this->expectExceptionMessage(
            'Unable to prepare the destination for the export.',
        );

        try {
            $result->move($parent . '/destination.csv');
        } finally {
            self::assertSame(
                [['source']],
                $this->readCsv($source),
                'An unavailable destination must retain the source.',
            );
        }
    }

    public function testThrowExceptionWhenDirectoryRemovalFailsAndRetrySucceeds(): void
    {
        $result = $this->createResult();
        $directory = $result->getDirName();

        FilesystemFaults::failOnce('rmdir', $directory);

        try {
            $result->delete();

            self::fail(
                'A directory left on disk must be reported.',
            );
        } catch (Exception $error) {
            self::assertSame(
                'Unable to remove the private export directory.',
                $error->getMessage(),
                'Cleanup must report the leftover workspace.',
            );
        }

        self::assertDirectoryExists(
            $directory,
            'The failed removal must remain observable.',
        );
        self::assertTrue(
            $result->delete(),
            'The same result must be able to retry cleanup.',
        );
        self::assertDirectoryDoesNotExist(
            $directory,
            'The second cleanup must remove the workspace.',
        );
    }

    public function testThrowExceptionWhenGivenAnUnownedFinalizedFile(): void
    {
        $path = $this->getTestFilePath() . '/external.csv';

        $csv = new CsvFile(['name' => $path]);

        $csv->writeRow(['external']);
        $csv->close();

        $result = new ExportResult(['csvFiles' => [$csv]]);

        $this->expectException(Exception::class);

        try {
            $result->getResultFileName();
        } finally {
            unset($result);

            self::assertSame(
                [['external']],
                $this->readCsv($path),
                'An unowned CSV must never be removed.',
            );
        }
    }

    public function testThrowExceptionWhenPurgeCannotListParent(): void
    {
        $parent = $this->getTestFilePath();

        FilesystemFaults::failOnce('scandir', $parent);

        $this->expectException(Exception::class);

        ExportResult::purgeExpired($parent, 60);
    }

    #[TestWith([false, 'Unable to stage the export.'])]
    #[TestWith([true, 'Unable to stage the export beside its destination.'])]
    public function testThrowExceptionWhenStagingCannotUseTheDestinationDirectory(bool $alternate, string $message): void
    {
        $result = $this->createResult();
        $source = $this->writeSource($result);
        $parent = $this->getTestFilePath();

        $alternateDirectory = "{$parent}/alternate";

        mkdir($alternateDirectory);

        if ($alternate) {
            FilesystemFaults::$alternateStagingDirectory = $alternateDirectory;
        } else {
            FilesystemFaults::failOnce('tempnam', $parent);
        }

        $this->expectException(Exception::class);
        $this->expectExceptionMessage(
            $message,
        );

        try {
            $result->move($parent . '/destination.csv');
        } finally {
            self::assertSame(
                [],
                glob("{$alternateDirectory}/.csv-grid-*"),
                'A fallback staging file must be removed.',
            );
            self::assertFileDoesNotExist(
                "{$parent}/destination.csv",
                'A failed stage must leave the destination absent.',
            );
            self::assertSame(
                [['source']],
                $this->readCsv($source),
                'A failed stage must retain the source.',
            );
        }
    }

    #[TestWith(['realpath', 'Unable to prepare the export workspace.'])]
    #[TestWith(['mkdir', 'Unable to create a private export directory.'])]
    #[TestWith(['lstat', 'Unable to identify the private export directory.'])]
    #[TestWith(['fopen', 'Unable to create the export lease.'])]
    #[TestWith(['flock', 'Unable to lock the export workspace.'])]
    public function testThrowExceptionWhenWorkspaceCannotBeAcquired(string $operation, string $message): void
    {
        $result = $this->createResult();

        FilesystemFaults::failOnce($operation);

        try {
            $result->getDirName();

            self::fail(
                'An unavailable workspace must not be returned.',
            );
        } catch (Exception $failure) {
            self::assertSame(
                $message,
                $failure->getMessage(),
                'The failed workspace operation must be reported.',
            );
        }

        self::assertSame(
            [],
            glob($this->getTestFilePath() . '/export-*'),
            'A failed workspace allocation must leave no private directory.',
        );
        self::assertDirectoryExists(
            $result->getDirName(),
            'Workspace allocation must be retryable.',
        );
    }

    public function testThrowExceptionWhenWriterCloseFailsAfterClosingEveryWriter(): void
    {
        $result = $this->createResult();

        $first = $result->newCsvFile(['class' => FailingCloseCsvFile::class, 'failure' => 'first']);
        $second = $result->newCsvFile(['class' => FailingCloseCsvFile::class, 'failure' => 'second']);
        $open = $result->newCsvFile();

        $first->writeRow(['first']);
        $second->writeRow(['second']);
        $open->writeRow(['open']);

        $directory = $result->getDirName();

        try {
            $result->delete();

            self::fail(
                'A writer close failure must be reported.',
            );
        } catch (Exception $error) {
            self::assertSame(
                'first',
                $error->getMessage(),
                'The first close failure must be reported.',
            );
        }

        self::assertDirectoryDoesNotExist(
            $directory,
            'Cleanup must still remove the workspace.',
        );
        self::assertSame(
            [],
            $result->csvFiles,
            'Cleanup must reset the registered writers.',
        );
        self::assertFalse(
            $result->delete(),
            'Cleanup must release the workspace.',
        );

        $this->expectException(LogicException::class);

        $open->writeRow(['after cleanup']);
    }

    public function testThrowInvalidConfigExceptionWhenBuiltInArchiverIsUnavailable(): void
    {
        $result = $this->createResult();

        $this->writeSource($result);

        $result->forceArchive = true;

        FilesystemFaults::failOnce('class_exists', ZipArchive::class);

        $this->expectException(InvalidConfigException::class);
        $this->expectExceptionMessage(
            'Install ext-zip or configure an export archiver.',
        );

        $result->getResultFileName();
    }

    public function testThrowInvalidConfigExceptionWhenWriterDoesNotExtendCsvFile(): void
    {
        $this->expectException(InvalidConfigException::class);

        $this->createResult()->newCsvFile(['class' => \stdClass::class]);
    }

    public function testThrowLogicExceptionWhenChangingAnAllocatedWorkspace(): void
    {
        $result = $this->createResult();
        $directory = $result->getDirName();

        $this->expectException(LogicException::class);

        try {
            $result->setDirName($this->getTestFilePath() . '/alternate');
        } finally {
            self::assertSame(
                $directory,
                $result->getDirName(),
                'The result must keep ownership of the original workspace.',
            );
        }
    }

    public function testThrowLogicExceptionWhenWriterHasNoStream(): void
    {
        $file = new class extends CsvFile {
            public function open(): bool
            {
                return true;
            }
        };

        $this->expectException(LogicException::class);

        $file->writeRow(['unavailable']);
    }

    public function testUnknownSourceLengthStopsBeforeCreatingAStagingFile(): void
    {
        $result = $this->createResult();
        $source = $this->writeSource($result);
        $parent = $this->getTestFilePath();

        FilesystemFaults::failOnce('filesize', $source);
        FilesystemFaults::failOnce('tempnam', $parent);

        self::assertFalse(
            $result->copy("{$parent}/published.csv"),
            'An unknown source length must stop delivery before staging.',
        );
        self::assertSame(
            [['source']],
            $this->readCsv($source),
            'The source must remain available for a retry.',
        );
    }

    public function testWriteFailurePoisonsWriterWithoutIncreasingRowCount(): void
    {
        $result = $this->createResult();
        $file = $result->newCsvFile();

        $file->writeRow(['complete']);

        FilesystemFaults::failOnce('fwrite');

        try {
            $file->writeRow(['failed']);

            self::fail(
                'The failed row must raise an I/O exception.',
            );
        } catch (Exception) {
            self::assertSame(
                1,
                $file->entriesCount,
                'The writer must count only the completed row.',
            );
        }
        try {
            $file->open();

            self::fail(
                'The writer must reject reopening after a failed write.',
            );
        } catch (LogicException) {
            $file->close();
        }

        self::assertFalse(
            $file->isComplete(),
            'The result must never publish the failed writer.',
        );

        $this->expectException(Exception::class);

        $result->getResultFileName();
    }

    protected function tearDown(): void
    {
        FilesystemFaults::reset();

        parent::tearDown();
    }

    private function createCandidate(string $suffix, int|null $mtime): string
    {
        $directory = $this->getTestFilePath() . DIRECTORY_SEPARATOR . 'export-' . str_repeat($suffix, 32);

        mkdir($directory);

        if ($mtime !== null) {
            $marker = $directory . DIRECTORY_SEPARATOR . '.csv-grid.lock';

            file_put_contents($marker, '');
            touch($marker, $mtime);
        }

        return $directory;
    }

    private function createNestedCandidate(int $mtime): string
    {
        $directory = $this->createCandidate('e', $mtime);

        mkdir($directory . DIRECTORY_SEPARATOR . 'nested');
        file_put_contents($directory . DIRECTORY_SEPARATOR . 'nested' . DIRECTORY_SEPARATOR . 'member.csv', 'row');

        return $directory;
    }

    private function createResult(): ExportResult
    {
        return new ExportResult(['basePath' => $this->getTestFilePath()]);
    }

    private function writeSource(ExportResult $result): string
    {
        $file = $result->newCsvFile();

        $file->writeRow(['source']);
        $file->close();

        return $file->name;
    }
}
