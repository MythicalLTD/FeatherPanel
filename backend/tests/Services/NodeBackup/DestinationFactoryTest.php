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

namespace App\Tests\Services\NodeBackup;

use PHPUnit\Framework\TestCase;
use App\Chat\NodeBackupDestination;
use App\Services\NodeBackup\DestinationFactory;

class DestinationFactoryTest extends TestCase
{
    public function testUnknownTypeThrowsInvalidArgumentException(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown destination type: ftp');

        DestinationFactory::fromRow([
            'type' => 'ftp',
            'credentials_encrypted' => '',
        ]);
    }

    public function testEmptyTypeThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown destination type: ');

        DestinationFactory::fromRow([
            'credentials_encrypted' => '',
        ]);
    }

    public function testSftpMatchArmReachedBeforeClientValidation(): void
    {
        try {
            DestinationFactory::fromRow([
                'type' => NodeBackupDestination::TYPE_SFTP,
                'credentials_encrypted' => '',
                'base_path' => '/backups',
            ]);
            $this->fail('Expected InvalidArgumentException for missing SFTP host/username');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('SFTP', $e->getMessage());
            $this->assertStringNotContainsString('Unknown destination type', $e->getMessage());
        }
    }

    public function testS3MatchArmReachedBeforeClientValidation(): void
    {
        try {
            DestinationFactory::fromRow([
                'type' => NodeBackupDestination::TYPE_S3,
                'credentials_encrypted' => '',
            ]);
            $this->fail('Expected InvalidArgumentException for missing S3 keys');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('S3', $e->getMessage());
            $this->assertStringNotContainsString('Unknown destination type', $e->getMessage());
        }
    }
}
