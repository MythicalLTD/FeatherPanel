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

namespace App\Plugins;

use App\App;
use App\Helpers\ApiResponse;
use App\Runtime\RequestLifecycle;
use App\Services\Wings\Exceptions\WingsConnectionException;
use Symfony\Component\Routing\Exception\MethodNotAllowedException;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;
use Symfony\Component\HttpFoundation\Exception\BadRequestException;

/**
 * Per-plugin fault isolation so a broken addon cannot take down the panel.
 *
 * A plugin that fails is quarantined for the rest of the request, the error is
 * recorded in PluginHealth, and after repeated failures it is marked as
 * automatically disabled until an admin retries it.
 */
class PluginIsolation
{
    public const FAILURE_THRESHOLD = 3;
    public const SAFE_MODE_ENV = 'FEATHERPANEL_PLUGINS_SAFE_MODE';

    /** Bump to discard cached lint results written by an earlier checker. */
    private const LINT_CACHE_VERSION = 'v2';

    /** @var array<string, true> */
    private static array $quarantined = [];

    private static ?string $current = null;

    private static ?string $currentStage = null;

    private static bool $shutdownRegistered = false;

    private static bool $autoloadRegistered = false;

    private static ?bool $safeModeOverride = null;

    private static ?string $safeModeFile = null;

    private static ?string $lintCacheDir = null;

    /** @var array<string, array{mtime: int, size: int, ok: bool, error: string}> */
    private static array $lintMemory = [];

    public static function reset(): void
    {
        self::clearRequestState();
        self::$safeModeOverride = null;
        self::$lintMemory = [];
    }

    /**
     * A quarantine applies only to the request that recorded the failure.
     */
    public static function clearRequestState(): void
    {
        self::$quarantined = [];
        self::$current = null;
        self::$currentStage = null;
    }

    public static function register(): void
    {
        RequestLifecycle::onReset('plugin-isolation', [self::class, 'clearRequestState']);
        self::registerShutdownHandler();
        self::registerAutoloadGuard();
    }

    public static function registerShutdownHandler(): void
    {
        if (self::$shutdownRegistered) {
            return;
        }
        self::$shutdownRegistered = true;
        register_shutdown_function(static function (): void {
            $err = error_get_last();
            if (!is_array($err)) {
                return;
            }
            $fatalTypes = [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR];
            if (!in_array((int) $err['type'], $fatalTypes, true)) {
                return;
            }
            $plugin = self::$current ?? self::identifierFromPath((string) $err['file']);
            if ($plugin === null || $plugin === '') {
                return;
            }
            self::recordFatal($plugin, $err);
        });
    }

    public static function registerAutoloadGuard(): void
    {
        if (self::$autoloadRegistered) {
            return;
        }
        self::$autoloadRegistered = true;
        spl_autoload_register(static function (string $class): void {
            $prefix = 'App\\Addons\\';
            if (!str_starts_with($class, $prefix)) {
                return;
            }
            $relative = str_replace('\\', '/', substr($class, strlen($prefix)));
            $dir = PluginHelper::getPluginsDir();
            if ($dir === '' || $relative === '') {
                return;
            }
            $path = $dir . '/' . $relative . '.php';
            if (!is_file($path)) {
                return;
            }
            $plugin = self::identifierFromPath($path) ?? (strstr($relative, '/', true) ?: $relative);
            $error = self::lintFile($path);
            if ($error !== null) {
                self::fail($plugin, 'autoload', $error);
                throw new \RuntimeException('Plugin "' . $plugin . '" could not be loaded: ' . $error);
            }
        }, true, true);
    }

    public static function currentPlugin(): ?string
    {
        return self::$current;
    }

    public static function setSafeModeOverride(?bool $value): void
    {
        self::$safeModeOverride = $value;
    }

    public static function setSafeModeFile(?string $path): void
    {
        self::$safeModeFile = $path;
    }

