<?php

declare(strict_types=1);

$stubs = require __DIR__ . '/../../vendor/xepozz/internal-mocker/src/stubs.php';

if (is_array($stubs) === false) {
    return [];
}

$stubs['copy'] = [
    'signatureArguments' => 'string $from, string $to, $context = null',
    'arguments' => '$from, $to, $context',
];
$stubs['flock'] = [
    'signatureArguments' => '$stream, int $operation, &$would_block = null',
    'arguments' => '$stream, $operation, $would_block',
];
$stubs['fopen'] = [
    'signatureArguments' => 'string $filename, string $mode, bool $use_include_path = false, $context = null',
    'arguments' => '$filename, $mode, $use_include_path, $context',
];
$stubs['fwrite'] = [
    'signatureArguments' => '$stream, string $data, int|null $length = null',
    'arguments' => '$stream, $data, $length',
];
$stubs['mkdir'] = [
    'signatureArguments' => 'string $directory, int $permissions = 0777, bool $recursive = false, $context = null',
    'arguments' => '$directory, $permissions, $recursive, $context',
];
$stubs['rename'] = [
    'signatureArguments' => 'string $from, string $to, $context = null',
    'arguments' => '$from, $to, $context',
];
$stubs['rmdir'] = [
    'signatureArguments' => 'string $directory, $context = null',
    'arguments' => '$directory, $context',
];
$stubs['scandir'] = [
    'signatureArguments' => 'string $directory, int $sorting_order = 0, $context = null',
    'arguments' => '$directory, $sorting_order, $context',
];

return $stubs;
