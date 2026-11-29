<?php

declare(strict_types=1);

namespace yii2\extensions\csvexport;

use LogicException;
use Throwable;
use Yii;
use yii\base\{BaseObject, Exception, InvalidConfigException};
use yii\helpers\FileHelper;
use yii\web\{Application, Response};
use yii2\extensions\csvexport\exception\Message;
use ZipArchive;

use function count;
use function in_array;

/**
 * Owns the private workspace and delivers the files produced by an export.
 *
 * @property string $dirName The private directory. Setting this property configures its parent.
 * @property string|null $resultFileName The finalized result path.
 */
class ExportResult extends BaseObject
{
    /**
     * Lock file name for the private workspace.
     */
    private const string LEASE = '.csv-grid.lock';

    /**
     * @var (callable(list<string>, string): string)|null Alternative archiver receiving the finalized CSV paths and
     * workspace path.
     *
     * Return the path of a separate, readable archive directly inside that workspace.
     */
    public $archiver = null;
    /**
     * Parent directory or Yii alias for private export workspaces.
     */
    public string $basePath = '@runtime/csv-export';
    /**
     * @var list<CsvFile> Writers registered with this result, in export order.
     */
    public array $csvFiles = [];
    /**
     * Base name used for the numbered CSV files and the default ZIP archive.
     */
    public string $fileBaseName = 'data';
    /**
     * Archives even a single CSV when enabled.
     */
    public bool $forceArchive = false;

    /**
     * @var array{list<string>, string, (callable(list<string>, string): string)|null}|null Cached inputs used to decide
     * whether the archive must be rebuilt.
     */
    private array|null $archiveInputs = null;
    /**
     * Path to the archive produced by the archiver.
     */
    private string|null $archivePath = null;
    /**
     * @var array{dev: int, ino: int}|null Device and inode identity of the owned private workspace.
     */
    private array|null $directoryIdentity = null;
    /**
     * @var resource|null Exclusive lock handle for the owned private workspace.
     */
    private $lease = null;
    /**
     * Path to the owned private workspace.
     */
    private string|null $ownedDirectory = null;

    /**
     * Attempts to release the workspace without reporting cleanup errors.
     */
    public function __destruct()
    {
        try {
            $this->delete();
        } catch (Throwable) {
            // Callers can use delete() to observe cleanup failures.
        }
    }

    /**
     * Publishes the result outside the workspace and retains the temporary files.
     *
     * @param string $destinationFileName Destination path or Yii alias.
     *
     * @throws InvalidConfigException if the destination is inside the private workspace.
     * @throws Exception if the result, destination directory or temporary delivery file cannot be prepared.
     *
     * @return bool Whether a result was published.
     */
    public function copy(string $destinationFileName): bool
    {
        $source = $this->getResultFileName();

        if ($source === null) {
            return false;
        }

        $destination = $this->prepareDestinationFileName($destinationFileName);

        $directory = dirname($destination);

        $ownedDirectory = $this->getDirName();

        if ($directory === $ownedDirectory || str_starts_with($directory, $ownedDirectory . DIRECTORY_SEPARATOR)) {
            throw new InvalidConfigException(
                Message::EXPORT_DESTINATION_INSIDE_WORKSPACE->getMessage(),
            );
        }

        $expectedSize = @filesize($source);

        if ($expectedSize === false) {
            return false;
        }

        $staged = $this->stageFile($directory);

        try {
            if (!@copy($source, $staged)) {
                return false;
            }

            return filesize($staged) === $expectedSize && @rename($staged, $destination);
        } finally {
            if (is_file($staged)) {
                unlink($staged);
            }
        }
    }

