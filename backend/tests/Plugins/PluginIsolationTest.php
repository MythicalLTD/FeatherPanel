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

use App\App;
use App\Plugins\PluginState;
use App\Plugins\PluginHealth;
use App\Plugins\PluginHelper;
use App\Plugins\PluginManager;
use PHPUnit\Framework\TestCase;
use App\Plugins\PluginIsolation;
use App\Runtime\RequestLifecycle;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\HttpFoundation\Exception\BadRequestException;
use App\Controllers\Admin\SettingsController as AdminSettingsController;
use App\Controllers\System\SettingsController as SystemSettingsController;

class PluginIsolationTest extends TestCase
{
    private string $addonsDir;
    private string $healthDir;
    private string $lintDir;
    private string $safeModeFile;
    private static bool $autoloadRegistered = false;

    protected function setUp(): void
    {
        App::getInstance(false, true, true);
        if (!defined('APP_VERSION')) {
            define('APP_VERSION', 'v1.5.6');
        }
        if (!defined('APP_UPSTREAM')) {
            define('APP_UPSTREAM', 'stable');
        }
        if (!defined('SYSTEM_KERNEL_NAME')) {
            define('SYSTEM_KERNEL_NAME', 'test');
        }
        if (!defined('SYSTEM_OS_NAME')) {
            define('SYSTEM_OS_NAME', 'test');
        }
        $this->addonsDir = sys_get_temp_dir() . '/fp-iso-addons-' . uniqid('', true);
        $this->healthDir = sys_get_temp_dir() . '/fp-iso-health-' . uniqid('', true);
        $this->lintDir = sys_get_temp_dir() . '/fp-iso-lint-' . uniqid('', true);
        $this->safeModeFile = sys_get_temp_dir() . '/fp-iso-safe-' . uniqid('', true) . '.flag';
        mkdir($this->addonsDir, 0777, true);
        mkdir($this->healthDir, 0777, true);
        mkdir($this->lintDir, 0777, true);

        PluginHelper::setPluginsDir($this->addonsDir);
        PluginHealth::setLogDir($this->healthDir);
        PluginIsolation::reset();
        PluginIsolation::setLintCacheDir($this->lintDir);
        PluginIsolation::setSafeModeFile($this->safeModeFile);
        PluginIsolation::setSafeModeOverride(false);
        PluginIsolation::register();
        $this->clearAddonStates();

        if (!self::$autoloadRegistered) {
            self::$autoloadRegistered = true;
            spl_autoload_register(static function (string $class): void {
                $prefix = 'App\\Addons\\';
                if (!str_starts_with($class, $prefix)) {
                    return;
                }
                $dir = PluginHelper::getPluginsDir();
                if ($dir === '') {
                    return;
                }
                $path = $dir . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
                if (is_file($path)) {
                    require $path;
                }
            });
        }
    }

    protected function tearDown(): void
    {
        PluginIsolation::reset();
        PluginIsolation::setSafeModeOverride(null);
        PluginIsolation::setSafeModeFile(null);
        PluginIsolation::setLintCacheDir(null);
        PluginHealth::setLogDir(null);
        PluginHelper::setPluginsDir(null);
        $this->clearAddonStates();
        $this->deleteTree($this->addonsDir);
        $this->deleteTree($this->healthDir);
        $this->deleteTree($this->lintDir);
        if (is_file($this->safeModeFile)) {
            @unlink($this->safeModeFile);
        }
    }

    public function testLintDetectsParseErrorWithoutIncludingTheFile(): void
    {
        $plugin = 'brokenparse';
        $file = $this->writePlugin($plugin, '<?php this is not valid php {{{');
        $error = PluginIsolation::lintFile($file);
        $this->assertNotNull($error);
        $this->assertStringContainsString('syntax', strtolower($error) . ' parse ' . $error);
        $this->assertNull(PluginIsolation::includeFile($plugin, $file, 'load'));
        $state = PluginHealth::readState($plugin);
        $this->assertNotNull($state['lastError']);
        $this->assertTrue(PluginIsolation::isQuarantined($plugin));
        $this->assertTrue(PluginIsolation::isAutoDisabled($plugin));
    }