    public static function setLintCacheDir(?string $dir): void
    {
        self::$lintCacheDir = $dir;
    }

    public static function safeModeFile(): string
    {
        if (self::$safeModeFile !== null) {
            return self::$safeModeFile;
        }

        $dir = defined('APP_CACHE_DIR') ? rtrim((string) APP_CACHE_DIR, '/') : dirname(__DIR__, 2) . '/storage/caches';

        return $dir . '/plugins-safe-mode.flag';
    }

    public static function isSafeMode(): bool
    {
        if (self::$safeModeOverride !== null) {
            return self::$safeModeOverride;
        }

        $env = '';
        try {
            if (class_exists(App::class, false) || class_exists(App::class)) {
                $env = (string) App::env(self::SAFE_MODE_ENV, '');
            }
        } catch (\Throwable $e) {
            $env = '';
        }
        if ($env === '' && isset($_ENV[self::SAFE_MODE_ENV])) {
            $env = (string) $_ENV[self::SAFE_MODE_ENV];
        }
        if ($env === '' && getenv(self::SAFE_MODE_ENV) !== false) {
            $env = (string) getenv(self::SAFE_MODE_ENV);
        }
        if (in_array(strtolower(trim($env)), ['1', 'true', 'yes', 'on'], true)) {
            return true;
        }

        return is_file(self::safeModeFile());
    }

    /**
     * Turn safe mode on or off by writing or removing the flag file.
     */
    public static function setSafeMode(bool $on): bool
    {
        $file = self::safeModeFile();
        $dir = dirname($file);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        if ($on) {
            $ok = @file_put_contents($file, gmdate('c') . "\n") !== false;
            if ($ok) {
                self::$safeModeOverride = null;
            }

            return $ok;
        }

        if (is_file($file) && !@unlink($file)) {
            return false;
        }
        self::$safeModeOverride = null;

        return true;
    }

    public static function shouldSkip(string $plugin): bool
    {
        if ($plugin === '' || self::isSafeMode()) {
            return true;
        }
        if (isset(self::$quarantined[$plugin])) {
            return true;
        }
        if (self::isAutoDisabled($plugin)) {
            return true;
        }
        try {
            if (!PluginState::isEnabled($plugin)) {
                return true;
            }
        } catch (\Throwable $e) {
            // If the enable table cannot be read, keep going and rely on other checks.
        }

        return false;
    }

    public static function isQuarantined(string $plugin): bool
    {
        return isset(self::$quarantined[$plugin]);
    }

    public static function isAutoDisabled(string $plugin): bool
    {
        try {
            $state = PluginHealth::readState($plugin);

            return !empty($state['autoDisabled']);
        } catch (\Throwable $e) {
            return false;
        }
    }

    public static function clearQuarantine(string $plugin): void
    {
        unset(self::$quarantined[$plugin]);
    }

    /**
     * Clear request quarantine, failure counts, and the automatic-disabled flag.
     * Log history is kept.
     */
    public static function clearFailures(string $plugin): void
    {
        self::clearQuarantine($plugin);
        try {
            PluginHealth::patchState($plugin, static function (array $state): array {
                $state['failureCount'] = 0;
                $state['lastFailureAt'] = null;
                $state['autoDisabled'] = false;
                $state['autoDisabledReason'] = '';
                $state['autoDisabledAt'] = null;
                $state['lastError'] = null;

                return $state;
            });
        } catch (\Throwable $e) {
        }
    }