    /**
     * Finalizes registered writers, removes the owned workspace and releases its lock.
     *
     * Every writer is closed even when an earlier one fails. The first finalizing failure is rethrown after cleanup,
     * unless cleanup itself fails.
     *
     * @throws Exception if finalizing a writer or cleaning up fails.
     *
     * @return bool Whether a workspace had been allocated.
     */
    public function delete(): bool
    {
        $directory = $this->ownedDirectory;

        if ($directory === null) {
            return false;
        }

        $failure = null;

        try {
            // Windows cannot remove a directory that holds an open file, so no writer is left open.
            foreach ($this->csvFiles as $file) {
                try {
                    $file->close();
                } catch (Throwable $error) {
                    $failure ??= $error;
                }
            }

            if ($failure !== null) {
                throw $failure;
            }
        } finally {
            // Windows cannot remove a directory that holds an open file, so the lease is released first.
            if ($this->lease !== null) {
                fclose($this->lease);

                $this->lease = null;
            }

            if ($this->ownsDirectory($directory)) {
                FileHelper::removeDirectory($directory);
                if (is_dir($directory)) {
                    throw new Exception(
                        Message::EXPORT_DIRECTORY_REMOVE_FAILED->getMessage(),
                    );
                }
            }

            $this->csvFiles = [];
            $this->archivePath = null;
            $this->archiveInputs = null;
            $this->ownedDirectory = null;
            $this->directoryIdentity = null;
        }

        return true;
    }

    /**
     * Creates and locks the private workspace on first access.
     *
     * @throws Exception if the workspace or its lock cannot be prepared.
     *
     * @return string The absolute workspace path.
     */
    public function getDirName(): string
    {
        if ($this->ownedDirectory === null) {
            $base = Yii::getAlias($this->basePath);

            if (!FileHelper::createDirectory($base, 0o700) || ($base = realpath($base)) === false) {
                throw new Exception(
                    Message::EXPORT_WORKSPACE_PREPARE_FAILED->getMessage(),
                );
            }

            $directory = $base . DIRECTORY_SEPARATOR . 'export-' . bin2hex(random_bytes(16));
            if (!@mkdir($directory, 0o700)) {
                throw new Exception(
                    Message::EXPORT_DIRECTORY_CREATE_FAILED->getMessage(),
                );
            }
            $identity = lstat($directory);
            if ($identity === false) {
                @rmdir($directory);

                throw new Exception(
                    Message::EXPORT_DIRECTORY_IDENTIFY_FAILED->getMessage(),
                );
            }

            $this->ownedDirectory = $directory;
            $this->directoryIdentity = [
                'dev' => $identity['dev'],
                'ino' => $identity['ino'],
            ];

            $lease = @fopen($directory . DIRECTORY_SEPARATOR . self::LEASE, 'x+b');

            if ($lease === false) {
                $this->delete();

                throw new Exception(
                    Message::EXPORT_LEASE_CREATE_FAILED->getMessage(),
                );
            }

            $this->lease = $lease;

            if (!flock($lease, LOCK_EX | LOCK_NB)) {
                $this->delete();

                throw new Exception(
                    Message::EXPORT_WORKSPACE_LOCK_FAILED->getMessage(),
                );
            }
        }

        return $this->ownedDirectory;
    }

    /**
     * Returns the finalized CSV or archive, creating the archive if needed.
     *
     * @throws Exception if an input is incomplete, unreadable or outside the workspace, or archiving fails.
     * @throws InvalidConfigException if the default archiver is needed but the ZIP extension is unavailable.
     *
     * @return string|null Absolute result path, or `null` if no writers were registered.
     */
    public function getResultFileName(): string|null
    {
        $files = [];

        foreach ($this->csvFiles as $file) {
            if (!$file->isComplete() || !$this->ownsFile($file->name)) {
                throw new Exception(
                    Message::EXPORT_CSV_INVALID->getMessage(),
                );
            }

            $files[] = $file->name;
        }

        if ($files === []) {
            return null;
        }

        if (count($files) === 1 && !$this->forceArchive) {
            return $files[0];
        }

        $inputs = [$files, $this->validatedBaseName(), $this->archiver];

        if ($this->archiveInputs !== $inputs || $this->archivePath === null || !$this->ownsFile($this->archivePath)) {
            $path = $this->archiveFiles($files);

            // Canonical paths reject an alternate spelling of a source CSV, such as one with a `.` segment.
            if (
                !$this->ownsFile($path)
                || ($canonical = realpath($path)) === false
                || in_array($canonical, array_map(realpath(...), $files), true)
            ) {
                throw new Exception(
                    Message::ARCHIVER_RESULT_INVALID->getMessage(),
                );
            }

            $this->archiveInputs = $inputs;
            $this->archivePath = $path;
        }

        return $this->archivePath;
    }

