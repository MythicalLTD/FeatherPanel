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

namespace App\Tests\Services\UserDataExport;

use PHPUnit\Framework\TestCase;
use App\Services\UserDataExport\UserDataExportService;

/**
 * A subuser's data export must not contain resources owned by someone else.
 */
class UserDataExportOwnershipTest extends TestCase
{
    private const SCHEMA = [
        'featherpanel_servers' => ['id', 'owner_id', 'spell_id', 'name'],
        'featherpanel_server_subusers' => ['id', 'user_id', 'server_id', 'permissions'],
        'featherpanel_server_backups' => ['id', 'server_id', 'name'],
        'featherpanel_server_schedules' => ['id', 'server_id', 'name'],
        'featherpanel_server_databases' => ['id', 'server_id', 'database_host_id'],
        'featherpanel_vm_instances' => ['id', 'user_uuid'],
        'featherpanel_vm_subusers' => ['id', 'user_id', 'vm_instance_id'],
        'featherpanel_webspaces' => ['id', 'owner_id'],
        'featherpanel_webspace_subusers' => ['id', 'user_id', 'webspace_id'],
    ];

    private UserDataExportService $service;
    private \PDO $pdo;

    protected function setUp(): void
    {
        parent::setUp();
        if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) {
            $this->markTestSkipped('pdo_sqlite is not available');
        }

        $this->service = new UserDataExportService();
        $this->pdo = new \PDO('sqlite::memory:', null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        foreach (self::SCHEMA as $table => $columns) {
            // PDO binds parameters as strings, so ID columns need integer affinity to match.
            $definitions = array_map(
                static fn (string $column): string => '`' . $column . '` ' . (str_ends_with($column, 'id') && $column !== 'user_uuid' ? 'INTEGER' : 'TEXT'),
                $columns
            );
            $this->pdo->exec('CREATE TABLE `' . $table . '` (' . implode(', ', $definitions) . ')');
        }

        // SHOW TABLES / DESCRIBE are MySQL-only, so prime the schema caches.
        (new \ReflectionProperty(UserDataExportService::class, 'tableCache'))->setValue($this->service, array_keys(self::SCHEMA));
        (new \ReflectionProperty(UserDataExportService::class, 'columnCache'))->setValue($this->service, self::SCHEMA);

        // User 1 owns the 42-series resources, user 2 owns the 99-series and is a subuser on the 42-series.
        $this->pdo->exec("INSERT INTO featherpanel_servers VALUES (42, 1, 7, 'victim'), (99, 2, 8, 'own')");
        $this->pdo->exec("INSERT INTO featherpanel_server_backups VALUES (420, 42, 'victim'), (990, 99, 'own')");
        $this->pdo->exec("INSERT INTO featherpanel_server_schedules VALUES (421, 42, 'victim'), (991, 99, 'own')");
        $this->pdo->exec('INSERT INTO featherpanel_server_databases VALUES (422, 42, 5), (992, 99, 6)');
        $this->pdo->exec("INSERT INTO featherpanel_vm_instances VALUES (42, 'uuid-1'), (99, 'uuid-2')");
        $this->pdo->exec('INSERT INTO featherpanel_vm_subusers VALUES (1, 2, 42)');
        $this->pdo->exec('INSERT INTO featherpanel_webspaces VALUES (42, 1), (99, 2)');
        $this->pdo->exec('INSERT INTO featherpanel_webspace_subusers VALUES (1, 2, 42)');
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('subuserPermissions')]
    public function testSubuserExportContainsOnlyOwnedResources(string $permissions): void
    {
        $this->pdo->prepare('INSERT INTO featherpanel_server_subusers VALUES (1, 2, 42, ?)')->execute([$permissions]);

        $context = $this->invoke('buildContext', $this->pdo, ['id' => 2, 'uuid' => 'uuid-2'], 1);

        $this->assertSame([99], $context['server_ids']);
        $this->assertSame([99], $context['database_dump_server_ids']);
        $this->assertSame([99], $context['vm_instance_ids']);
        $this->assertSame([99], $context['webspace_ids']);
        $this->assertSame([991], $context['schedule_ids']);
        $this->assertSame([6], $context['database_host_ids']);
        $this->assertSame([8], $context['spell_ids']);

        $tables = $this->invoke('collectTableData', $this->pdo, $context);
        $this->assertSame([99], $this->ids($tables['featherpanel_servers']));
        $this->assertSame([990], $this->ids($tables['featherpanel_server_backups']));
        $this->assertSame([99], $this->ids($tables['featherpanel_vm_instances']));
        $this->assertSame([99], $this->ids($tables['featherpanel_webspaces']));

        // The requester's own membership row is their data and stays in the export.
        $this->assertSame([1], $this->ids($tables['featherpanel_server_subusers']));
    }

    public static function subuserPermissions(): array
    {
        return [
            'console only' => ['["control.console"]'],
            'database password' => ['["database.view_password"]'],
            'all permissions' => ['["*"]'],
        ];
    }

    private function ids(array $rows): array
    {
        return array_map('intval', array_column($rows, 'id'));
    }

    private function invoke(string $method, mixed ...$args): mixed
    {
        return (new \ReflectionMethod(UserDataExportService::class, $method))->invoke($this->service, ...$args);
    }
}
