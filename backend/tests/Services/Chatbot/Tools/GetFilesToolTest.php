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
use App\Services\Chatbot\Tools\GetFilesTool;

/**
 * Pure schema/definition coverage for GetFilesTool (no Wings/DB execute).
 */
final class GetFilesToolTest extends TestCase
{
    public function testDescriptionIsNonEmpty(): void
    {
        $tool = (new \ReflectionClass(GetFilesTool::class))->newInstanceWithoutConstructor();
        $desc = $tool->getDescription();
        $this->assertNotSame('', trim($desc));
        $this->assertStringContainsStringIgnoringCase('List', $desc);
    }

    public function testParametersKeys(): void
    {
        $tool = (new \ReflectionClass(GetFilesTool::class))->newInstanceWithoutConstructor();
        $params = $tool->getParameters();
        $this->assertSame(['server_uuid', 'server_name', 'path'], array_keys($params));
        foreach ($params as $key => $description) {
            $this->assertIsString($key);
            $this->assertNotSame('', trim($description));
        }
    }
}