    /**
     * Publishes the result outside the workspace and cleans up after a successful copy.
     *
     * @param string $destinationFileName Destination path or Yii alias.
     *
     * @return bool Whether a result was published.
     *
     * @see copy()
     * @see delete()
     */
    public function move(string $destinationFileName): bool
    {
        if (!$this->copy($destinationFileName)) {
            return false;
        }

        $this->delete();

        return true;
    }

    /**
     * Registers a writer with a numbered CSV path in the private workspace without opening it.
     *
     * @param array<string, mixed> $config Writer options, optionally including a subclass in `class`.
     *
     * @throws InvalidConfigException if the writer class or file base name is invalid.
     * @throws Exception if the workspace or its lock cannot be prepared.
     *
     * @return CsvFile The registered, unopened writer.
     */
    public function newCsvFile(array $config = []): CsvFile
    {
        $name = $this->validatedBaseName() . '-' . str_pad((string) (count($this->csvFiles) + 1), 3, '0', STR_PAD_LEFT);

        $class = $config['class'] ?? CsvFile::class;

        if (!is_string($class) || !is_a($class, CsvFile::class, true)) {
            throw new InvalidConfigException(
                Message::WRITER_CLASS_INVALID->getMessage(),
            );
        }

        unset($config['class']);

        $file = Yii::$container->get($class, [], $config);

        $file->name = $this->getDirName() . DIRECTORY_SEPARATOR . $name . '.csv';

        $this->csvFiles[] = $file;

        return $file;
    }

    /**
     * Removes unlocked workspaces whose lease file is older than the retention period.
     *
     * @param string $basePath Trusted parent directory or Yii alias.
     * @param int $ageInSeconds Positive retention period in seconds.
     *
     * @throws InvalidConfigException if the retention period is not positive.
     * @throws Exception if the parent directory cannot be read.
     *
     * @return int The number of workspaces removed.
     */
    public static function purgeExpired(string $basePath, int $ageInSeconds): int
    {
        if ($ageInSeconds < 1) {
            throw new InvalidConfigException(
                Message::EXPORT_RETENTION_NOT_POSITIVE->getMessage(),
            );
        }

        $base = Yii::getAlias($basePath);

        $threshold = time() - $ageInSeconds;

        $removed = 0;

        if (!is_dir($base)) {
            return $removed;
        }

        $names = @scandir($base);
        if ($names === false) {
            throw new Exception(
                Message::EXPORT_PARENT_DIRECTORY_READ_FAILED->getMessage(),
            );
        }

        foreach ($names as $name) {
            if (preg_match('/^export-[0-9a-f]{32}$/D', $name) !== 1) {
                continue;
            }

            $directory = $base . DIRECTORY_SEPARATOR . $name;

            if (is_link($directory) || !is_dir($directory)) {
                continue;
            }

            $marker = $directory . DIRECTORY_SEPARATOR . self::LEASE;

            $touched = is_file($marker) && !is_link($marker) ? @filemtime($marker) : false;

            if ($touched === false || $touched >= $threshold) {
                continue;
            }

            $lease = @fopen($marker, 'rb');

            if ($lease === false) {
                continue;
            }

            try {
                $abandoned = flock($lease, LOCK_EX | LOCK_NB) && self::sameLease($lease, $marker);
            } finally {
                // Windows cannot remove a directory that holds an open file, so the lease is released first.
                fclose($lease);
            }

            if ($abandoned) {
                try {
                    FileHelper::removeDirectory($directory);
                } finally {
                    clearstatcache(true, $directory);

                    if (@lstat($directory) === false) {
                        $removed++;
                    } else {
                        // A partial removal can delete the marker. Restoring its time lets a later purge retry.
                        @touch($marker, $touched);
                    }
                }
            }
        }

        return $removed;
    }

