<?php

declare(strict_types=1);

namespace yii2\extensions\csvexport\tests\support;

use LogicException;
use Xepozz\InternalMocker\MockerState;

use function array_key_exists;
use function fflush;
use function flock;
use function fwrite;
use function strlen;
use function tempnam;

/**
 * Holds the fault state injected into the internal-function mocks registered by {@see MockerExtension}.
 *
 * Injects a single failure at a named filesystem call and otherwise leaves real I/O in place.
 */
final class FilesystemFaults
{
    /**
     * Directory used instead of the requested one by the next `tempnam()` call, or `null` to keep the request.
     */
    public static string|null $alternateStagingDirectory = null;

    /**
     * Remaining number of bytes `fwrite()` may write, or `null` for no limit.
     */
    public static int|null $writeByteBudget = null;

    /**
     * Maximum number of bytes passed to each real `fwrite()` call, or `null` for no limit.
     *
     * @var positive-int|null
     */
    public static int|null $writeChunkBytes = null;

    /**
     * Pending single-shot failures, indexed by operation name, with the path that must match (or `null` for any).
     *
     * @var array<string, string|null>
     */
    private static array $pending = [];

    /**
     * Schedules one failure of the given operation, optionally restricted to a single path.
     */
    public static function failOnce(string $operation, string|null $path = null): void
    {
        self::$pending[$operation] = $path;
    }

    /**
     * Flushes the stream, honoring a scheduled failure.
     *
     * @param resource $stream
     */
    public static function flush($stream): bool
    {
        return !self::take('fflush') && fflush($stream);
    }

    /**
     * Locks the stream, honoring a scheduled failure.
     *
     * @param resource $stream
     * @param int<0, 7> $operation
     */
    public static function lock($stream, int $operation): bool
    {
        return !self::take('flock') && flock($stream, $operation);
    }

    /**
     * Clears every pending failure and restores the default write and staging behavior.
     */
    public static function reset(): void
    {
        self::$pending = [];
        self::$alternateStagingDirectory = null;
        self::$writeChunkBytes = null;
        self::$writeByteBudget = null;
    }

    /**
     * Creates a temporary file, honoring a scheduled failure and the alternate staging directory.
     */
    public static function stage(string $directory, string $prefix): string|false
    {
        if (self::take('tempnam', $directory)) {
            return false;
        }

        $parent = self::$alternateStagingDirectory ?? $directory;

        self::$alternateStagingDirectory = null;

        return tempnam($parent, $prefix);
    }

    /**
     * Consumes the pending failure of the given operation when it applies to the path.
     *
     * Every mocked call reaches this method first. It also drops the backtrace the mock wrapper records for the call:
     * that backtrace holds the calling objects and would postpone their destructors until the next test starts.
     *
     * @return bool `true` when the call must fail, `false` when real I/O must proceed.
     */
    public static function take(string $operation, string|null $path = null): bool
    {
        MockerState::resetState();

        if (!array_key_exists($operation, self::$pending)) {
            return false;
        }

        $target = self::$pending[$operation];

        if ($target !== null && $target !== $path) {
            return false;
        }

        unset(self::$pending[$operation]);

        return true;
    }

    /**
     * Writes to the stream, honoring a scheduled failure, the byte budget and the chunk length.
     *
     * @param resource $stream
     *
     * @throws LogicException When the write exceeds the remaining byte budget.
     */
    public static function write($stream, string $bytes): int|false
    {
        if (self::take('fwrite')) {
            return false;
        }

        $budget = self::$writeByteBudget;

        if ($budget !== null && strlen($bytes) > $budget) {
            throw new LogicException(
                'The write would exceed the fixture’s expected output.',
            );
        }

        $written = fwrite($stream, $bytes, self::$writeChunkBytes);

        if ($budget !== null && $written !== false) {
            self::$writeByteBudget = $budget - $written;
        }

        return $written;
    }
}
