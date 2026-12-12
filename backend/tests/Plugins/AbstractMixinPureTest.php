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
use App\Plugins\Mixins\AbstractMixin;
use App\Plugins\Mixins\MixinManager;

final class PureFixtureMixin extends AbstractMixin
{
    public static function getMixinIdentifier(): string
    {
        return 'PureFixtureMixin';
    }

    public static function getMixinVersion(): string
    {
        return '9.9.9';
    }

    /** Expose protected hook for assertions without App boot. */
    public function callOnInitialize(): void
    {
        $this->onInitialize();
    }
}

class AbstractMixinPureTest extends TestCase
{
    protected function tearDown(): void
    {
        (new ReflectionProperty(MixinManager::class, 'registeredMixins'))->setValue(null, []);
        (new ReflectionProperty(MixinManager::class, 'mixinInstances'))->setValue(null, []);
    }

    public function testIdentifierAndVersionAreStatic(): void
    {
        $this->assertSame('PureFixtureMixin', PureFixtureMixin::getMixinIdentifier());
        $this->assertSame('9.9.9', PureFixtureMixin::getMixinVersion());
        $this->assertTrue(is_a(PureFixtureMixin::class, AppMixin::class, true));
        $this->assertTrue(is_a(PureFixtureMixin::class, AbstractMixin::class, true));
    }

    public function testConfigAccessorsWithoutInitialize(): void
    {
        $mixin = new PureFixtureMixin();
        (new ReflectionProperty(AbstractMixin::class, 'pluginIdentifier'))->setValue($mixin, 'plugina');
        (new ReflectionProperty(AbstractMixin::class, 'config'))->setValue($mixin, [
            'level' => 3,
            'label' => 'x',
        ]);

        $this->assertSame('plugina', $mixin->getPluginIdentifier());
        $this->assertSame(['level' => 3, 'label' => 'x'], $mixin->getConfig());
        $this->assertSame(3, $mixin->getConfigValue('level'));
        $this->assertSame('fallback', $mixin->getConfigValue('missing', 'fallback'));
        $this->assertNull($mixin->getConfigValue('missing'));
        $mixin->callOnInitialize(); // default no-op
        $this->assertSame('plugina', $mixin->getPluginIdentifier());
    }

    public function testMixinManagerEmptyStateQueries(): void
    {
        $this->assertSame([], MixinManager::getRegisteredMixins());
        $this->assertFalse(MixinManager::pluginHasMixin('any', 'PureFixtureMixin'));
        $this->assertSame([], MixinManager::getMixinsForPlugin('any'));
    }

    public function testGetMixinsForPluginFiltersByPrefix(): void
    {
        $mixin = new PureFixtureMixin();
        (new ReflectionProperty(AbstractMixin::class, 'pluginIdentifier'))->setValue($mixin, 'alpha');
        (new ReflectionProperty(MixinManager::class, 'mixinInstances'))->setValue(null, [
            'alpha:PureFixtureMixin' => $mixin,
            'beta:PureFixtureMixin' => $mixin,
        ]);

        $forAlpha = MixinManager::getMixinsForPlugin('alpha');
        $this->assertArrayHasKey('PureFixtureMixin', $forAlpha);
        $this->assertSame($mixin, $forAlpha['PureFixtureMixin']);
        $this->assertTrue(MixinManager::pluginHasMixin('alpha', 'PureFixtureMixin'));
        $this->assertFalse(MixinManager::pluginHasMixin('alpha', 'Other'));
        $this->assertSame([], MixinManager::getMixinsForPlugin('gamma'));
    }
}
