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

use PHPUnit\Framework\TestCase;
use App\Plugins\PluginGraphRuntime;

/**
 * Pure event-arg normalizers used by builder graphs on panel_event nodes.
 */
class PluginGraphRuntimeEventHelpersTest extends TestCase
{
    public function testEventPayloadPassesThroughNonArrays(): void
    {
        $this->assertSame('x', PluginGraphRuntime::eventPayload('x'));
        $this->assertNull(PluginGraphRuntime::eventPayload(null));
        $this->assertSame(42, PluginGraphRuntime::eventPayload(42));
    }

    public function testEventPayloadKeepsAssociativeMaps(): void
    {
        $in = ['server_uuid' => 'abc', 'action' => 'start'];
        $this->assertSame($in, PluginGraphRuntime::eventPayload($in));
    }

    public function testEventPayloadExpandsPositionalLists(): void
    {
        $out = PluginGraphRuntime::eventPayload(['user-1', 'srv-2', 'power']);
        $this->assertSame(['user-1', 'srv-2', 'power'], $out['args']);
        $this->assertSame('user-1', $out[0]);
        $this->assertSame('srv-2', $out[1]);
        $this->assertSame('power', $out[2]);
        $this->assertSame('user-1', $out['user_uuid']);
        $this->assertSame('srv-2', $out['server_uuid']);
        $this->assertSame('power', $out['action']);
    }

    public function testEventPayloadAcceptsNumericAction(): void
    {
        $out = PluginGraphRuntime::eventPayload(['u', 's', 7]);
        $this->assertSame(7, $out['action']);
    }

    public function testEventServerReadsNamedKeysThenPositional(): void
    {
        $this->assertNull(PluginGraphRuntime::eventServer('nope'));
        $this->assertNull(PluginGraphRuntime::eventServer([]));
        $this->assertSame('named', PluginGraphRuntime::eventServer(['server_uuid' => 'named']));
        $this->assertSame('short', PluginGraphRuntime::eventServer(['uuidShort' => 'short']));
        $this->assertSame('srv', PluginGraphRuntime::eventServer(['server' => 'srv']));
        $this->assertSame('uuid', PluginGraphRuntime::eventServer(['uuid' => 'uuid']));
        $this->assertSame('pos', PluginGraphRuntime::eventServer(['user', 'pos']));
        $this->assertNull(PluginGraphRuntime::eventServer(['only-user']));
    }
}