    /**
     * Earlier builds checked syntax by spawning a PHP child process, which could
     * fail without any message under load and stop healthy plugins. Those plugins
     * carry a stop reason with no parser message. When the in-process check now
     * passes every PHP file of such a plugin, bring it back.
     *
     * @return list<string> Identifiers that were restored
     */
    public static function recoverFalseLintFailures(): array
    {
        $dir = PluginHelper::getPluginsDir();
        if ($dir === '' || !is_dir($dir)) {
            return [];
        }
        $restored = [];
        foreach ((array) @scandir($dir) as $entry) {
            if (!is_string($entry) || $entry === '' || $entry[0] === '.' || !is_dir($dir . '/' . $entry)) {
                continue;
            }
            try {
                $state = PluginHealth::readState($entry);
            } catch (\Throwable $e) {
                continue;
            }
            if (empty($state['autoDisabled'])) {
                continue;
            }
            $reason = trim((string) ($state['autoDisabledReason'] ?? ''));
            if (preg_match('/^Stopped automatically after an? (?:lint|autoload) failure: PHP syntax check failed$/', $reason) !== 1) {
                continue;
            }
            if (!self::pluginFilesParse($dir . '/' . $entry)) {
                continue;
            }
            try {
                self::clearFailures($entry);
                $result = PluginState::setEnabled($entry, true, false);
                if (!empty($result['ok'])) {
                    $restored[] = $entry;
                    App::getInstance(true)->getLogger()->info('Plugin "' . $entry . '" was restored after a false syntax-check failure');
                }
            } catch (\Throwable $e) {
            }
        }

        return $restored;
    }

    public static function fail(string $plugin, string $stage, \Throwable | string $error, string $event = ''): void
    {
        $plugin = PluginHealth::safeId($plugin);
        if ($plugin === '') {
            $plugin = 'unknown';
        }
        if ($error instanceof \Throwable) {
            $message = $error->getMessage() !== '' ? $error->getMessage() : $error::class;
            $trace = $error->getTraceAsString();
            $file = $error->getFile();
            $line = $error->getLine();
            if ($file !== '') {
                $message .= ' in ' . $file . ':' . $line;
            }
        } else {
            $message = $error;
            $trace = '';
        }

        self::$quarantined[$plugin] = true;

        $autoDisableImmediately = in_array($stage, ['parse', 'lint', 'autoload', 'exit'], true);
        $failureCount = 1;
        try {
            $state = PluginHealth::record($plugin, $stage, $message, $event, $trace);
            $failureCount = (int) ($state['failureCount'] ?? 1);
        } catch (\Throwable $e) {
        }

        try {
            App::getInstance(true)->getLogger()->error(
                'Plugin "' . $plugin . '" failed during ' . $stage
                . ($event !== '' ? ' (' . $event . ')' : '')
                . ': ' . $message
            );
        } catch (\Throwable $e) {
        }

        if ($autoDisableImmediately || $failureCount >= self::FAILURE_THRESHOLD) {
            self::autoDisable($plugin, $stage, $message);
        }
    }

    public static function recordFatal(string $plugin, array $err): void
    {
        $message = (string) ($err['message'] ?? 'Fatal error');
        $file = (string) ($err['file'] ?? '');
        $line = (int) ($err['line'] ?? 0);
        if ($file !== '') {
            $message .= ' in ' . $file . ':' . $line;
        }
        self::fail($plugin, self::$currentStage ?? 'fatal', $message);
    }

    /**
     * Run a callback isolated to one plugin. Thrown errors are recorded and $fallback is returned.
     */
    public static function run(string $plugin, string $stage, callable $fn, mixed $fallback = null, string $event = ''): mixed
    {
        if (self::shouldSkip($plugin)) {
            return $fallback;
        }

        $previous = self::$current;
        $previousStage = self::$currentStage;
        self::$current = $plugin;
        self::$currentStage = $stage;
        $startedLevel = ob_get_level();
        ob_start();
        $caught = null;
        $result = $fallback;
        try {
            $result = $fn();
        } catch (\Throwable $e) {
            $caught = $e;
        } finally {
            $guard = 0;
            while (ob_get_level() > $startedLevel && $guard < 32) {
                ++$guard;
                $levelBefore = ob_get_level();
                $status = @ob_get_status();
                $flags = (int) ($status['flags'] ?? 0);
                $removable = !defined('PHP_OUTPUT_HANDLER_REMOVABLE')
                    || ($flags & PHP_OUTPUT_HANDLER_REMOVABLE) === PHP_OUTPUT_HANDLER_REMOVABLE;
                if (!$removable) {
                    break;
                }
                $leaked = @ob_get_clean();
                if (ob_get_level() >= $levelBefore) {
                    break;
                }
                if (is_string($leaked) && trim($leaked) !== '') {
                    try {
                        PluginHealth::record($plugin, 'output', 'Plugin wrote unexpected output during ' . $stage);
                    } catch (\Throwable $e) {
                    }
                }
            }
            self::$current = $previous;
            self::$currentStage = $previousStage;
        }

        if ($caught !== null) {
            if (self::isExpectedRequestException($caught)) {
                throw $caught;
            }
            self::fail($plugin, $stage, $caught, $event);

            return $fallback;
        }

        return $result;
    }

