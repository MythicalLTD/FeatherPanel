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

namespace App\Tests\Mail\templates;

use PHPUnit\Framework\TestCase;
use App\Mail\templates\Welcome;
use App\Mail\templates\VmCreated;
use App\Mail\templates\ServerCreated;
use App\Mail\templates\ForgotPassword;

class MailTemplateExtrasPureTest extends TestCase
{
    private static function extras(string $class, array $data): array
    {
        $ref = new \ReflectionMethod($class, 'extras');
        $ref->setAccessible(true);

        return $ref->invoke(null, $data);
    }

    public function testWelcomeExtrasPassword(): void
    {
        $this->assertSame(['password' => ''], self::extras(Welcome::class, []));
        $this->assertSame(['password' => 's3cret'], self::extras(Welcome::class, ['password' => 's3cret']));
        $this->assertSame(Welcome::NAME, 'account_created');
    }

    public function testForgotPasswordExtrasResetUrl(): void
    {
        $this->assertSame(
            ['reset_url' => 'https://panel.example/reset?token=abc'],
            self::extras(ForgotPassword::class, ['reset_url' => 'https://panel.example/reset?token=abc'])
        );
        $this->assertSame(['reset_url' => ''], self::extras(ForgotPassword::class, []));
    }

    public function testServerCreatedExtrasBuildsDashboardUrls(): void
    {
        $out = self::extras(ServerCreated::class, [
            'app_url' => 'https://panel.example/',
            'server_name' => 'Survival',
            'server_ip' => '1.2.3.4:25565',
        ]);

        $this->assertSame('Survival', $out['server_name']);
        $this->assertSame('1.2.3.4:25565', $out['server_ip']);
        $this->assertSame('https://panel.example/dashboard', $out['panel_url']);
        $this->assertSame('https://panel.example/dashboard', $out['server_url']);
    }

    public function testServerCreatedExtrasRespectsExplicitUrls(): void
    {
        $out = self::extras(ServerCreated::class, [
            'panel_url' => 'https://panel.example/admin',
            'server_url' => 'https://panel.example/server/abc',
            'server_name' => 'x',
        ]);

        $this->assertSame('https://panel.example/admin', $out['panel_url']);
        $this->assertSame('https://panel.example/server/abc', $out['server_url']);
    }

    public function testVmCreatedExtras(): void
    {
        $out = self::extras(VmCreated::class, [
            'vm_hostname' => 'vds-1',
            'vm_ip' => '10.0.0.5',
            'vm_password' => 'pw',
        ]);

        $this->assertSame([
            'vm_hostname' => 'vds-1',
            'vm_ip' => '10.0.0.5',
            'vm_password' => 'pw',
        ], $out);
        $this->assertSame(VmCreated::NAME, 'vm_created');
    }
}
