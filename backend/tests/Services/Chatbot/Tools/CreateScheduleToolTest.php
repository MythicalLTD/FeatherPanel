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

namespace App\Tests\Services\Chatbot\Tools;

use PHPUnit\Framework\TestCase;
use App\Services\Chatbot\Tools\CreateScheduleTool;

/**
 * Pure schema/definition coverage for CreateScheduleTool (no Wings/DB execute).
 */
final class CreateScheduleToolTest extends TestCase
{
    public function testDescriptionIsNonEmpty(): void
    {
        $tool = (new \ReflectionClass(CreateScheduleTool::class))->newInstanceWithoutConstructor();
        $desc = $tool->getDescription();
        $this->assertNotSame('', trim($desc));
        $this->assertStringContainsStringIgnoringCase('schedule', $desc);
    }

    public function testParametersKeys(): void
    {
        $tool = (new \ReflectionClass(CreateScheduleTool::class))->newInstanceWithoutConstructor();
        $params = $tool->getParameters();
        $this->assertSame(['server_uuid', 'server_name', 'name', 'cron_day_of_week', 'cron_month', 'cron_day_of_month', 'cron_hour', 'cron_minute', 'is_active', 'only_when_online', 'command', 'tasks'], array_keys($params));
        foreach ($params as $key => $description) {
            $this->assertIsString($key);
            $this->assertNotSame('', trim($description));
        }
    }
}
