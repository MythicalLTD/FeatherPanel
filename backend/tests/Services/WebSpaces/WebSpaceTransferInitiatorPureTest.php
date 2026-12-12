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

namespace App\Tests\Services\WebSpaces;

use PHPUnit\Framework\TestCase;
use App\Services\WebSpaces\WebSpaceTransferInitiator;

/**
 * Pure validation / daemon payload builders for WebSpace transfers.
 */
class WebSpaceTransferInitiatorPureTest extends TestCase
{
    public function testValidateTransferStateSameNode(): void
    {
        $error = WebSpaceTransferInitiator::validateTransferState(
            ['web_node_id' => 4, 'status' => 'installed'],
            4
        );
        $this->assertNotNull($error);
        $this->assertSame('SAME_NODE', $error['code']);
        $this->assertSame(400, $error['http_status']);
    }

    public function testValidateTransferStateAlreadyTransferring(): void
    {
        $error = WebSpaceTransferInitiator::validateTransferState(
            ['web_node_id' => 1, 'status' => 'transferring'],
            2
        );
        $this->assertNotNull($error);
        $this->assertSame('ALREADY_TRANSFERRING', $error['code']);
    }

    public function testValidateTransferStateAllowsInstalledOnOtherNode(): void
    {
        $this->assertNull(WebSpaceTransferInitiator::validateTransferState(
            ['web_node_id' => 1, 'status' => 'installed'],
            2
        ));
    }

    public function testHasDestinationCredentials(): void
    {
        $this->assertTrue(WebSpaceTransferInitiator::hasDestinationCredentials('id', 'token'));
        $this->assertFalse(WebSpaceTransferInitiator::hasDestinationCredentials('', 'token'));
        $this->assertFalse(WebSpaceTransferInitiator::hasDestinationCredentials('id', ''));
        $this->assertFalse(WebSpaceTransferInitiator::hasDestinationCredentials('  ', '  '));
    }

    public function testBuildDaemonTransferPayload(): void
    {
        $payload = WebSpaceTransferInitiator::buildDaemonTransferPayload(
            'https://dest.example/',
            'tok-id',
            'secret',
            false,
            true
        );
        $this->assertSame([
            'url' => 'https://dest.example/api/transfers',
            'token' => 'tok-id.secret',
            'start_on_completion' => false,
            'include_backups' => true,
        ], $payload);
    }
}
