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

namespace App\Tests;

use PHPUnit\Framework\TestCase;
use App\Controllers\Admin\PluginsController;

/**
 * Plugin actions are logged as plain sentences, not as raw JSON.
 */
class PluginActivityContextTest extends TestCase
{
    public function testEachPluginActionReadsAsASentence(): void
    {
        self::assertSame('Enabled plugin bedrockversionchanger', $this->describe('bedrockversionchanger', 'plugin_enabled'));
        self::assertSame('Disabled plugin bedrockversionchanger', $this->describe('bedrockversionchanger', 'plugin_disabled'));
        self::assertSame('Retried plugin bedrockversionchanger', $this->describe('bedrockversionchanger', 'plugin_retry'));
        self::assertSame('Ran migrations for plugin demo', $this->describe('demo', 'plugin_migrations_run'));
        self::assertSame('Ran migrations for plugin demo (3 executed, 1 failed)', $this->describe('demo', 'plugin_migrations_run', ['executed' => 3, 'failed' => 1]));
        self::assertSame('Ran migrations for plugin demo (0 executed, 0 failed)', $this->describe('demo', 'plugin_migrations_run', ['executed' => 0, 'failed' => 0]));
    }

    public function testUnknownActionsGetAReadableFallback(): void
    {
        self::assertSame('Reloaded plugin demo', $this->describe('demo', 'plugin_reloaded'));
        self::assertSame('Changed plugin demo', $this->describe('demo', ''));
    }

    public function testNoActionLooksLikeJson(): void
    {
        foreach (['plugin_enabled', 'plugin_disabled', 'plugin_retry', 'plugin_migrations_run', 'other'] as $action) {
            $text = $this->describe('demo', $action, ['executed' => 1, 'failed' => 0]);
            self::assertStringNotContainsString('{', $text);
            self::assertStringNotContainsString('"', $text);
        }
    }

    /**
     * @param array<string, mixed> $context
     */
    private function describe(string $identifier, string $action, array $context = []): string
    {
        $method = new \ReflectionMethod(PluginsController::class, 'describePluginActivity');

        return (string) $method->invoke(new PluginsController(), $identifier, $action, $context);
    }
}
