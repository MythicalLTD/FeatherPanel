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

use ReflectionClass;
use PHPUnit\Framework\TestCase;
use App\Services\NodeBackup\S3DestinationClient;
use App\Services\NodeBackup\SftpDestinationClient;
use App\Services\NodeBackup\DestinationClientInterface;

/**
 * Pure interface surface: both destination clients expose the retention contract.
 */
class DestinationClientInterfaceContractPureTest extends TestCase
{
    public function testInterfaceDeclaresRequiredOperations(): void
    {
        $ref = new ReflectionClass(DestinationClientInterface::class);
        $this->assertTrue($ref->isInterface());

        $methods = array_map(
            static fn (\ReflectionMethod $m): string => $m->getName(),
            $ref->getMethods()
        );
        sort($methods);
        $this->assertSame(['delete', 'listObjects', 'test', 'upload'], $methods);
    }

    public function testConcreteClientsImplementInterface(): void
    {
        $sftp = new SftpDestinationClient(['host' => 'h.example', 'username' => 'u']);
        $s3 = new S3DestinationClient([
            'bucket' => 'bk',
            'access_key' => 'k',
            'secret_key' => 's',
        ]);

        $this->assertInstanceOf(DestinationClientInterface::class, $sftp);
        $this->assertInstanceOf(DestinationClientInterface::class, $s3);
    }
}
