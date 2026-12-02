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

use App\Plugins\PluginHealth;
use PHPUnit\Framework\TestCase;

class PluginHealthTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/fp-plugin-health-' . uniqid('', true);
        mkdir($this->dir, 0777, true);
        PluginHealth::setLogDir($this->dir);
    }

    protected function tearDown(): void
    {
        PluginHealth::setLogDir(null);
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->dir);
    }

    public function testRecordPersistsLastErrorAndLogTail(): void
    {
        PluginHealth::record('demo', 'cron', 'first failure', 'Tick');
        PluginHealth::record('demo', 'event', 'second failure', 'onMailSent');
        $state = PluginHealth::readState('demo');
        $this->assertSame('event', $state['lastError']['source']);
        $this->assertSame('second failure', $state['lastError']['message']);
        $this->assertCount(2, $state['errors']);
        $tail = PluginHealth::logTail('demo');
        $this->assertCount(2, $tail);
        $this->assertStringContainsString('second failure', $tail[1]);
    }

    public function testDiagnosticsIncludesIdentifierAndLogTail(): void
    {
        PluginHealth::record('demo', 'load', 'boot failed');
        $diag = PluginHealth::diagnostics('demo');
        $this->assertSame('demo', $diag['identifier']);
        $this->assertSame('boot failed', $diag['lastError']['message']);
        $this->assertNotEmpty($diag['logTail']);
        $this->assertArrayHasKey('pendingMigrations', $diag);
        $this->assertArrayHasKey('phpVersion', $diag);
    }

    public function testClearCurrentErrorDropsLastErrorButKeepsTheLog(): void
    {
        PluginHealth::record('demo', 'lint', 'PHP syntax check failed');
        PluginHealth::clearCurrentError('demo');
        $state = PluginHealth::readState('demo');
        $this->assertNull($state['lastError']);
        $this->assertSame(1, (int) $state['failureCount']);
        $this->assertCount(1, $state['errors']);
        $this->assertSame('PHP syntax check failed', $state['errors'][0]['message']);
        $diag = PluginHealth::diagnostics('demo');
        $this->assertNull($diag['lastError']);
        $this->assertNotEmpty($diag['logTail']);
    }

    public function testFailuresOutsideTheWindowStartANewCount(): void
    {
        PluginHealth::record('demo', 'event', 'old failure');
        PluginHealth::patchState('demo', static function (array $state): array {
            $old = gmdate('c', time() - PluginHealth::FAILURE_COUNT_WINDOW_SECONDS - 60);
            $state['lastFailureAt'] = $old;
            if (isset($state['errors'][0]) && is_array($state['errors'][0])) {
                $state['errors'][0]['at'] = $old;
            }

            return $state;
        });
        $state = PluginHealth::record('demo', 'event', 'new failure');
        $this->assertSame(1, (int) $state['failureCount']);
        $this->assertSame('new failure', $state['lastError']['message']);
        $this->assertCount(2, $state['errors']);
    }

    public function testFailuresInsideTheWindowKeepCounting(): void
    {
        PluginHealth::record('demo', 'event', 'one');
        PluginHealth::record('demo', 'event', 'two');
        $state = PluginHealth::readState('demo');
        $this->assertSame(2, (int) $state['failureCount']);
        $this->assertNotNull($state['lastFailureAt']);
    }

    public function testNextFailureCountResetsAfterTheWindow(): void
    {
        $now = 1_700_000_000;
        $this->assertSame(1, PluginHealth::nextFailureCount([
            'failureCount' => 2,
            'lastFailureAt' => gmdate('c', $now - PluginHealth::FAILURE_COUNT_WINDOW_SECONDS),
        ], $now));
        $this->assertSame(3, PluginHealth::nextFailureCount([
            'failureCount' => 2,
            'lastFailureAt' => gmdate('c', $now - PluginHealth::FAILURE_COUNT_WINDOW_SECONDS + 1),
        ], $now));
    }
}
