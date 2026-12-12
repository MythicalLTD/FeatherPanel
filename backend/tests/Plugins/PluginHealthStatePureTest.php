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

use ReflectionMethod;
use App\Plugins\PluginHealth;
use PHPUnit\Framework\TestCase;

/**
 * Pure health-state shape helpers (no filesystem log writes).
 */
class PluginHealthStatePureTest extends TestCase
{
    public function testDefaultStateShape(): void
    {
        $state = PluginHealth::defaultState();
        $this->assertNull($state['lastError']);
        $this->assertSame([], $state['errors']);
        $this->assertSame(0, $state['failureCount']);
        $this->assertFalse($state['autoDisabled']);
        $this->assertSame('', $state['autoDisabledReason']);
    }

    public function testNormalizeStateCoercesAndClamps(): void
    {
        $out = PluginHealth::normalizeState([
            'lastError' => 'not-array',
            'errors' => ['a' => ['message' => 'x'], 'b' => ['message' => 'y']],
            'failureCount' => -3,
            'lastFailureAt' => 12345,
            'autoDisabled' => 1,
            'autoDisabledReason' => 'lint',
            'autoDisabledAt' => '2024-01-01T00:00:00Z',
            'extra' => 'dropped',
        ]);

        $this->assertNull($out['lastError']);
        $this->assertSame(['message' => 'x'], $out['errors'][0]);
        $this->assertSame(['message' => 'y'], $out['errors'][1]);
        $this->assertSame(0, $out['failureCount']);
        $this->assertNull($out['lastFailureAt']);
        $this->assertTrue($out['autoDisabled']);
        $this->assertSame('lint', $out['autoDisabledReason']);
        $this->assertSame('2024-01-01T00:00:00Z', $out['autoDisabledAt']);
        $this->assertArrayNotHasKey('extra', $out);
    }

    public function testSafeIdStripsUnsafeCharacters(): void
    {
        $this->assertSame('demo_plug.1-x', PluginHealth::safeId('demo_plug.1-x'));
        $this->assertSame('evil', PluginHealth::safeId('../evil/../'));
        $this->assertSame('', PluginHealth::safeId('***'));
    }

    public function testParseTimeAcceptsIsoAndRejectsGarbage(): void
    {
        $m = new ReflectionMethod(PluginHealth::class, 'parseTime');
        $this->assertNull($m->invoke(null, null));
        $this->assertNull($m->invoke(null, ''));
        $this->assertNull($m->invoke(null, 123));
        $this->assertNull($m->invoke(null, 'not-a-date'));
        $ts = $m->invoke(null, '2020-01-02T03:04:05Z');
        $this->assertIsInt($ts);
        $this->assertSame(strtotime('2020-01-02T03:04:05Z'), $ts);
    }
}
