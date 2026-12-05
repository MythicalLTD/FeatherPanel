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

namespace Tests\Runtime;

use App\Chat\Server;
use App\Chat\Database;
use PHPUnit\Framework\TestCase;

final class AdminServerStatusFilterTest extends TestCase
{
    private \ReflectionProperty $connection;
    private ?\PDO $previousConnection = null;

    protected function setUp(): void
    {
        $database = new \PDO('sqlite::memory:');
        $database->exec('CREATE TABLE featherpanel_nodes (id INTEGER PRIMARY KEY, location_id INTEGER)');
        $database->exec('INSERT INTO featherpanel_nodes VALUES (1, 5), (2, 6)');
        $database->exec('CREATE TABLE featherpanel_servers (
            id INTEGER PRIMARY KEY, name TEXT, description TEXT, node_id INTEGER, status TEXT, suspended INTEGER
        )');
        $database->exec("INSERT INTO featherpanel_servers VALUES
            (1, 'Match running', '', 1, 'running', 0),
            (2, 'Match stopped', '', 1, 'stopped', 0),
            (3, 'Flagged suspended', 'Match by description', 1, 'running', 1),
            (4, 'Match legacy suspension', '', 1, 'suspended', 0),
            (5, 'Match crashed', '', 1, 'crashed', 0),
            (6, 'Excluded by search', '', 1, 'running', 0),
            (7, 'Match elsewhere', '', 2, 'running', 0),
            (8, 'Match unknown', '', 1, NULL, 0),
            (9, 'Match offline', '', 1, 'offline', 0),
            (10, 'Match errored', '', 1, 'error', 0),
            (11, 'Match installing', '', 1, 'installing', 0),
            (12, 'Match suspended error', '', 1, 'error', 1)");

        $this->connection = new \ReflectionProperty(Database::class, 'sharedPdo');
        $this->previousConnection = $this->connection->getValue();
        $this->connection->setValue(null, $database);
    }

    protected function tearDown(): void
    {
        $this->connection->setValue(null, $this->previousConnection);
    }

    public function testCountsMatchRowsBeforePaginationAndRespectSearchAndLocation(): void
    {
        $expected = [
            'all' => [1, 2, 3, 4, 5, 8, 9, 10, 11, 12],
            'online' => [1],
            'offline' => [2, 9],
            'suspended' => [3, 4, 12],
            'needs_reconciliation' => [5, 10],
            'active' => [1, 2, 5, 8, 9, 10, 11],
        ];
        $counts = Server::getStatusCounts(search: 'Match', locationId: 5);
        self::assertSame(array_map('count', $expected), $counts);

        foreach ($expected as $filter => $ids) {
            $rows = Server::searchServers(search: 'Match', locationId: 5, statusFilter: $filter);
            self::assertSame($ids, array_map('intval', array_column($rows, 'id')), $filter);
        }

        $secondPage = Server::searchServers(page: 2, limit: 1, search: 'Match', locationId: 5, statusFilter: 'offline');
        self::assertSame([9], array_map('intval', array_column($secondPage, 'id')));
    }

    public function testCountsReturnZerosForNoMatches(): void
    {
        self::assertSame(
            array_fill_keys(Server::statusFilters(), 0),
            Server::getStatusCounts(search: 'no matches'),
        );
    }

    public function testExistingExactStatusCallsRemainCompatible(): void
    {
        $rows = Server::searchServers(status: 'running');
        self::assertSame([1, 3, 6, 7], array_map('intval', array_column($rows, 'id')));
        self::assertSame(4, Server::getCount(status: 'running'));
    }
}
