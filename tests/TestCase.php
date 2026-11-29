<?php

declare(strict_types=1);

namespace yii2\extensions\csvexport\tests;

use PHPUnit\Framework\TestCase as PHPUnitTestCase;
use RuntimeException;
use Yii;
use yii\console\Application;
use yii\db\Connection;
use yii\helpers\{ArrayHelper, FileHelper};

/**
 * Runs each test with a separate Yii application and temporary directory.
 */
abstract class TestCase extends PHPUnitTestCase
{
    /**
     * The path to the temporary test directory.
     */
    private string $testFilePath = '';

    protected function getTestFilePath(): string
    {
        return $this->testFilePath;
    }

    /**
     * Populates Yii::$app with a new application.
     *
     * @param array<string, mixed> $config
     * @param class-string<\yii\base\Application> $appClass
     */
    protected function mockApplication(array $config = [], string $appClass = Application::class): void
    {
        new $appClass(
            ArrayHelper::merge(
                [
                    'id' => 'testapp',
                    'basePath' => __DIR__,
                    'vendorPath' => dirname(__DIR__) . '/vendor',
                    'runtimePath' => $this->testFilePath,
                    'components' => [
                        'db' => [
                            'class' => Connection::class,
                            'dsn' => 'sqlite::memory:',
                        ],
                    ],
                ],
                $config,
            ),
        );
    }

    /**
     * @return list<list<string|null>>
     */
    protected function readCsv(string|null $path): array
    {
        self::assertNotNull(
            $path,
            'A completed result must have a file path.',
        );
        self::assertFileExists(
            $path,
            'The export must create a readable CSV.',
        );

        $stream = fopen($path, 'rb');

        self::assertIsResource(
            $stream,
            'The CSV must open for parsing.',
        );

        $rows = [];

        try {
            while (($row = fgetcsv($stream, separator: ',', enclosure: '"', escape: '')) !== false) {
                $rows[] = $row;
            }

            self::assertTrue(
                feof($stream),
                'The parser must reach the end of the export.',
            );
        } finally {
            fclose($stream);
        }

        return $rows;
    }

    protected function setUp(): void
    {
        parent::setUp();

        $path = sys_get_temp_dir() . '/csv-export-test-' . bin2hex(random_bytes(12));

        if (!mkdir($path, 0o700)) {
            throw new RuntimeException(
                'Could not create a private test directory.',
            );
        }

        $this->testFilePath = $path;

        $resolvedPath = realpath($path);

        if ($resolvedPath === false) {
            throw new RuntimeException(
                'Could not resolve the private test directory.',
            );
        }

        $this->testFilePath = $resolvedPath;

        $this->mockApplication();
    }

    protected function tearDown(): void
    {
        try {
            if ($this->testFilePath !== '') {
                FileHelper::removeDirectory($this->testFilePath);
            }
        } finally {
            Yii::$app = null;

            parent::tearDown();
        }
    }
}
