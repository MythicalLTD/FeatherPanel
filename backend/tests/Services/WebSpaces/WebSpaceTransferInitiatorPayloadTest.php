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
 * Extra pure payload / credential edge cases for WebSpace transfers.
 */
class WebSpaceTransferInitiatorPayloadTest extends TestCase
{
    public function testBuildDaemonTransferPayloadDefaults(): void
    {
        $payload = WebSpaceTransferInitiator::buildDaemonTransferPayload(
            'https://quill.example.com',
            'id',
            'secret'
        );
        $this->assertSame('https://quill.example.com/api/transfers', $payload['url']);
        $this->assertSame('id.secret', $payload['token']);
        $this->assertTrue($payload['start_on_completion']);
        $this->assertFalse($payload['include_backups']);
    }

    public function testBuildDaemonTransferPayloadStripsTrailingSlashesOnce(): void
    {
        $payload = WebSpaceTransferInitiator::buildDaemonTransferPayload(
            'https://quill.example.com///',
            'a',
            'b'
        );
        // rtrim only removes trailing slashes from the base; path is appended once.
        $this->assertSame('https://quill.example.com/api/transfers', $payload['url']);
    }

    public function testValidateTransferStateMissingWebNodeIdTreatedAsZero(): void
    {
        $error = WebSpaceTransferInitiator::validateTransferState(['status' => 'installed'], 0);
        $this->assertNotNull($error);
        $this->assertSame('SAME_NODE', $error['code']);
    }

    public function testHasDestinationCredentialsTrimsEdges(): void
    {
        $this->assertTrue(WebSpaceTransferInitiator::hasDestinationCredentials(' id ', ' tok '));
        $this->assertFalse(WebSpaceTransferInitiator::hasDestinationCredentials("\n", 'tok'));
    }
}
