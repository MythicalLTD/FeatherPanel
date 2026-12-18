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

namespace App\Tests\Observability;

use PHPUnit\Framework\TestCase;
use App\Observability\StructuredLog;

/**
 * JSON log path helper (no emit / Loki).
 */
class StructuredLogFilePathPureTest extends TestCase
{
    public function testFilePathEndsWithJsonLogName(): void
    {
        $path = StructuredLog::filePath();
        $this->assertStringEndsWith('/' . StructuredLog::FILE_NAME, $path);
        $this->assertSame('featherpanel.json.log', StructuredLog::FILE_NAME);
        $this->assertStringContainsString('storage/logs', str_replace('\\', '/', $path));
    }
}
