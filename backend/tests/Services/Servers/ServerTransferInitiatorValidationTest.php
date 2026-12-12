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

namespace App\Tests\Services\Servers;

use PHPUnit\Framework\TestCase;
use App\Services\Servers\ServerTransferInitiator;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Pure validation / option helpers for server transfers (no Wings/DB).
 */
class ServerTransferInitiatorValidationTest extends TestCase
{
    public function testValidateDestinationNodeOptionRejectsMissingAndNonNumeric(): void
    {
        $missing = ServerTransferInitiator::validateDestinationNodeOption([]);
        $this->assertNotNull($missing);
        $this->assertSame('INVALID_DESTINATION_NODE', $missing['code']);

        $bad = ServerTransferInitiator::validateDestinationNodeOption(['destination_node_id' => 'abc']);
        $this->assertNotNull($bad);
        $this->assertSame(400, $bad['http_status']);

        $this->assertNull(ServerTransferInitiator::validateDestinationNodeOption(['destination_node_id' => 7]));
        $this->assertNull(ServerTransferInitiator::validateDestinationNodeOption(['destination_node_id' => '12']));
    }

    public function testValidateServerTransferStateSameNode(): void
    {
        $error = ServerTransferInitiator::validateServerTransferState(['node_id' => 3, 'status' => 'installed'], 3);
        $this->assertNotNull($error);
        $this->assertSame('SAME_SOURCE_DESTINATION', $error['code']);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function blockedStatusCases(): iterable
    {
        yield 'transferring' => ['transferring', 'ALREADY_TRANSFERRING'];
        yield 'installing' => ['installing', 'SERVER_NOT_TRANSFERABLE'];
        yield 'restoring' => ['restoring', 'SERVER_NOT_TRANSFERABLE'];
    }

    #[DataProvider('blockedStatusCases')]
    public function testValidateServerTransferStateBlockedStatuses(string $status, string $code): void
    {
        $error = ServerTransferInitiator::validateServerTransferState(
            ['node_id' => 1, 'status' => $status],
            2
        );
        $this->assertNotNull($error);
        $this->assertSame($code, $error['code']);
    }

    public function testValidateServerTransferStateAllowsInstalled(): void
    {
        $this->assertNull(ServerTransferInitiator::validateServerTransferState(
            ['node_id' => 1, 'status' => 'installed'],
            2
        ));
    }

    public function testShouldRestorePowerStateDefaultsTrue(): void
    {
        $this->assertTrue(ServerTransferInitiator::shouldRestorePowerState([]));
        $this->assertTrue(ServerTransferInitiator::shouldRestorePowerState(['restore_power_state' => true]));
        $this->assertTrue(ServerTransferInitiator::shouldRestorePowerState(['restore_power_state' => 1]));
        $this->assertFalse(ServerTransferInitiator::shouldRestorePowerState(['restore_power_state' => false]));
    }

    public function testFilterOwnedBackupUuids(): void
    {
        $owned = [
            'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee' => true,
            '11111111-2222-3333-4444-555555555555' => true,
        ];
        $filtered = ServerTransferInitiator::filterOwnedBackupUuids(
            [
                'AAAAAAAA-BBBB-CCCC-DDDD-EEEEEEEEEEEE',
                'not-a-uuid',
                123,
                '99999999-9999-9999-9999-999999999999',
                '11111111-2222-3333-4444-555555555555',
                'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee',
            ],
            $owned
        );
        $this->assertSame(
            [
                'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee',
                '11111111-2222-3333-4444-555555555555',
            ],
            $filtered
        );
    }
}
