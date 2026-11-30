<?php

/*
 * This file is part of FeatherPanel.
 *
 * Copyright (C) 2025 MythicalSystems Studios
 * Copyright (C) 2025 FeatherPanel Contributors
 * Copyright (C) 2025 Cassian Gherman (aka NaysKutzu)
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as published
 * by the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * See the LICENSE file or <https://www.gnu.org/licenses/>.
 */

use App\Plugins\PluginManager;
use App\Plugins\ObsoleteAddons;
use App\Plugins\PluginIsolation;
use App\Plugins\PluginMigrations;

define('APP_STARTUP', microtime(true));
define('APP_START', microtime(true));
define('APP_PUBLIC', __DIR__);
define('APP_DIR', APP_PUBLIC . '/../../');
define('APP_STORAGE_DIR', APP_DIR . 'storage/');
define('APP_CACHE_DIR', APP_STORAGE_DIR . 'caches');
define('APP_CRON_DIR', APP_STORAGE_DIR . 'cron');
define('APP_LOGS_DIR', APP_STORAGE_DIR . 'logs');
define('APP_ADDONS_DIR', APP_STORAGE_DIR . 'addons');
define('APP_SOURCECODE_DIR', APP_DIR . 'app');
define('APP_ROUTES_DIR', APP_SOURCECODE_DIR . '/Api');
define('APP_DEBUG', false);
define('SYSTEM_OS_NAME', gethostname() . '/' . PHP_OS_FAMILY);
define('SYSTEM_KERNEL_NAME', php_uname('s'));
define('TELEMETRY', true);
define('REQUEST_ID', uniqid());
define('APP_VERSION', 'v1.5.5');
define('APP_UPSTREAM', 'stable');

if (APP_DEBUG) {
    error_reporting(E_ALL);
    ini_set('display_errors', 1);
    ini_set('display_startup_errors', 1);
} else {
    error_reporting(0);
    ini_set('display_errors', 0);
    ini_set('display_startup_errors', 0);
}

require __DIR__ . '/../packages/autoload.php';

use App\Cli\App;
use App\App as NormalApp;

PluginIsolation::register();

$pluginManager = new PluginManager();
$app = new NormalApp(false, true);

App::sendOutputWithNewLine('&7Starting App cron runner.');

/**
 * Force PHP's default timezone to UTC for the cron runner.
 *
 * Cron jobs use `date('Y-m-d H:i:s')` (and friends) to generate timestamps
 * that are stored in DATETIME columns those columns are interpreted as
 * UTC by the frontend, so the cron context must also be UTC, regardless of
 * the admin-configured `app_timezone` panel setting (which is a display
 * preference, not a storage policy).
 */
date_default_timezone_set('UTC');

// Run main cronjobs
foreach (glob(__DIR__ . '/php/*.php') as $file) {
    App::sendOutputWithNewLine('');
    App::sendOutputWithNewLine('|----');
    require_once $file;
    $className = 'App\Cron\\' . basename($file, '.php');
    try {
        if (class_exists($className)) {
            $worker = new $className();
            App::sendOutputWithNewLine('&7Running &d' . $className . '&7.');
            $worker->run();
            App::sendOutputWithNewLine('&7Finished running &d' . $className . '&7.');
        } else {
            App::sendOutputWithNewLine('&7Class &d' . $className . '&7 not found');
        }
    } catch (Throwable $e) {
        App::sendOutputWithNewLine('&7Error running &d' . $className . '&7: &c' . $e->getMessage());
    }
}

// Apply pending addon migrations before addon cron jobs.
try {
    $migrationResult = PluginMigrations::runAllPending();
    if ($migrationResult['executed'] > 0 || $migrationResult['failed'] > 0) {
        App::sendOutputWithNewLine('&7Plugin migrations: executed ' . $migrationResult['executed'] . ', failed ' . $migrationResult['failed']);
    }
} catch (Throwable $e) {
    App::sendOutputWithNewLine('&7Plugin migrations failed: &c' . $e->getMessage());
}

// Run addon cronjobs
$addonsDir = \App\Plugins\PluginHelper::getPluginsDir();
if ($addonsDir === '') {
    $addonsDir = APP_ADDONS_DIR;
}
if (is_dir($addonsDir) && !PluginIsolation::isSafeMode()) {
    $plugins = array_diff(scandir($addonsDir), ['.', '..']);
    foreach ($plugins as $plugin) {
        if (ObsoleteAddons::isObsolete($plugin) || PluginIsolation::shouldSkip($plugin)) {
            continue;
        }
        $cronDir = $addonsDir . '/' . $plugin . '/Cron';
        if (!is_dir($cronDir)) {
            continue;
        }

        foreach (glob($cronDir . '/*.php') as $file) {
            App::sendOutputWithNewLine('');
            App::sendOutputWithNewLine('|----');
            $className = 'App\\Addons\\' . $plugin . '\\Cron\\' . basename($file, '.php');
            PluginIsolation::includeFile($plugin, $file, 'cron', true);
            if (PluginIsolation::isQuarantined($plugin)) {
                App::sendOutputWithNewLine('&7Skipped addon cron &d' . $className . '&7 because the plugin is unavailable.');
                continue;
            }
            try {
                if (class_exists($className)) {
                    $worker = PluginIsolation::run($plugin, 'cron', static function () use ($className) {
                        return new $className();
                    }, null, $className);
                    if ($worker === null) {
                        App::sendOutputWithNewLine('&7Skipped addon cron &d' . $className . '&7.');
                        continue;
                    }
                    App::sendOutputWithNewLine('&7Running &d' . $className . '&7.');
                    PluginIsolation::run($plugin, 'cron', static function () use ($worker) {
                        $worker->run();
                    }, null, $className);
                    App::sendOutputWithNewLine('&7Finished running &d' . $className . '&7.');
                } else {
                    App::sendOutputWithNewLine('&7Class &d' . $className . '&7 not found');
                }
            } catch (Throwable $e) {
                App::sendOutputWithNewLine('&7Error running &d' . $className . '&7: &c' . $e->getMessage());
                try {
                    PluginIsolation::fail($plugin, 'cron', $e, $className);
                } catch (Throwable $ignored) {
                }
            }
        }
    }
}

App::sendOutputWithNewLine('|----');
App::sendOutputWithNewLine('');
App::sendOutputWithNewLine('&7Finished running all cron workers.');
App::sendOutputWithNewLine('&7Total execution time: &d' . round(microtime(true) - APP_STARTUP, 2) . 's');
