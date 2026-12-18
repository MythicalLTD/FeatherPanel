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
use App\Plugins\Events\PluginEvent;

/**
 * Naming / id conventions beyond uniqueness covered by EventRegistrationMapsTest.
 */
class EventMethodNamingTest extends TestCase
{
    public function testPluginEventMarkerInterfaceExists(): void
    {
        $this->assertTrue(interface_exists(PluginEvent::class));
        $this->assertCount(0, (new ReflectionClass(PluginEvent::class))->getMethods());
    }

    public function testRegistrationMethodsUseOnPrefixAndStableIds(): void
    {
        $violations = [];
        $featherpanelCount = 0;
        foreach ($this->eventClasses() as $class) {
            $reflection = new ReflectionClass($class);
            foreach ($reflection->getMethods(ReflectionMethod::IS_PUBLIC | ReflectionMethod::IS_STATIC) as $method) {
                if ($method->getDeclaringClass()->getName() !== $class || $method->getNumberOfParameters() > 0) {
                    continue;
                }
                $name = $method->getName();
                if (!str_starts_with($name, 'on')) {
                    $violations[] = "{$class}::{$name} should start with on";
                }
                $id = $method->invoke(null);
                if (!is_string($id) || $id === '' || !preg_match('/^[a-z0-9:_.\-]+$/i', $id)) {
                    $violations[] = "{$class}::{$name} returned bad id: " . var_export($id, true);
                } elseif (str_starts_with($id, 'featherpanel:')) {
                    ++$featherpanelCount;
                }
            }
        }

        $this->assertSame([], $violations, implode("\n", $violations));
        $this->assertGreaterThan(50, $featherpanelCount, 'Most event ids should use the featherpanel: namespace');
    }

    public function testEveryEventFileMapsToLoadableClass(): void
    {
        $dir = dirname(__DIR__, 2) . '/app/Plugins/Events/Events';
        $files = glob($dir . '/*Event.php') ?: [];
        $this->assertGreaterThan(40, count($files));
        foreach ($files as $file) {
            $class = 'App\\Plugins\\Events\\Events\\' . basename($file, '.php');
            $this->assertTrue(class_exists($class), $class);
            $this->assertTrue(is_a($class, PluginEvent::class, true), $class);
        }
    }

    /**
     * @return list<class-string>
     */
    private function eventClasses(): array
    {
        $dir = dirname(__DIR__, 2) . '/app/Plugins/Events/Events';
        $classes = [];
        foreach (glob($dir . '/*Event.php') ?: [] as $file) {
            $classes[] = 'App\\Plugins\\Events\\Events\\' . basename($file, '.php');
        }

        return $classes;
    }
}
