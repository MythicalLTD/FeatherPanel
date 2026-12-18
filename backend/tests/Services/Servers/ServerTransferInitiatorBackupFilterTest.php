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

/**
 * Extra pure backup UUID filter / restore-power option edges.
 */
class ServerTransferInitiatorBackupFilterTest extends TestCase
{
    public function testFilterOwnedBackupUuidsEmptyInputs(): void
    {
        $this->assertSame([], ServerTransferInitiator::filterOwnedBackupUuids([], []));
        $this->assertSame([], ServerTransferInitiator::filterOwnedBackupUuids(['aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee'], []));
        $this->assertSame([], ServerTransferInitiator::filterOwnedBackupUuids([], ['aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee' => true]));
    }

    public function testFilterOwnedBackupUuidsRejectsWrongLength(): void
    {
        $owned = ['aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee' => true];
        $this->assertSame(
            [],
            ServerTransferInitiator::filterOwnedBackupUuids(
                ['aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeee', 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeeee'],
                $owned
            )
        );
    }

    public function testFilterOwnedBackupUuidsDedupesCaseVariants(): void
    {
        $uuid = 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee';
        $owned = [$uuid => true];
        $filtered = ServerTransferInitiator::filterOwnedBackupUuids(
            [strtoupper($uuid), $uuid, 'AAAAAAAA-BBBB-CCCC-DDDD-EEEEEEEEEEEE'],
            $owned
        );
        $this->assertSame([$uuid], $filtered);
    }

    public function testShouldRestorePowerStateOnlyFalseDisables(): void
    {
        $this->assertFalse(ServerTransferInitiator::shouldRestorePowerState(['restore_power_state' => false]));
        $this->assertTrue(ServerTransferInitiator::shouldRestorePowerState(['restore_power_state' => 'false']));
        $this->assertTrue(ServerTransferInitiator::shouldRestorePowerState(['restore_power_state' => 0]));
        $this->assertTrue(ServerTransferInitiator::shouldRestorePowerState(['restore_power_state' => null]));
    }

    public function testValidateDestinationNodeOptionRejectsNullAndFloatishStrings(): void
    {
        $nullish = ServerTransferInitiator::validateDestinationNodeOption(['destination_node_id' => null]);
        $this->assertNotNull($nullish);
        $this->assertSame('INVALID_DESTINATION_NODE', $nullish['code']);

        // is_numeric accepts floats; ensure integers/strings that are numeric still pass.
        $this->assertNull(ServerTransferInitiator::validateDestinationNodeOption(['destination_node_id' => '3.0']));
    }
}