    /**
     * Lint, then include a plugin PHP file. Returns the require result, or null on failure.
     */
    public static function includeFile(string $plugin, string $path, string $stage, bool $once = false): mixed
    {
        if (self::shouldSkip($plugin)) {
            return null;
        }
        $error = self::lintFile($path);
        if ($error !== null) {
            $lintStage = str_contains(strtolower($error), 'process-stop') ? 'exit' : 'lint';
            self::fail($plugin, $lintStage, $error, $path);

            return null;
        }

        return self::run($plugin, $stage, static function () use ($path, $once) {
            return $once ? require_once $path : require $path;
        });
    }

    /**
     * PHP lint plus a scan for top-level exit/die. Cached by mtime and size.
     *
     * @return string|null Error message when the file should not be included
     */
    public static function lintFile(string $path): ?string
    {
        if (!is_file($path) || !is_readable($path)) {
            return 'File not found or not readable: ' . $path;
        }
        $mtime = (int) @filemtime($path);
        $size = (int) @filesize($path);
        $key = $path . ':' . $mtime . ':' . $size;
        if (isset(self::$lintMemory[$key])) {
            $cached = self::$lintMemory[$key];

            return $cached['ok'] ? null : $cached['error'];
        }

        $disk = self::readLintCache($path, $mtime, $size);
        if ($disk !== null) {
            self::$lintMemory[$key] = $disk;

            return $disk['ok'] ? null : $disk['error'];
        }

        $error = self::runPhpLint($path);
        if ($error === null) {
            $stop = self::processStopError($path);
            if ($stop !== null) {
                $error = $stop;
            }
        }

        $entry = [
            'mtime' => $mtime,
            'size' => $size,
            'ok' => $error === null,
            'error' => $error ?? '',
        ];
        self::$lintMemory[$key] = $entry;
        self::writeLintCache($path, $entry);

        return $error;
    }

    public static function identifierFromPath(string $path): ?string
    {
        $path = str_replace('\\', '/', $path);
        $dir = str_replace('\\', '/', rtrim(PluginHelper::getPluginsDir(), '/'));
        if ($dir !== '' && str_starts_with($path, $dir . '/')) {
            $rest = substr($path, strlen($dir) + 1);
            $id = strstr($rest, '/', true);
            if ($id === false) {
                $id = $rest;
            }
            $safe = PluginHealth::safeId($id);

            return $safe !== '' ? $safe : null;
        }
        if (preg_match('#/(?:storage/)?addons/([A-Za-z0-9._-]+)/#', $path, $matches) === 1) {
            return $matches[1];
        }

        return null;
    }

    /**
     * Wrap a plugin route controller so a thrown error becomes a JSON 500 for that route only.
     */
    public static function wrapRouteController(callable $controller, string $plugin, string $routeName = ''): callable
    {
        return static function (...$args) use ($controller, $plugin, $routeName) {
            if (self::shouldSkip($plugin)) {
                return ApiResponse::error('This plugin is unavailable', 'PLUGIN_UNAVAILABLE', 500);
            }

            $failed = new \stdClass();
            $result = self::run($plugin, 'route', static function () use ($controller, $args) {
                return $controller(...$args);
            }, $failed, $routeName);

            if ($result === $failed) {
                return ApiResponse::error('This plugin route could not be completed', 'PLUGIN_ROUTE_FAILED', 500);
            }

            return $result;
        };
    }