    public function testTopLevelExitIsRejected(): void
    {
        $plugin = 'brokenexit';
        $file = $this->writePlugin($plugin, "<?php\nexit(1);\n");
        $error = PluginIsolation::lintFile($file);
        $this->assertNotNull($error);
        $this->assertStringContainsString('process-stop', $error);
        $this->assertNull(PluginIsolation::includeFile($plugin, $file, 'load'));
        $this->assertTrue(PluginIsolation::isQuarantined($plugin));
    }

    public function testEchoDuringLoadIsDiscardedAndDoesNotBreakSettings(): void
    {
        $plugin = 'brokenecho';
        $this->writeValidPlugin($plugin, <<<'PHP'
    public function __construct()
    {
        echo 'LEAKED_PLUGIN_OUTPUT';
    }
PHP);
        $manager = new PluginManager();
        ob_start();
        $manager->loadKernel();
        $leaked = ob_get_clean();
        $this->assertStringNotContainsString('LEAKED_PLUGIN_OUTPUT', (string) $leaked);
        $this->assertSettingsStayOk();
    }

    public function testConstructorExceptionIsIsolatedAndSettingsStayOk(): void
    {
        $plugin = 'brokenctor';
        $this->writeValidPlugin($plugin, <<<'PHP'
    public function __construct()
    {
        throw new \RuntimeException('constructor exploded');
    }
PHP);
        $manager = new PluginManager();
        $manager->loadKernel();
        $this->assertNotContains($plugin, $manager->getLoadedMemoryPlugins());
        $this->assertTrue(PluginIsolation::isQuarantined($plugin));
        $state = PluginHealth::readState($plugin);
        $this->assertStringContainsString('constructor exploded', (string) ($state['lastError']['message'] ?? ''));
        $this->assertNotEmpty($state['lastError']['trace'] ?? '');
        $this->assertSettingsStayOk();
    }

    public function testProcessEventsExceptionIsIsolated(): void
    {
        $plugin = 'brokenevents';
        $this->writeValidPlugin($plugin, '', <<<'PHP'
    public static function processEvents(\App\Plugins\PluginEvents $event): void
    {
        throw new \RuntimeException('processEvents exploded');
    }
PHP);
        $manager = new PluginManager();
        $manager->loadKernel();
        $this->assertNotContains($plugin, $manager->getLoadedMemoryPlugins());
        $this->assertTrue(PluginIsolation::isQuarantined($plugin));
        $this->assertSettingsStayOk();
    }

    public function testBrokenRouteFileDoesNotPreventCoreSettings(): void
    {
        $plugin = 'brokenroute';
        $this->writeValidPlugin($plugin);
        $routeDir = $this->addonsDir . '/' . $plugin . '/Routes';
        mkdir($routeDir, 0777, true);
        file_put_contents($routeDir . '/Broken.php', "<?php\nthis is not valid php {{{");

        $app = App::getInstance(false, true, true);
        $routes = new RouteCollection();
        $app->registerRouteFile($routes, $routeDir . '/Broken.php');
        $this->assertCount(0, $routes);
        $this->assertTrue(PluginIsolation::isQuarantined($plugin));
        $this->assertSettingsStayOk();
    }

    public function testThrowingRouteHandlerReturnsJson500WithoutAffectingSettings(): void
    {
        $plugin = 'brokenhandler';
        $controller = PluginIsolation::wrapRouteController(static function () {
            throw new RuntimeException('handler exploded');
        }, $plugin, 'demo-route');

        $response = $controller();
        $this->assertSame(500, $response->getStatusCode());
        $payload = json_decode((string) $response->getContent(), true);
        $this->assertIsArray($payload);
        $this->assertFalse($payload['success'] ?? true);
        $this->assertSame('PLUGIN_ROUTE_FAILED', $payload['error_code'] ?? $payload['error'] ?? '');
        $this->assertTrue(PluginIsolation::isQuarantined($plugin));
        $this->assertSettingsStayOk();
    }

