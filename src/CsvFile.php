<?php

declare(strict_types=1);

namespace yii2\extensions\csvexport;

use LogicException;
use Stringable;
use Throwable;
use Traversable;
use yii\base\{Exception, BaseObject, InvalidConfigException};
use yii\helpers\FileHelper;
use yii2\extensions\csvexport\exception\Message;

use function array_key_exists;
use function in_array;

/**
 * CsvFile represents the CSV file.
 */
class CsvFile extends BaseObject
{
    /**
     * Byte Order Marks for different encodings.
     */
    private const array BOMS = [
        'UTF-8' => "\xEF\xBB\xBF",
        'UTF-16LE' => "\xFF\xFE",
        'UTF-16BE' => "\xFE\xFF",
    ];
    /**
     * Delimiter between the CSV file cells.
     */
    public string $cellDelimiter = ',';
    /**
     * The cell content enclosure.
     */
    public string $enclosure = '"';
    /**
     * Output encoding. Input text for UTF-16 export must be UTF-8.
     */
    public string $encoding = 'UTF-8';
    /**
     * The count of entries written into the file.
     */
    public int $entriesCount = 0;

    /**
     * The path of the file. A standalone CSV survives destruction.
     */
    public string $name = '';
    /**
     * Delimiter between the CSV file rows.
     */
    public string $rowDelimiter = "\r\n";
    /**
     * Prefixes formula-like text with an apostrophe for spreadsheet import.
     */
    public bool $spreadsheetSafe = false;
    /**
     * Writes the encoding's BOM when enabled, or a supplied literal prefix.
     */
    public bool|string|null $writeBom = false;

    /**
     * Stream for the active write, or `null` when no stream is open.
     *
     * @var resource|null
     */
    protected $fileHandler = null;

    /**
     * Indicates whether the writer was closed.
     */
    private bool $closed = false;
    /**
     * Indicates whether the CSV writing was completed successfully.
     */
    private bool $completed = false;
    /**
     * The BOM corresponding to the selected encoding.
     */
    private string $encodingBom = '';
    /**
     * Indicates whether the CSV writing has failed.
     */
    private bool $failed = false;

    /**
     * Attempts to finalize an open stream without reporting I/O errors.
     */
    public function __destruct()
    {
        try {
            $this->close();
        } catch (Throwable) {
            // Explicit close reports I/O errors. Destruction only releases resources.
        }
    }

    /**
     * Finalizes an open CSV and checks that buffered bytes were flushed.
     *
     * @throws Exception if flushing or closing the file fails.
     *
     * @return bool Always `true`.
     */
    public function close(): bool
    {
        $this->closed = true;

        $stream = $this->fileHandler;

        if ($stream === null) {
            return true;
        }

        $this->fileHandler = null;

        try {
            $flushed = @fflush($stream);
        } finally {
            $released = @fclose($stream);
        }

        if (!$flushed || !$released) {
            throw new Exception(Message::CSV_FINALIZE_FAILED->getMessage($this->name));
        }

        $this->completed = true;

        return true;
    }

    /**
     * Removes the named file and ends the writer's lifecycle.
     *
     * @throws Exception if flushing or closing the file fails.
     *
     * @return bool Whether the file is absent after the call.
     */
    public function delete(): bool
    {
        $this->close();

        return !file_exists($this->name) || unlink($this->name);
    }

    /**
     * Indicates that the finalized file can be included in a result.
     *
     * @return bool Whether the file was closed without a failure and is readable.
     */
    public function isComplete(): bool
    {
        return $this->completed && !$this->failed && is_file($this->name) && is_readable($this->name);
    }

    /**
     * Opens the CSV for writing and allows retry after a failed open.
     *
     * @throws LogicException if the writer was closed or a write failed.
     * @throws InvalidConfigException if the dialect is invalid.
     * @throws Exception if the directory or the file cannot be created.
     *
     * @return bool Always `true`.
     */
    public function open(): bool
    {
        if ($this->closed || $this->failed) {
            throw new LogicException(Message::CSV_NOT_WRITABLE->getMessage());
        }

        if ($this->fileHandler === null) {
            $this->encodingBom = $this->validateDialect();

            FileHelper::createDirectory(dirname($this->name), 0o700);

            $stream = @fopen($this->name, 'w+b');

            if ($stream === false) {
                throw new Exception(Message::CSV_OPEN_FAILED->getMessage($this->name));
            }

            $this->fileHandler = $stream;
        }

        return true;
    }

