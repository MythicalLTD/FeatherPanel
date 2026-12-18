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
use App\Services\Chatbot\Tools\CopyFilesTool;
use App\Services\Chatbot\Tools\DeleteTaskTool;
use App\Services\Chatbot\Tools\RenameFileTool;
use App\Services\Chatbot\Tools\UpdateTaskTool;
use PHPUnit\Framework\Attributes\DataProvider;
use App\Services\Chatbot\Tools\AutoAllocateTool;
use App\Services\Chatbot\Tools\DeleteBackupTool;
use App\Services\Chatbot\Tools\GetSubdomainsTool;
use App\Services\Chatbot\Tools\DeleteDatabaseTool;
use App\Services\Chatbot\Tools\DeleteScheduleTool;
use App\Services\Chatbot\Tools\UpdateDatabaseTool;
use App\Services\Chatbot\Tools\UpdateScheduleTool;
use App\Services\Chatbot\Tools\CreateDirectoryTool;
use App\Services\Chatbot\Tools\CreateSubdomainTool;
use App\Services\Chatbot\Tools\DeleteSubdomainTool;
use App\Services\Chatbot\Tools\DeleteAllocationTool;
use App\Services\Chatbot\Tools\GetScheduleTasksTool;
use App\Services\Chatbot\Tools\GetServerBackupsTool;
use App\Services\Chatbot\Tools\GetServerDetailsTool;
use App\Services\Chatbot\Tools\GetServerImportsTool;
use App\Services\Chatbot\Tools\GetServerProxiesTool;
use App\Services\Chatbot\Tools\GetServerStartupTool;
use App\Services\Chatbot\Tools\DecompressArchiveTool;
use App\Services\Chatbot\Tools\GetServerSubusersTool;
use App\Services\Chatbot\Tools\GetServerSchedulesTool;
use App\Services\Chatbot\Tools\GetServerActivitiesTool;
use App\Services\Chatbot\Tools\GetServerAllocationsTool;
use App\Services\Chatbot\Tools\SetPrimaryAllocationTool;
use App\Services\Chatbot\Tools\GetDatabaseCredentialsTool;
use App\Services\Chatbot\Tools\GetServerFirewallRulesTool;

/**
 * Pure getDescription/getParameters for remaining server Tool classes.
 */
