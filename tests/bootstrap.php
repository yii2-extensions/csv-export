<?php

declare(strict_types=1);

use Composer\InstalledVersions;

error_reporting(E_ALL);
defined('YII_ENABLE_ERROR_HANDLER') || define('YII_ENABLE_ERROR_HANDLER', false);
defined('YII_DEBUG') || define('YII_DEBUG', true);

$_SERVER['SCRIPT_NAME'] = '/index.php';
$_SERVER['SCRIPT_FILENAME'] = __FILE__;

require_once dirname(__DIR__) . '/vendor/autoload.php';
require_once InstalledVersions::getInstallPath('yiisoft/yii2') . '/Yii.php';
