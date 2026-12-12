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
use App\Plugins\PluginEvents;
use PHPUnit\Framework\TestCase;

/**
 * Unwrap wrapped listener entries back to bare callables.
 */
class PluginEventsUnwrapListenersPureTest extends TestCase
{
    public function testUnwrapKeepsLegacyCallablesAndWrappedEntries(): void
    {
        $m = new ReflectionMethod(PluginEvents::class, 'unwrapListeners');
        $a = static function (): void {
        };
        $b = static function (): int {
            return 1;
        };

        $out = $m->invoke(null, [
            ['listener' => $a, 'plugin' => 'demo'],
            $b,
            ['listener' => 'not-callable', 'plugin' => 'x'],
            ['plugin' => 'missing'],
            42,
        ]);

        $this->assertSame([$a, $b], $out);
    }

    public function testListenersApiReturnsUnwrappedCallables(): void
    {
        $events = new PluginEvents();
        $fn = static function (): string {
            return 'ok';
        };
        $events->on('unit.test', $fn);
        $list = $events->listeners('unit.test');
        $this->assertCount(1, $list);
        $this->assertSame($fn, $list[0]);
        $events->removeAllListeners();
        $this->assertSame([], $events->listeners('unit.test'));
    }
}