    /**
     * Publishes the result, removing temporary files by default.
     *
     * @param string $file Destination path or Yii alias.
     * @param bool $deleteTempFile Whether to clean up after a successful copy.
     *
     * @return bool Whether a result was published.
     *
     * @see copy()
     * @see move()
     */
    public function saveAs(string $file, bool $deleteTempFile = true): bool
    {
        return $deleteTempFile ? $this->move($file) : $this->copy($file);
    }

    /**
     * Prepares a web download and schedules workspace cleanup after the response is sent.
     *
     * @param string|null $name Download name without directories, or `null` to use the result file name.
     * @param array<string, mixed> $options Options passed to the response's file sender.
     *
     * @throws InvalidConfigException if no Yii web application is active or the download name is invalid.
     * @throws LogicException if there is no finalized result to send.
     *
     * @return Response The application response, prepared to send the file.
     */
    public function send(string|null $name = null, array $options = []): Response
    {
        $application = Yii::$app;

        // @phpstan-ignore instanceof.alwaysTrue (The Yii static-analysis stub assumes a web application.)
        if (!$application instanceof Application) {
            throw new InvalidConfigException(
                Message::SEND_REQUIRES_WEB_RESPONSE->getMessage(),
            );
        }

        $path = $this->getResultFileName();

        if ($path === null) {
            throw new LogicException(
                Message::SEND_RESULT_MISSING->getMessage(),
            );
        }

        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));

        if ($name !== null && ($name === '' || preg_match('~[/\\\\\x00-\x1F\x7F]~', $name) !== 0)) {
            throw new InvalidConfigException(
                Message::DOWNLOAD_NAME_INVALID->getMessage(),
            );
        }

        if ($name !== null && $extension !== '' && !str_ends_with(strtolower($name), '.' . $extension)) {
            $name .= '.' . $extension;
        }

        $mimeType = match ($extension) {
            'csv' => 'text/csv',
            'zip' => 'application/zip',
            default => 'application/octet-stream',
        };

        $response = $application->getResponse();

        $response->sendFile($path, $name, array_replace(['mimeType' => $mimeType], $options));
        $response->on(Response::EVENT_AFTER_SEND, [$this, 'delete']);

        return $response;
    }

    /**
     * Sets the parent directory before the workspace is created.
     *
     * @throws LogicException if the workspace already exists.
     *
     * @param string $directory Parent directory or Yii alias.
     */
    public function setDirName(string $directory): void
    {
        if ($this->ownedDirectory !== null) {
            throw new LogicException(
                Message::EXPORT_DIRECTORY_ALREADY_ALLOCATED->getMessage(),
            );
        }

        $this->basePath = $directory;
    }

    /**
     * Archives finalized CSV files with the configured archiver or the built-in ZIP writer.
     *
     * @param list<string> $files The absolute paths of the finalized CSV files.
     *
     * @throws InvalidConfigException if the built-in ZIP writer is selected and the ZIP extension is missing.
     * @throws Exception if creating or publishing the archive fails.
     *
     * @return string The archive path.
     */
    protected function archiveFiles(array $files): string
    {
        $directory = $this->getDirName();

        if ($this->archiver !== null) {
            return ($this->archiver)($files, $directory);
        }

        if (!class_exists(ZipArchive::class)) {
            throw new InvalidConfigException(
                Message::ZIP_EXTENSION_MISSING->getMessage(),
            );
        }

        $archivePath = $directory . DIRECTORY_SEPARATOR . $this->validatedBaseName() . '.zip';

        $staged = $this->stageFile($directory);

        try {
            $zip = $this->createZipArchive();

            if ($zip->open($staged, ZipArchive::OVERWRITE) !== true) {
                throw new Exception(
                    Message::ZIP_OPEN_FAILED->getMessage(),
                );
            }

            try {
                foreach ($files as $file) {
                    if (!@$zip->addFile($file, basename($file))) {
                        throw new Exception(
                            Message::ZIP_ADD_MEMBER_FAILED->getMessage(),
                        );
                    }
                }
            } finally {
                if (!@$zip->close()) {
                    throw new Exception(
                        Message::ZIP_FINALIZE_FAILED->getMessage(),
                    );
                }
            }

            if (!@rename($staged, $archivePath)) {
                throw new Exception(
                    Message::ZIP_PUBLISH_FAILED->getMessage(),
                );
            }

            return $archivePath;
        } finally {
            if (is_file($staged)) {
                unlink($staged);
            }
        }
    }

    /**
     * Creates an unopened archive writer for the built-in archiver.
     *
     * @return ZipArchive The archive writer.
     */
    protected function createZipArchive(): ZipArchive
    {
        return new ZipArchive();
    }

    /**
     * Resolves the destination alias and creates its parent directory when needed.
     *
     * @param string $destinationFileName Destination path or Yii alias.
     *
     * @throws Exception if the destination directory cannot be prepared.
     *
     * @return string The absolute destination path, with its parent directory resolved.
     */
    protected function prepareDestinationFileName(string $destinationFileName): string
    {
        $destination = Yii::getAlias($destinationFileName);

        $parent = dirname($destination);

        if (!FileHelper::createDirectory($parent, 0o700) || ($directory = realpath($parent)) === false) {
            throw new Exception(
                Message::EXPORT_DESTINATION_PREPARE_FAILED->getMessage(),
            );
        }

        return $directory . DIRECTORY_SEPARATOR . basename($destination);
    }

    /**
     * Checks that a directory is still the one this result created.
     *
     * @param string $directory Absolute directory path.
     *
     * @return bool Whether the path is not a link and has the device and inode recorded at creation.
     */
    private function ownsDirectory(string $directory): bool
    {
        clearstatcache(true, $directory);

        $identity = @lstat($directory);

        return $identity !== false
            && !is_link($directory)
            && ['dev' => $identity['dev'], 'ino' => $identity['ino']] === $this->directoryIdentity;
    }

    /**
     * Checks that a path is a readable regular file directly inside the owned workspace.
     *
     * @param string $path Absolute file path.
     *
     * @return bool Whether this result owns the file.
     */
    private function ownsFile(string $path): bool
    {
        $directory = $this->ownedDirectory;

        return $directory !== null
            && $this->ownsDirectory($directory)
            && !is_link($path)
            && is_file($path)
            && is_readable($path)
            && realpath(dirname($path)) === $directory;
    }

    /**
     * Checks that an open lease handle and a lease path refer to the same file.
     *
     * @param resource $lease Open lease handle.
     * @param string $marker Lease file path.
     * @return bool Whether both have the same device and inode.
     */
    private static function sameLease($lease, string $marker): bool
    {
        clearstatcache(true, $marker);

        $open = fstat($lease);
        $current = @lstat($marker);

        return $open !== false && $current !== false
            && $open['dev'] === $current['dev']
            && $open['ino'] === $current['ino'];
    }

    /**
     * Creates an empty temporary file to stage a write in the given directory.
     *
     * @param string $directory Absolute directory that must hold the staged file.
     *
     * @throws Exception if the file cannot be created in that directory.
     *
     * @return string The staged file path.
     */
    private function stageFile(string $directory): string
    {
        $staged = @tempnam($directory, '.csv-grid-');

        if ($staged === false) {
            throw new Exception(Message::EXPORT_STAGE_FAILED->getMessage());
        }

        if (dirname($staged) !== $directory) {
            unlink($staged);

            throw new Exception(
                Message::EXPORT_STAGE_OUTSIDE_DESTINATION->getMessage(),
            );
        }

        return $staged;
    }

    /**
     * Returns the configured file base name after validating it.
     *
     * @throws InvalidConfigException if the name is not letters, digits, `_`, `.` and `-`, or starts with `.` or `-`.
     *
     * @return string The file base name.
     */
    private function validatedBaseName(): string
    {
        if (preg_match('/^[a-zA-Z0-9_][a-zA-Z0-9_.-]*$/D', $this->fileBaseName) !== 1) {
            throw new InvalidConfigException(
                Message::EXPORT_BASE_NAME_INVALID->getMessage(),
            );
        }

        return $this->fileBaseName;
    }
}
