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

namespace App\Tests\Services\Chatbot\Vds;

use ReflectionClass;
use PHPUnit\Framework\TestCase;
use App\Services\Chatbot\Tools\Vds\CreateVdsBackupTool;
use App\Services\Chatbot\Tools\Vds\DeleteVdsBackupTool;
use App\Services\Chatbot\Tools\Vds\RestoreVdsBackupTool;

/**
 * Pure confirm / required-field validation for VDS backup tools.
 */
class VdsBackupToolsValidateTest extends TestCase
{
    public function testCreateRequiresConfirm(): void
    {
        $tool = (new ReflectionClass(CreateVdsBackupTool::class))->newInstanceWithoutConstructor();
        $r = $tool->execute(['instance_id' => 1], ['uuid' => 'u'], []);
        $this->assertFalse($r['success']);
        $this->assertStringContainsString('confirm: true', $r['error']);
    }

    public function testCreateConfirmTrueStillNeedsInstanceId(): void
    {
        $tool = (new ReflectionClass(CreateVdsBackupTool::class))->newInstanceWithoutConstructor();
        $r = $tool->execute(['confirm' => true], ['uuid' => 'u'], []);
        $this->assertFalse($r['success']);
        $this->assertSame('Instance ID is required.', $r['error']);
    }

    public function testDeleteRequiresVolidAndStorage(): void
    {
        $tool = (new ReflectionClass(DeleteVdsBackupTool::class))->newInstanceWithoutConstructor();
        $r1 = $tool->execute([], ['uuid' => 'u'], []);
        $this->assertFalse($r1['success']);
        $this->assertStringContainsString('volid is required', $r1['error']);

        $r2 = $tool->execute(['volid' => 'local:backup/x'], ['uuid' => 'u'], []);
        $this->assertFalse($r2['success']);
        $this->assertStringContainsString('storage is required', $r2['error']);
    }

    public function testDeleteMissingInstanceAfterVolidStorage(): void
    {
        $tool = (new ReflectionClass(DeleteVdsBackupTool::class))->newInstanceWithoutConstructor();
        $r = $tool->execute([
            'volid' => 'local:backup/x',
            'storage' => 'local',
        ], ['uuid' => 'u'], []);
        $this->assertFalse($r['success']);
        $this->assertSame('Instance ID is required.', $r['error']);
    }

    public function testRestoreRequiresConfirm(): void
    {
        $tool = (new ReflectionClass(RestoreVdsBackupTool::class))->newInstanceWithoutConstructor();
        $r = $tool->execute([
            'volid' => 'v',
            'storage' => 's',
            'instance_id' => 1,
        ], ['uuid' => 'u'], []);
        $this->assertFalse($r['success']);
        $this->assertStringContainsString('confirm: true', $r['error']);
    }

    public function testRestoreConfirmThenRequiresVolid(): void
    {
        $tool = (new ReflectionClass(RestoreVdsBackupTool::class))->newInstanceWithoutConstructor();
        $r = $tool->execute(['confirm' => true], ['uuid' => 'u'], []);
        $this->assertFalse($r['success']);
        $this->assertStringContainsString('volid is required', $r['error']);
    }
}