    /**
     * Writes a complete CSV record.
     *
     * @param array<array-key, mixed>|object $rowData Cell values: an array, a `Traversable` or public properties.
     *
     * @throws InvalidConfigException if the dialect, a cell value or the text to transcode is invalid.
     * @throws LogicException if the writer was closed or a write failed.
     * @throws Exception if the file cannot be opened or written.
     *
     * @return int The byte count of the record, without the BOM.
     */
    public function writeRow(array|object $rowData): int
    {
        $this->validateDialect();

        $content = $this->composeRowContent($rowData);

        if ($this->encoding !== 'UTF-8') {
            if (!mb_check_encoding($content, 'UTF-8')) {
                throw new InvalidConfigException(Message::CSV_TRANSCODING_REQUIRES_UTF8->getMessage());
            }

            $content = mb_convert_encoding($content, $this->encoding, 'UTF-8');
        }

        $this->open();

        try {
            if ($this->entriesCount === 0 && $this->writeBom !== null && $this->writeBom !== false) {
                $bom = $this->writeBom === true ? $this->encodingBom : $this->writeBom;

                $this->writeContent($bom);
            }

            $written = $this->writeContent($content);
        } catch (Throwable $error) {
            $this->failed = true;

            throw $error;
        }

        $this->entriesCount++;

        return $written;
    }

    /**
     * Encodes the cells and prepends a record separator after the first row.
     *
     * @param array<array-key, mixed>|object $rowData Cell values: an array, a `Traversable` or public properties.
     *
     * @throws InvalidConfigException if a cell value cannot be encoded.
     *
     * @return string The encoded record.
     */
    protected function composeRowContent(array|object $rowData): string
    {
        $values = is_array($rowData) || $rowData instanceof Traversable ? $rowData : get_object_vars($rowData);

        $cells = [];

        foreach ($values as $value) {
            $cells[] = $this->encodeValue($value);
        }

        $prefix = $this->entriesCount > 0 ? $this->rowDelimiter : '';

        return $prefix . implode($this->cellDelimiter, $cells);
    }

    /**
     * Converts supported cell types and applies the selected dialect.
     *
     * @param mixed $value Scalar, `null` or `Stringable` cell value.
     *
     * @throws InvalidConfigException if the type is unsupported, the spreadsheet-safe check gets non-UTF-8 text, or
     *
     * @return string The cell text, enclosed and escaped when an enclosure is set. An unquoted cell contains a
     * delimiter or line break.
     */
    protected function encodeValue(mixed $value): string
    {
        if ($value instanceof Stringable) {
            $value = (string) $value;
        }

        if ($value !== null && !is_scalar($value)) {
            throw new InvalidConfigException(Message::CSV_CELL_INVALID->getMessage());
        }

        if ($this->spreadsheetSafe && is_string($value)) {
            $matches = preg_match('/^[\p{Z}\x00-\x20]*(?:[=+\-@＝＋－＠]|\r|\n|\t)/u', $value);

            if ($matches === false) {
                throw new InvalidConfigException(Message::CSV_SPREADSHEET_SAFE_REQUIRES_UTF8->getMessage());
            }

            if ($matches === 1) {
                $value = "'" . $value;
            }
        }

        $text = (string) $value;

        if ($this->enclosure === '') {
            if (str_contains($text, $this->cellDelimiter) || strpbrk($text, "\r\n") !== false) {
                throw new InvalidConfigException(
                    Message::CSV_UNQUOTED_CELL_INVALID->getMessage(),
                );
            }

            return $text;
        }

        return $this->enclosure
            . str_replace(
                $this->enclosure,
                "{$this->enclosure}{$this->enclosure}",
                $text,
            )
            . $this->enclosure;
    }

    /**
     * Writes the given content into the file.
     *
     * @param string $content Content to be written.
     *
     * @throws Exception on failure.
     *
     * @return int The number of bytes written.
     */
    protected function writeContent(string $content): int
    {
        $stream = $this->fileHandler;

        if ($stream === null) {
            throw new LogicException(
                Message::CSV_NOT_OPEN->getMessage(),
            );
        }

        $length = strlen($content);

        while ($content !== '') {
            $written = @fwrite($stream, $content);

            if ($written === false || $written === 0) {
                throw new Exception(Message::CSV_WRITE_INCOMPLETE->getMessage($this->name));
            }

            $content = substr($content, $written);
        }

        return $length;
    }

    /**
     * Validates the dialect and returns the BOM of the output encoding.
     *
     * @throws InvalidConfigException if the encoding, delimiters, enclosure, line ending or a known BOM is invalid.
     *
     * @return string The BOM bytes of `encoding`.
     */
    private function validateDialect(): string
    {
        if (!array_key_exists($this->encoding, self::BOMS)) {
            throw new InvalidConfigException(
                Message::CSV_ENCODING_UNSUPPORTED->getMessage(),
            );
        }

        if (
            strlen($this->cellDelimiter) !== 1
            || str_contains("\r\n\0", $this->cellDelimiter)
            || strlen($this->enclosure) > 1
            || ($this->enclosure !== '' && str_contains("\r\n\0", $this->enclosure))
            || $this->enclosure === $this->cellDelimiter
            || !in_array($this->rowDelimiter, ["\r\n", "\n", "\r"], true)
        ) {
            throw new InvalidConfigException(
                Message::CSV_DIALECT_INVALID->getMessage(),
            );
        }

        if (is_string($this->writeBom)
            && in_array($this->writeBom, self::BOMS, true)
            && $this->writeBom !== self::BOMS[$this->encoding]) {
            throw new InvalidConfigException(
                Message::CSV_BOM_ENCODING_MISMATCH->getMessage(),
            );
        }

        return self::BOMS[$this->encoding];
    }
}