    public function testInvalidConfigIsRecordedAndSkipped(): void
    {
        $plugin = 'brokenconf';
        mkdir($this->addonsDir . '/' . $plugin, 0777, true);
        file_put_contents($this->addonsDir . '/' . $plugin . '/conf.yml', 'this: [is: invalid: yaml:');
        $manager = new PluginManager();
        $manager->loadKernel();
        $this->assertNotContains($plugin, $manager->getLoadedMemoryPlugins());
        $state = PluginHealth::readState($plugin);
        $this->assertNotNull($state['lastError']);
        $this->assertSame('config', $state['lastError']['source']);
        $this->assertSettingsStayOk();
    }

    public function testEventListenerExceptionDoesNotBreakSettings(): void
    {
        global $eventManager;
        $eventManager = new \App\Plugins\PluginEvents();
        $eventManager->on(\App\Plugins\Events\Events\SettingsEvent::onSettingsRetrieved(), static function () {
            throw new RuntimeException('settings hook exploded');
        });
        $this->assertSettingsStayOk();
        $eventManager = new \App\Plugins\PluginEvents();
    }

    public function testSafeModeSkipsAllPlugins(): void
    {
        $plugin = 'safeskip';
        $this->writeValidPlugin($plugin);
        PluginIsolation::setSafeModeOverride(true);
        $manager = new PluginManager();
        $manager->loadKernel();
        $this->assertSame([], $manager->getLoadedMemoryPlugins());
        $this->assertTrue(PluginIsolation::shouldSkip($plugin));
    }

    public function testSafeModeFlagFileRoundTrip(): void
    {
        $this->assertFalse(PluginIsolation::isSafeMode());
        $this->assertTrue(PluginIsolation::setSafeMode(true));
        PluginIsolation::setSafeModeOverride(null);
        $this->assertTrue(PluginIsolation::isSafeMode());
        $this->assertTrue(PluginIsolation::setSafeMode(false));
        PluginIsolation::setSafeModeOverride(null);
        $this->assertFalse(PluginIsolation::isSafeMode());
    }

    public function testClearFailuresAllowsRetry(): void
    {
        $plugin = 'retryme';
        PluginIsolation::fail($plugin, 'lint', 'syntax error');
        $this->assertTrue(PluginIsolation::isAutoDisabled($plugin));
        $this->assertTrue(PluginIsolation::isQuarantined($plugin));
        PluginIsolation::clearFailures($plugin);
        $this->assertFalse(PluginIsolation::isQuarantined($plugin));
        $state = PluginHealth::readState($plugin);
        $this->assertFalse(!empty($state['autoDisabled']));
        $this->assertSame(0, (int) $state['failureCount']);
        $this->assertNull($state['lastError']);
        $this->assertNotEmpty($state['errors']);
    }

    public function testRepeatedFailuresSetAutoDisabled(): void
    {
        $plugin = 'repeatfail';
        PluginIsolation::clearQuarantine($plugin);
        PluginIsolation::fail($plugin, 'event', 'one');
        $this->assertFalse(PluginIsolation::isAutoDisabled($plugin) && PluginHealth::readState($plugin)['failureCount'] < PluginIsolation::FAILURE_THRESHOLD);
        PluginIsolation::clearQuarantine($plugin);
        PluginIsolation::fail($plugin, 'event', 'two');
        PluginIsolation::clearQuarantine($plugin);
        PluginIsolation::fail($plugin, 'event', 'three');
        $this->assertTrue(PluginIsolation::isAutoDisabled($plugin));
        $diag = PluginHealth::diagnostics($plugin);
        $this->assertTrue($diag['autoDisabled']);
        $this->assertNotEmpty($diag['autoDisabledReason']);
    }

    public function testFailuresOutsideTheWindowDoNotAutoDisable(): void
    {
        $plugin = 'stalefail';
        PluginIsolation::clearQuarantine($plugin);
        PluginIsolation::fail($plugin, 'event', 'one');
        PluginIsolation::clearQuarantine($plugin);
        PluginIsolation::fail($plugin, 'event', 'two');
        PluginHealth::patchState($plugin, static function (array $state): array {
            $state['lastFailureAt'] = gmdate('c', time() - PluginHealth::FAILURE_COUNT_WINDOW_SECONDS - 60);

            return $state;
        });
        PluginIsolation::clearQuarantine($plugin);
        PluginIsolation::fail($plugin, 'event', 'three later');
        $this->assertFalse(PluginIsolation::isAutoDisabled($plugin));
        $this->assertSame(1, (int) PluginHealth::readState($plugin)['failureCount']);
    }

