<?php

declare(strict_types=1);

namespace yii2\extensions\csvexport\tests\support;

use PHPUnit\Event\Test\{PreparationStarted, PreparationStartedSubscriber};
use PHPUnit\Event\TestSuite\{Started, StartedSubscriber};
use PHPUnit\Runner\Extension\{Extension, Facade, ParameterCollection};
use PHPUnit\TextUI\Configuration\Configuration;
use Xepozz\InternalMocker\{Mocker, MockerState};

use function getmypid;
use function is_file;
use function sys_get_temp_dir;
use function unlink;

/**
 * PHPUnit extension that registers the internal-function mocks backed by {@see FilesystemFaults}.
 *
 * Each closure is exported as source into the mocked namespace, so it must stay self-contained: global functions and
 * helper classes are referenced by their fully qualified names.
 */
final class MockerExtension implements Extension
{
    /**
     * Indicates whether the mocks were already generated and loaded in this process.
     */
    private static bool $loaded = false;

    /**
     * Registers event subscribers that initialize and reset mock state.
     */
    public function bootstrap(Configuration $configuration, Facade $facade, ParameterCollection $parameters): void
    {
        $facade->registerSubscribers(
            new class implements StartedSubscriber {
                public function notify(Started $event): void
                {
                    MockerExtension::load();
                }
            },
            new class implements PreparationStartedSubscriber {
                public function notify(PreparationStarted $event): void
                {
                    MockerState::resetState();
                }
            },
        );
    }

    /**
     * Loads configured function mocks and snapshots their initial state.
     */
    public static function load(): void
    {
        if (self::$loaded) {
            return;
        }

        self::$loaded = true;

        $mocks = [
            [
                'namespace' => 'yii2\extensions\csvexport',
                'name' => 'realpath',
                'function' => static fn(
                    string $path,
                ): string|false => \yii2\extensions\csvexport\tests\support\FilesystemFaults::take('realpath', $path)
                    ? false
                    : \realpath($path),
            ],
            [
                'namespace' => 'yii2\extensions\csvexport',
                'name' => 'mkdir',
                'function' => static fn(
                    string $directory,
                    int $permissions = 0o777,
                ): bool => !\yii2\extensions\csvexport\tests\support\FilesystemFaults::take('mkdir', $directory)
                    && \mkdir($directory, $permissions),
            ],
            [
                'namespace' => 'yii2\extensions\csvexport',
                'name' => 'lstat',
                'function' => static fn(
                    string $path,
                ): array|false => \yii2\extensions\csvexport\tests\support\FilesystemFaults::take('lstat', $path)
                    ? false
                    : \lstat($path),
            ],
            [
                'namespace' => 'yii2\extensions\csvexport',
                'name' => 'fopen',
                'function' => static fn(
                    string $path,
                    string $mode,
                ) => \yii2\extensions\csvexport\tests\support\FilesystemFaults::take('fopen', $path)
                    ? false
                    : \fopen($path, $mode),
            ],
            [
                'namespace' => 'yii2\extensions\csvexport',
                'name' => 'flock',
                'function' => [FilesystemFaults::class, 'lock'],
            ],
            [
                'namespace' => 'yii2\extensions\csvexport',
                'name' => 'fflush',
                'function' => [FilesystemFaults::class, 'flush'],
            ],
            [
                'namespace' => 'yii2\extensions\csvexport',
                'name' => 'fwrite',
                'function' => [FilesystemFaults::class, 'write'],
            ],
            [
                'namespace' => 'yii2\extensions\csvexport',
                'name' => 'scandir',
                'function' => static fn(
                    string $directory,
                ): array|false => \yii2\extensions\csvexport\tests\support\FilesystemFaults::take('scandir', $directory)
                    ? false
                    : \scandir($directory),
            ],
            [
                'namespace' => 'yii2\extensions\csvexport',
                'name' => 'filesize',
                'function' => static fn(
                    string $path,
                ): int|false => \yii2\extensions\csvexport\tests\support\FilesystemFaults::take('filesize', $path)
                    ? false
                    : \filesize($path),
            ],
            [
                'namespace' => 'yii2\extensions\csvexport',
                'name' => 'copy',
                'function' => static fn(
                    string $source,
                    string $destination,
                ): bool => !\yii2\extensions\csvexport\tests\support\FilesystemFaults::take('copy', $source)
                    && \copy($source, $destination),
            ],
            [
                'namespace' => 'yii2\extensions\csvexport',
                'name' => 'tempnam',
                'function' => static fn(
                    string $directory,
                    string $prefix,
                ): string|false => \yii2\extensions\csvexport\tests\support\FilesystemFaults::stage($directory, $prefix),
            ],
            [
                'namespace' => 'yii2\extensions\csvexport',
                'name' => 'rename',
                'function' => static fn(
                    string $source,
                    string $destination,
                ): bool => !\yii2\extensions\csvexport\tests\support\FilesystemFaults::take('rename', $destination)
                    && \rename($source, $destination),
            ],
            [
                'namespace' => 'yii2\extensions\csvexport',
                'name' => 'class_exists',
                'function' => static fn(
                    string $class,
                ): bool => !\yii2\extensions\csvexport\tests\support\FilesystemFaults::take('class_exists', $class)
                    && \class_exists($class),
            ],
            [
                'namespace' => 'yii\helpers',
                'name' => 'rmdir',
                'function' => static fn(
                    string $directory,
                ): bool => !\yii2\extensions\csvexport\tests\support\FilesystemFaults::take('rmdir', $directory)
                    && \rmdir($directory),
            ],
        ];

        // A per-process file keeps parallel test processes (for example Infection threads) from overwriting each other.
        $mocker = new Mocker(
            path: sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'csv-export-mocks-' . getmypid() . '.php',
            stubPath: __DIR__ . '/internal-mocker-stubs.php',
        );

        try {
            $mocker->load($mocks);
        } finally {
            if (is_file($mocker->getConfigPath())) {
                unlink($mocker->getConfigPath());
            }
        }

        MockerState::saveState();
    }
}