final class ServerToolsSchemaCatalogTest extends TestCase
{
    /**
     * @return array<string, array{0: class-string, 1: list<string>, 2: string}>
     */
    public static function tools(): array
    {
        return [
            'GetServerDetailsTool' => [GetServerDetailsTool::class,  [
                0 => 'server_uuid',
                1 => 'server_name',
            ], 'detail'],
            'DeleteBackupTool' => [DeleteBackupTool::class,  [
                0 => 'server_uuid',
                1 => 'server_name',
                2 => 'backup_uuid',
                3 => 'backup_name',
            ], 'Delete'],
            'DeleteDatabaseTool' => [DeleteDatabaseTool::class,  [
                0 => 'server_uuid',
                1 => 'server_name',
                2 => 'database_id',
                3 => 'database_name',
            ], 'Delete'],
            'UpdateDatabaseTool' => [UpdateDatabaseTool::class,  [
                0 => 'server_uuid',
                1 => 'server_name',
                2 => 'database_id',
                3 => 'database_name',
                4 => 'remote',
                5 => 'max_connections',
            ], 'Update'],
            'UpdateScheduleTool' => [UpdateScheduleTool::class,  [
                0 => 'server_uuid',
                1 => 'server_name',
                2 => 'schedule_id',
                3 => 'schedule_name',
                4 => 'name',
                5 => 'cron_day_of_week',
                6 => 'cron_month',
                7 => 'cron_day_of_month',
                8 => 'cron_hour',
                9 => 'cron_minute',
                10 => 'is_active',
                11 => 'only_when_online',
            ], 'schedule'],
            'DeleteScheduleTool' => [DeleteScheduleTool::class,  [
                0 => 'server_uuid',
                1 => 'server_name',
                2 => 'schedule_id',
                3 => 'schedule_name',
            ], 'Delete'],
            'DecompressArchiveTool' => [DecompressArchiveTool::class,  [
                0 => 'server_uuid',
                1 => 'server_name',
                2 => 'file',
                3 => 'root',
            ], 'Decompress'],
            'CopyFilesTool' => [CopyFilesTool::class,  [
                0 => 'server_uuid',
                1 => 'server_name',
                2 => 'files',
                3 => 'location',
            ], 'Copy'],
            'RenameFileTool' => [RenameFileTool::class,  [
                0 => 'server_uuid',
                1 => 'server_name',
                2 => 'files',
                3 => 'root',
            ], 'Rename'],
            'CreateDirectoryTool' => [CreateDirectoryTool::class,  [
                0 => 'server_uuid',
                1 => 'server_name',
                2 => 'name',
                3 => 'path',
            ], 'director'],
            'GetServerBackupsTool' => [GetServerBackupsTool::class,  [
                0 => 'server_uuid',
                1 => 'server_name',
                2 => 'limit',
            ], 'backup'],
            'GetServerSchedulesTool' => [GetServerSchedulesTool::class,  [
                0 => 'server_uuid',
                1 => 'server_name',
                2 => 'active_only',
            ], 'schedule'],
            'GetServerAllocationsTool' => [GetServerAllocationsTool::class,  [
                0 => 'server_uuid',
                1 => 'server_name',
            ], 'allocation'],
            'GetServerActivitiesTool' => [GetServerActivitiesTool::class,  [
                0 => 'server_uuid',
                1 => 'server_name',
                2 => 'hours_ago',
                3 => 'limit',
            ], 'activit'],
            'GetServerSubusersTool' => [GetServerSubusersTool::class,  [
                0 => 'server_uuid',
                1 => 'server_name',
            ], 'subuser'],
            'GetServerStartupTool' => [GetServerStartupTool::class,  [
                0 => 'server_uuid',
                1 => 'server_name',
            ], 'startup'],
            'GetServerFirewallRulesTool' => [GetServerFirewallRulesTool::class,  [
                0 => 'server_uuid',
                1 => 'server_name',
            ], 'firewall'],
            'GetServerProxiesTool' => [GetServerProxiesTool::class,  [
                0 => 'server_uuid',
                1 => 'server_name',
            ], 'prox'],
            'GetServerImportsTool' => [GetServerImportsTool::class,  [
                0 => 'server_uuid',
                1 => 'server_name',
            ], 'import'],
            'GetDatabaseCredentialsTool' => [GetDatabaseCredentialsTool::class,  [
                0 => 'server_uuid',
                1 => 'server_name',
            ], 'credential'],
            'AutoAllocateTool' => [AutoAllocateTool::class,  [
                0 => 'server_uuid',
                1 => 'server_name',
            ], 'allocat'],
            'DeleteAllocationTool' => [DeleteAllocationTool::class,  [
                0 => 'server_uuid',
                1 => 'server_name',
                2 => 'allocation_id',
            ], 'allocation'],
            'SetPrimaryAllocationTool' => [SetPrimaryAllocationTool::class,  [
                0 => 'server_uuid',
                1 => 'server_name',
                2 => 'allocation_id',
            ], 'primary'],
            'CreateSubdomainTool' => [CreateSubdomainTool::class,  [
                0 => 'server_uuid',
                1 => 'server_name',
                2 => 'domain_uuid',
                3 => 'subdomain',
            ], 'subdomain'],
            'DeleteSubdomainTool' => [DeleteSubdomainTool::class,  [
                0 => 'server_uuid',
                1 => 'server_name',
                2 => 'subdomain_uuid',
                3 => 'subdomain_name',
            ], 'subdomain'],
            'GetSubdomainsTool' => [GetSubdomainsTool::class,  [
                0 => 'server_uuid',
                1 => 'server_name',
            ], 'subdomain'],
            'UpdateTaskTool' => [UpdateTaskTool::class,  [
                0 => 'server_uuid',
                1 => 'server_name',
                2 => 'schedule_id',
                3 => 'schedule_name',
                4 => 'task_id',
                5 => 'action',
                6 => 'payload',
                7 => 'time_offset',
                8 => 'continue_on_failure',
            ], 'task'],
            'DeleteTaskTool' => [DeleteTaskTool::class,  [
                0 => 'server_uuid',
                1 => 'server_name',
                2 => 'schedule_id',
                3 => 'schedule_name',
                4 => 'task_id',
            ], 'task'],
            'GetScheduleTasksTool' => [GetScheduleTasksTool::class,  [
                0 => 'server_uuid',
                1 => 'server_name',
                2 => 'schedule_id',
                3 => 'schedule_name',
            ], 'task'],
        ];
    }

    /**
     * @param class-string $fqcn
     * @param list<string> $keys
     */
    #[DataProvider('tools')]
    public function testSchema(string $fqcn, array $keys, string $needle): void
    {
        $tool = (new \ReflectionClass($fqcn))->newInstanceWithoutConstructor();
        $desc = $tool->getDescription();
        $this->assertNotSame('', trim($desc));
        $this->assertStringContainsStringIgnoringCase($needle, $desc);
        $params = $tool->getParameters();
        $this->assertSame($keys, array_keys($params));
        foreach ($params as $description) {
            $this->assertNotSame('', trim($description));
        }
    }
}