    public static function containsProcessStop(string $path, bool $anywhere = false): bool
    {
        $code = @file_get_contents($path);
        if (!is_string($code) || $code === '') {
            return false;
        }
        $tokens = token_get_all($code);
        $braceDepth = 0;
        $functionDepths = [];
        $constructDepths = [];
        $pendingFunction = false;
        $pendingConstruct = false;
        $count = count($tokens);

        for ($i = 0; $i < $count; ++$i) {
            $token = $tokens[$i];
            if (is_array($token)) {
                $id = $token[0];
                if ($id === T_CURLY_OPEN || $id === T_DOLLAR_OPEN_CURLY_BRACES) {
                    ++$braceDepth;
                    continue;
                }
                if ($id === T_FUNCTION || $id === T_FN) {
                    $pendingFunction = true;
                    $pendingConstruct = false;
                    for ($j = $i + 1; $j < $count; ++$j) {
                        $next = $tokens[$j];
                        if (is_array($next)) {
                            if (in_array($next[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_AMPERSAND_FOLLOWED_BY_VAR_OR_VARARG, T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG], true)) {
                                continue;
                            }
                            if ($next[0] === T_STRING && $next[1] === '__construct') {
                                $pendingConstruct = true;
                            }
                        } elseif ($next === '&') {
                            continue;
                        }
                        break;
                    }
                    continue;
                }
                if ($id === T_EXIT) {
                    $inFunction = $functionDepths !== [];
                    $inConstruct = $constructDepths !== [];
                    if ($anywhere || !$inFunction || $inConstruct) {
                        return true;
                    }
                }
                continue;
            }
            if ($token === '{') {
                ++$braceDepth;
                if ($pendingFunction) {
                    $functionDepths[] = $braceDepth;
                    if ($pendingConstruct) {
                        $constructDepths[] = $braceDepth;
                    }
                    $pendingFunction = false;
                    $pendingConstruct = false;
                }
            } elseif ($token === '}') {
                if ($functionDepths !== [] && $braceDepth === end($functionDepths)) {
                    array_pop($functionDepths);
                }
                if ($constructDepths !== [] && $braceDepth === end($constructDepths)) {
                    array_pop($constructDepths);
                }
                $braceDepth = max(0, $braceDepth - 1);
            } elseif ($token === ';' && $pendingFunction) {
                $pendingFunction = false;
                $pendingConstruct = false;
            }
        }

        return false;
    }

