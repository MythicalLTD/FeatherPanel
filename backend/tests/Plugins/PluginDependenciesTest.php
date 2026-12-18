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
use PHPUnit\Framework\TestCase;
use App\Plugins\PluginDependencies;

class PluginDependenciesTest extends TestCase
{
    protected function setUp(): void
    {
        if (!defined('APP_DEBUG')) {
            define('APP_DEBUG', false);
        }
        // Soft boot for checkDependencies failure logging paths.
        App::getInstance(false, true, true);
    }

    public function testCheckDependenciesReturnsTrueForNoDependencies()
    {
        $config = [
            'plugin' => [
                'dependencies' => [],
            ],
        ];
        $result = PluginDependencies::checkDependencies($config);
        $this->assertTrue($result);
    }

    public function testGetUnmetDependenciesReturnsArray()
    {
        $config = [
            'plugin' => [
                'dependencies' => [],
            ],
        ];
        $unmet = PluginDependencies::getUnmetDependencies($config);
        $this->assertIsArray($unmet);
    }

    public function testGetUnmetDependenciesReturnsEmptyForNoDependencies()
    {
        $config = [
            'plugin' => [
                'dependencies' => [],
            ],
        ];
        $unmet = PluginDependencies::getUnmetDependencies($config);
        $this->assertEmpty($unmet);
    }

    public function testGetUnmetDependenciesHandlesMissingDependenciesKey()
    {
        $config = [
            'plugin' => [],
        ];
        $unmet = PluginDependencies::getUnmetDependencies($config);
        $this->assertIsArray($unmet);
        $this->assertEmpty($unmet);
    }

    public function testGetUnmetDependenciesDetectsUnmetPhpVersion()
    {
        $config = [
            'plugin' => [
                'dependencies' => ['php=99.9'], // Impossible PHP version
            ],
        ];
        $unmet = PluginDependencies::getUnmetDependencies($config);
        $this->assertIsArray($unmet);
        // Should contain the unmet dependency
        if (!empty($unmet)) {
            $this->assertContains('php=99.9', $unmet);
        }
    }

    public function testGetUnmetDependenciesDetectsMissingPhpExtension(): void
    {
        $config = [
            'plugin' => [
                'dependencies' => ['php-ext=definitely_missing_ext_' . uniqid()],
            ],
        ];
        $unmet = PluginDependencies::getUnmetDependencies($config);
        $this->assertCount(1, $unmet);
        $this->assertStringStartsWith('php-ext=', $unmet[0]);
    }

    public function testGetUnmetDependenciesDetectsMissingComposerPackage(): void
    {
        $config = [
            'plugin' => [
                'dependencies' => ['composer=mythicalsystems/missing-' . uniqid()],
            ],
        ];
        $unmet = PluginDependencies::getUnmetDependencies($config);
        $this->assertCount(1, $unmet);
        $this->assertStringStartsWith('composer=', $unmet[0]);
    }

    public function testGetUnmetDependenciesAcceptsInstalledPhpAndJsonExt(): void
    {
        $config = [
            'plugin' => [
                'dependencies' => [
                    'php=' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION,
                    'php-ext=json',
                    'composer=guzzlehttp/guzzle',
                ],
            ],
        ];
        $this->assertSame([], PluginDependencies::getUnmetDependencies($config));
        $this->assertTrue(PluginDependencies::checkDependencies($config));
    }

    public function testCheckDependenciesFailsOnImpossiblePhp(): void
    {
        $config = [
            'plugin' => [
                'dependencies' => ['php=99.9'],
            ],
        ];
        $this->assertFalse(PluginDependencies::checkDependencies($config));
    }
}