    public function testKernelWithManyBrokenPluginsLeavesSettingsHealthy(): void
    {
        $this->writePlugin('brokenparse', '<?php function (');
        $this->writeValidPlugin('brokenctor', <<<'PHP'
    public function __construct()
    {
        throw new \Error('fatal-ish constructor');
    }
PHP);
        $this->writeValidPlugin('brokenevents', '', <<<'PHP'
    public static function processEvents(\App\Plugins\PluginEvents $event): void
    {
        throw new \RuntimeException('events down');
    }
PHP);
        mkdir($this->addonsDir . '/brokenconf', 0777, true);
        file_put_contents($this->addonsDir . '/brokenconf/conf.yml', '{not yaml');
        $this->writePlugin('brokenexit', "<?php\ndie('nope');\n");

        $manager = new PluginManager();
        $manager->loadKernel();
        $this->assertSame([], $manager->getLoadedMemoryPlugins());
        $this->assertSettingsStayOk();
    }

    public function testIdentifierFromPathAndWrapUsesPluginDir(): void
    {
        $path = $this->addonsDir . '/demoplug/Routes/A.php';
        $this->assertSame('demoplug', PluginIsolation::identifierFromPath($path));
    }

    public function testRequestResetClearsQuarantineOnly(): void
    {
        PluginIsolation::setSafeModeOverride(false);
        PluginIsolation::fail('tmpplug', 'event', 'boom');
        $this->assertTrue(PluginIsolation::isQuarantined('tmpplug'));
        PluginIsolation::clearRequestState();
        $this->assertFalse(PluginIsolation::isQuarantined('tmpplug'));
        $this->assertFalse(PluginIsolation::isSafeMode());
    }

    public function testRequestLifecycleClearsQuarantine(): void
    {
        PluginIsolation::register();
        PluginIsolation::fail('tmpplug', 'event', 'boom');
        $this->assertTrue(PluginIsolation::isQuarantined('tmpplug'));
        RequestLifecycle::reset();
        $this->assertFalse(PluginIsolation::isQuarantined('tmpplug'));
    }

    public function testRouteHandlerStringResultIsPreserved(): void
    {
        $controller = PluginIsolation::wrapRouteController(static function () {
            return 'OK';
        }, 'stringroute', 'ok');

        $this->assertSame('OK', $controller());
        $this->assertFalse(PluginIsolation::isQuarantined('stringroute'));
    }

    public function testBadRequestFromRouteIsNotAPluginFailure(): void
    {
        $controller = PluginIsolation::wrapRouteController(static function () {
            throw new BadRequestException('bad search');
        }, 'badreq', 'search');

        $thrown = null;
        try {
            $controller();
        } catch (BadRequestException $e) {
            $thrown = $e;
        }
        $this->assertInstanceOf(BadRequestException::class, $thrown);
        $this->assertFalse(PluginIsolation::isQuarantined('badreq'));
    }

    public function testExitInsideFileLevelIfIsRejected(): void
    {
        $plugin = 'brokenifexit';
        $file = $this->writePlugin($plugin, "<?php\nif (true) { exit(1); }\n");
        $error = PluginIsolation::lintFile($file);
        $this->assertNotNull($error);
        $this->assertStringContainsString('process-stop', (string) $error);
    }

    public function testExitInsideConstructorIsRejected(): void
    {
        $plugin = 'brokenconexit';
        $file = $this->writePlugin($plugin, <<<'PHP'
<?php
class Demo
{
    public function __construct()
    {
        exit(1);
    }
}
PHP);
        $error = PluginIsolation::lintFile($file);
        $this->assertNotNull($error);
        $this->assertStringContainsString('process-stop', (string) $error);
    }

    public function testExitInsideRegularFunctionIsAllowed(): void
    {
        $plugin = 'fnexitok';
        $file = $this->writePlugin($plugin, <<<'PHP'
<?php
function helper()
{
    exit(1);
}
PHP);
        $this->assertNull(PluginIsolation::lintFile($file));
    }

