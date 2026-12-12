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
 * Every Events/*Event.php class is a registration map: static zero-arg methods
 * return stable string event ids used by PluginEvents::on / emit.
 */
class EventRegistrationMapsTest extends TestCase
{
    public function testEveryEventClassImplementsPluginEvent(): void
    {
        foreach ($this->eventClasses() as $class) {
            $this->assertTrue(
                is_a($class, PluginEvent::class, true),
                $class . ' must implement PluginEvent'
            );
        }
    }

    public function testEveryPublicStaticZeroArgMethodReturnsNonEmptyStringId(): void
    {
        $ids = [];
        foreach ($this->eventClasses() as $class) {
            $reflection = new ReflectionClass($class);
            foreach ($reflection->getMethods(ReflectionMethod::IS_PUBLIC | ReflectionMethod::IS_STATIC) as $method) {
                if ($method->getDeclaringClass()->getName() !== $class || $method->getNumberOfParameters() > 0) {
                    continue;
                }
                $id = $method->invoke(null);
                $this->assertIsString($id, $class . '::' . $method->getName());
                $this->assertNotSame('', $id, $class . '::' . $method->getName() . ' must not return empty');
                $this->assertMatchesRegularExpression(
                    '/^[a-z0-9:_.\-]+$/i',
                    $id,
                    $class . '::' . $method->getName() . ' returned unexpected id format: ' . $id
                );
                $ids[$class . '::' . $method->getName()] = $id;
            }
        }

        $this->assertGreaterThan(50, count($ids), 'Expected a substantial event registration map');
    }

    public function testEventIdsAreUniqueWithinEachClass(): void
    {
        foreach ($this->eventClasses() as $class) {
            $seen = [];
            $reflection = new ReflectionClass($class);
            foreach ($reflection->getMethods(ReflectionMethod::IS_PUBLIC | ReflectionMethod::IS_STATIC) as $method) {
                if ($method->getDeclaringClass()->getName() !== $class || $method->getNumberOfParameters() > 0) {
                    continue;
                }
                $id = $method->invoke(null);
                if (!is_string($id) || $id === '') {
                    continue;
                }
                $this->assertArrayNotHasKey(
                    $id,
                    $seen,
                    $class . ' declares ' . $id . ' twice (' . ($seen[$id] ?? '') . ' vs ' . $method->getName() . ')'
                );
                $seen[$id] = $method->getName();
            }
        }
    }

    public function testCrossClassDuplicatesOnlyComeFromLegacyAggregates(): void
    {
        // ServerEvent / UserEvent intentionally mirror specialized *Event maps.
        $allowedAggregates = [
            'App\\Plugins\\Events\\Events\\ServerEvent',
            'App\\Plugins\\Events\\Events\\UserEvent',
        ];
        $seen = [];
        $unexpected = [];
        foreach ($this->eventClasses() as $class) {
            $reflection = new ReflectionClass($class);
            foreach ($reflection->getMethods(ReflectionMethod::IS_PUBLIC | ReflectionMethod::IS_STATIC) as $method) {
                if ($method->getDeclaringClass()->getName() !== $class || $method->getNumberOfParameters() > 0) {
                    continue;
                }
                $id = $method->invoke(null);
                if (!is_string($id) || $id === '') {
                    continue;
                }
                $label = $class . '::' . $method->getName();
                if (!isset($seen[$id])) {
                    $seen[$id] = $label;

                    continue;
                }
                $previousClass = explode('::', $seen[$id], 2)[0];
                if (in_array($class, $allowedAggregates, true) || in_array($previousClass, $allowedAggregates, true)) {
                    continue;
                }
                $unexpected[] = $id . ' from ' . $seen[$id] . ' and ' . $label;
            }
        }
        $this->assertSame([], $unexpected, "Unexpected duplicate event ids:\n" . implode("\n", $unexpected));
    }

    /**
     * @return list<class-string>
     */
    private function eventClasses(): array
    {
        $dir = dirname(__DIR__, 2) . '/app/Plugins/Events/Events';
        $files = glob($dir . '/*Event.php') ?: [];
        $this->assertNotEmpty($files);

        $classes = [];
        foreach ($files as $file) {
            $class = 'App\\Plugins\\Events\\Events\\' . basename($file, '.php');
            $this->assertTrue(class_exists($class), $class);
            $classes[] = $class;
        }

        return $classes;
    }
}
