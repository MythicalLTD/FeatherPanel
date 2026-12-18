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
use App\Plugins\Builder\PluginBuilderConflictException;
use App\Plugins\Builder\PluginBuilderNotFoundException;

class PluginBuilderExceptionsTest extends TestCase
{
    public function testConflictIsRuntimeExceptionWithMessage(): void
    {
        $ex = new PluginBuilderConflictException('already exists');
        $this->assertInstanceOf(RuntimeException::class, $ex);
        $this->assertSame('already exists', $ex->getMessage());
    }

    public function testNotFoundIsRuntimeExceptionWithMessage(): void
    {
        $ex = new PluginBuilderNotFoundException('missing plugin');
        $this->assertInstanceOf(RuntimeException::class, $ex);
        $this->assertSame('missing plugin', $ex->getMessage());
    }

    public function testExceptionsAreDistinctTypes(): void
    {
        $this->assertFalse(is_a(PluginBuilderConflictException::class, PluginBuilderNotFoundException::class, true));
        $this->assertFalse(is_a(PluginBuilderNotFoundException::class, PluginBuilderConflictException::class, true));
    }
}