    public function testLintDoesNotSpawnAProcessAndReportsParserMessage(): void
    {
        $file = $this->writePlugin('brokenmsg', "<?php\nclass Demo {\n    public function f( { }\n}\n");
        $error = PluginIsolation::lintFile($file);
        $this->assertNotNull($error);
        $this->assertStringContainsString('Parse error', $error);
        $this->assertStringContainsString($file, $error);
        $this->assertStringContainsString('line 3', $error);
        $this->assertNotSame('PHP syntax check failed', $error);
    }

    public function testValidPluginPassesLintWithoutAnyPhpBinary(): void
    {
        $file = $this->writeValidPlugin('brokenvalid');
        $previousPath = getenv('PATH');
        putenv('PATH=/nonexistent');
        try {
            $this->assertNull(PluginIsolation::lintFile($file));
        } finally {
            putenv('PATH=' . $previousPath);
        }
    }

    public function testLintResultIsCachedAndInvalidatedWhenTheFileChanges(): void
    {
        $file = $this->writeValidPlugin('brokencache');
        $this->assertNull(PluginIsolation::lintFile($file));
        $cached = glob($this->lintDir . '/*.json') ?: [];
        $this->assertCount(1, $cached);

        // A fresh process reads the disk entry.
        PluginIsolation::reset();
        PluginIsolation::setLintCacheDir($this->lintDir);
        $this->assertNull(PluginIsolation::lintFile($file));
        $this->assertCount(1, glob($this->lintDir . '/*.json') ?: []);

        // A changed file is checked again.
        file_put_contents($file, "<?php\nthis is not php {{{\n");
        touch($file, time() + 5);
        clearstatcache();
        $this->assertNotNull(PluginIsolation::lintFile($file));
    }

    public function testStaleFailureFromTheOldCheckerIsIgnored(): void
    {
        $file = $this->writeValidPlugin('brokenstale');
        $mtime = (int) filemtime($file);
        $size = (int) filesize($file);
        // The key an earlier build used for a failed child-process check.
        $oldKey = $this->lintDir . '/' . hash('sha256', $file) . '.json';
        file_put_contents($oldKey, json_encode(['mtime' => $mtime, 'size' => $size, 'ok' => false, 'error' => 'PHP syntax check failed']));

        $this->assertNull(PluginIsolation::lintFile($file));
    }

    public function testPluginStoppedByAFalseSyntaxFailureIsRestored(): void
    {
        $plugin = 'brokenfalse';
        $this->writeValidPlugin($plugin);
        PluginIsolation::fail($plugin, 'lint', 'PHP syntax check failed');
        $this->assertTrue(PluginIsolation::isAutoDisabled($plugin));
        $this->assertFalse(PluginState::isEnabled($plugin));

        $restored = PluginIsolation::recoverFalseLintFailures();

        $this->assertContains($plugin, $restored);
        $this->assertFalse(PluginIsolation::isAutoDisabled($plugin));
        $this->assertTrue(PluginState::isEnabled($plugin));
    }

    public function testRecoveryIgnoresHelperScriptsThatCallExit(): void
    {
        $plugin = 'brokenhelper';
        $this->writeValidPlugin($plugin);
        mkdir($this->addonsDir . '/' . $plugin . '/tests', 0777, true);
        file_put_contents($this->addonsDir . '/' . $plugin . '/tests/run.php', "<?php\nexit(0);\n");
        PluginIsolation::fail($plugin, 'autoload', 'PHP syntax check failed');

        $restored = PluginIsolation::recoverFalseLintFailures();

        $this->assertContains($plugin, $restored);
        $this->assertTrue(PluginState::isEnabled($plugin));
    }

    public function testGenuinelyBrokenPluginStaysStoppedAfterRecovery(): void
    {
        $plugin = 'brokenreal';
        $this->writePlugin($plugin, "<?php\nclass Brokenreal { function f( { }\n");
        $this->writeConf($plugin, 'Brokenreal');
        // Same stop reason as the false failure, but the file really is broken.
        PluginIsolation::fail($plugin, 'lint', 'PHP syntax check failed');

        $restored = PluginIsolation::recoverFalseLintFailures();

        $this->assertNotContains($plugin, $restored);
        $this->assertTrue(PluginIsolation::isAutoDisabled($plugin));
    }