    private static function pluginFilesParse(string $dir): bool
    {
        try {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)
            );
            foreach ($iterator as $file) {
                if (!$file instanceof \SplFileInfo || !$file->isFile() || strtolower($file->getExtension()) !== 'php') {
                    continue;
                }
                if (str_contains(str_replace('\\', '/', $file->getPathname()), '/vendor/')) {
                    continue;
                }
                // Parse errors only: helper scripts may legitimately call exit.
                if (self::runPhpLint($file->getPathname()) !== null) {
                    return false;
                }
            }
        } catch (\Throwable $e) {
            return false;
        }

        return true;
    }

    private static function isExpectedRequestException(\Throwable $e): bool
    {
        return $e instanceof BadRequestException
            || $e instanceof ResourceNotFoundException
            || $e instanceof MethodNotAllowedException
            || $e instanceof WingsConnectionException;
    }

    private static function autoDisable(string $plugin, string $stage, string $message): void
    {
        $reason = 'Stopped automatically after a ' . $stage . ' failure: ' . $message;
        try {
            PluginHealth::patchState($plugin, static function (array $state) use ($reason): array {
                $state['autoDisabled'] = true;
                $state['autoDisabledReason'] = $reason;
                $state['autoDisabledAt'] = gmdate('c');

                return $state;
            });
        } catch (\Throwable $e) {
        }

        try {
            // Avoid running lifecycle hooks on a plugin that already failed.
            PluginState::setEnabled($plugin, false, false);
        } catch (\Throwable $e) {
        }
    }

    /**
     * Syntax check done in-process with the tokenizer, so it never depends on
     * spawning a PHP binary. Spawning a child from a threaded web runtime
     * (FrankenPHP workers) can fail spuriously under load, and that must never
     * mark a valid plugin as broken.
     *
     * @return string|null Parse error text, or null when the file parses (or the check cannot run)
     */
    private static function runPhpLint(string $path): ?string
    {
        if (!function_exists('token_get_all') || !defined('TOKEN_PARSE')) {
            self::warnLintUnavailable('the tokenizer extension is not available');

            return null;
        }
        $code = @file_get_contents($path);
        if (!is_string($code)) {
            return 'File not found or not readable: ' . $path;
        }
        if ($code === '') {
            return null;
        }

        try {
            // TOKEN_PARSE makes the tokenizer run the real parser, which throws ParseError.
            $tokens = token_get_all($code, TOKEN_PARSE);
            unset($tokens);
        } catch (\ParseError $e) {
            return 'Parse error: ' . $e->getMessage() . ' in ' . $path . ' on line ' . $e->getLine();
        } catch (\Throwable $e) {
            // The check itself could not finish. That says nothing about the plugin, so load it.
            self::warnLintUnavailable($e->getMessage());

            return null;
        }

        return null;
    }

    private static function warnLintUnavailable(string $reason): void
    {
        try {
            App::getInstance(true)->getLogger()->warning('Plugin syntax check skipped: ' . $reason);
        } catch (\Throwable $e) {
        }
    }

    /**
     * Reject exit/die at file top-level, and any exit/die in route or cron files.
     */
    private static function processStopError(string $path): ?string
    {
        $normalized = str_replace('\\', '/', $path);
        $strict = str_contains($normalized, '/Routes/') || str_contains($normalized, '/Cron/');
        if (!self::containsProcessStop($path, $strict)) {
            return null;
        }

        return $strict
            ? 'Plugin file uses a process-stop function (exit/die) and was skipped'
            : 'Plugin file uses a top-level process-stop function (exit/die) and was skipped';
    }

    /**
     * @return array{mtime: int, size: int, ok: bool, error: string}|null
     */
    private static function readLintCache(string $path, int $mtime, int $size): ?array
    {
        $file = self::lintCachePath($path);
        if ($file === null || !is_file($file)) {
            return null;
        }
        $raw = @file_get_contents($file);
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($decoded)) {
            return null;
        }
        if ((int) ($decoded['mtime'] ?? 0) !== $mtime || (int) ($decoded['size'] ?? 0) !== $size) {
            return null;
        }

        return [
            'mtime' => $mtime,
            'size' => $size,
            'ok' => !empty($decoded['ok']),
            'error' => (string) ($decoded['error'] ?? ''),
        ];
    }

    /**
     * @param array{mtime: int, size: int, ok: bool, error: string} $entry
     */
    private static function writeLintCache(string $path, array $entry): void
    {
        $file = self::lintCachePath($path);
        if ($file === null) {
            return;
        }
        $dir = dirname($file);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        @file_put_contents($file, json_encode($entry, JSON_UNESCAPED_SLASHES), LOCK_EX);
    }

    private static function lintCachePath(string $path): ?string
    {
        $dir = self::$lintCacheDir;
        if ($dir === null || $dir === '') {
            if (!defined('APP_CACHE_DIR')) {
                return null;
            }
            $dir = rtrim((string) APP_CACHE_DIR, '/') . '/plugin-lint';
        }

        return $dir . '/' . hash('sha256', self::LINT_CACHE_VERSION . ':' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . ':' . $path) . '.json';
    }
}
