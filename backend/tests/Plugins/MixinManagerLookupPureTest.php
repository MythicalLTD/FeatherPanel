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
use App\Plugins\Mixins\AppMixin;
use App\Plugins\Mixins\MixinManager;

/**
 * Pure lookup helpers that only read static state (no register / App boot).
 */
class MixinManagerLookupPureTest extends TestCase
{
    protected function tearDown(): void
    {
        (new ReflectionProperty(MixinManager::class, 'registeredMixins'))->setValue(null, []);
        (new ReflectionProperty(MixinManager::class, 'mixinInstances'))->setValue(null, []);
    }

    public function testGetRegisteredMixinsReflectsInjectedRegistry(): void
    {
        (new ReflectionProperty(MixinManager::class, 'registeredMixins'))->setValue(null, [
            'alpha' => 'Fake\\Alpha',
            'beta' => 'Fake\\Beta',
        ]);
        $this->assertSame(['alpha', 'beta'], MixinManager::getRegisteredMixins());
    }

    public function testPluginHasMixinAndGetMixinsForPluginUseInstanceKeys(): void
    {
        $a = $this->stubMixin('a');
        $b = $this->stubMixin('b');
        $other = $this->stubMixin('other');

        (new ReflectionProperty(MixinManager::class, 'mixinInstances'))->setValue(null, [
            'plug:a' => $a,
            'plug:b' => $b,
            'otherplug:other' => $other,
        ]);

        $this->assertTrue(MixinManager::pluginHasMixin('plug', 'a'));
        $this->assertFalse(MixinManager::pluginHasMixin('plug', 'missing'));
        $this->assertFalse(MixinManager::pluginHasMixin('otherplug', 'a'));

        $forPlug = MixinManager::getMixinsForPlugin('plug');
        $this->assertSame(['a', 'b'], array_keys($forPlug));
        $this->assertSame($a, $forPlug['a']);
        $this->assertSame($b, $forPlug['b']);
        $this->assertSame(['other'], array_keys(MixinManager::getMixinsForPlugin('otherplug')));
        $this->assertSame([], MixinManager::getMixinsForPlugin('nobody'));
    }

    private function stubMixin(string $id): AppMixin
    {
        return new class ($id) implements AppMixin {
            public function __construct(private string $id)
            {
            }

            public function initialize(string $pluginIdentifier, array $config = []): void
            {
            }

            public static function getMixinIdentifier(): string
            {
                return 'stub';
            }

            public static function getMixinVersion(): string
            {
                return '0.0.1';
            }
        };
    }
}