    public function testPluginStoppedForAnotherReasonIsNotRestored(): void
    {
        $plugin = 'brokenother';
        $this->writeValidPlugin($plugin);
        PluginIsolation::fail($plugin, 'lint', 'Parse error: syntax error, unexpected end of file in x.php on line 3');

        $restored = PluginIsolation::recoverFalseLintFailures();

        $this->assertNotContains($plugin, $restored);
        $this->assertTrue(PluginIsolation::isAutoDisabled($plugin));
    }

    private function assertSettingsStayOk(): void
    {
        $system = new SystemSettingsController();
        $systemResponse = $system->index(Request::create('/api/system/settings', 'GET'));
        $this->assertSame(200, $systemResponse->getStatusCode(), (string) $systemResponse->getContent());
        $systemData = json_decode((string) $systemResponse->getContent(), true);
        $this->assertTrue($systemData['success'] ?? false);
        $this->assertArrayHasKey('settings', $systemData['data'] ?? []);

        $admin = new AdminSettingsController();
        $adminResponse = $admin->index(Request::create('/api/admin/settings', 'GET'));
        $this->assertSame(200, $adminResponse->getStatusCode(), (string) $adminResponse->getContent());
        $adminData = json_decode((string) $adminResponse->getContent(), true);
        $this->assertTrue($adminData['success'] ?? false);
        $this->assertArrayHasKey('settings', $adminData['data'] ?? []);
    }

    /**
     * Write a plugin PHP file (and optional conf) and return the PHP path.
     */
    private function writePlugin(string $identifier, string $php, ?string $className = null): string
    {
        $dir = $this->addonsDir . '/' . $identifier;
        if (!is_dir($dir)) {
            mkdir($dir, 0777, true);
        }
        $className = $className ?? $this->className($identifier);
        $file = $dir . '/' . $className . '.php';
        file_put_contents($file, $php);
        if (!is_file($dir . '/conf.yml') && !str_starts_with(ltrim($php), 'this') && str_contains($php, 'namespace')) {
            $this->writeConf($identifier, $className);
        } elseif (!is_file($dir . '/conf.yml') && preg_match('/class\s+' . preg_quote($className, '/') . '/', $php)) {
            $this->writeConf($identifier, $className);
        }

        return $file;
    }

    private function writeValidPlugin(string $identifier, string $extraClassBody = '', string $processEvents = ''): string
    {
        $className = $this->className($identifier);
        $processEvents = $processEvents !== '' ? $processEvents : <<<'PHP'
    public static function processEvents(\App\Plugins\PluginEvents $event): void
    {
    }
PHP;
        $php = <<<PHP
<?php

namespace App\\Addons\\{$identifier};

use App\\Plugins\\AppPlugin;
use App\\Plugins\\PluginEvents;

class {$className} implements AppPlugin
{
{$extraClassBody}
{$processEvents}

    public static function pluginInstall(): void
    {
    }

    public static function pluginUninstall(): void
    {
    }
}
PHP;
        $dir = $this->addonsDir . '/' . $identifier;
        if (!is_dir($dir)) {
            mkdir($dir, 0777, true);
        }
        $file = $dir . '/' . $className . '.php';
        file_put_contents($file, $php);
        $this->writeConf($identifier, $className);

        return $file;
    }

    private function writeConf(string $identifier, string $className): void
    {
        $yaml = <<<YML
plugin:
  name: {$className}
  identifier: {$identifier}
  description: Isolation fixture
  version: '1.0.0'
  target: v1.5.6
  author: ['Tests']
  icon: icon.png
  flags: ['hasEvents']
  dependencies: []
  requiredConfigs: []
YML;
        file_put_contents($this->addonsDir . '/' . $identifier . '/conf.yml', $yaml);
    }

    private function className(string $identifier): string
    {
        return str_replace(' ', '', ucwords(str_replace('_', ' ', $identifier)));
    }

    private function clearAddonStates(): void
    {
        try {
            $pdo = \App\Chat\Database::getPdoConnection();
            $pdo->exec("DELETE FROM featherpanel_addons WHERE name LIKE 'broken%' OR name IN ('safeskip', 'retryme', 'repeatfail', 'brokenecho')");
        } catch (Throwable $e) {
        }
        PluginState::resetCache();
    }

    private function deleteTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($dir);
    }
}
