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

use App\App;
use App\Chat\User;
use PHPUnit\Framework\TestCase;
use App\Controllers\Admin\SettingsController;
use Symfony\Component\HttpFoundation\Request;

class SettingsControllerTest extends TestCase
{
    private SettingsController $controller;
    private string $adminUuid = '123e4567-e89b-12d3-a456-426614174000';
    private string $adminEmail = 'testadmin@example.com';

    protected function setUp(): void
    {
        // Ensure DB connection is initialized before SettingsController builds settings.
        App::getInstance(false, true, true);
        $this->controller = new SettingsController();
        // Ensure test admin user exists
        $existing = User::getUserByUuid($this->adminUuid);
        if (!$existing) {
            User::createUser([
                'uuid' => $this->adminUuid,
                'username' => 'testadmin',
                'first_name' => 'Test',
                'last_name' => 'Admin',
                'email' => $this->adminEmail,
                'password' => password_hash('TestPassword123', PASSWORD_BCRYPT),
                'role_id' => 4,
                'avatar' => 'https://cdn.mythical.systems/featherpanel/logo.png',
                'remember_token' => bin2hex(random_bytes(16)),
            ]);
        }
    }

    protected function tearDown(): void
    {
        // Remove test admin user
        $admin = User::getUserByUuid($this->adminUuid);
        if ($admin) {
            User::hardDeleteUser($admin['id']);
        }
    }

    public function testIndexReturnsSuccess()
    {
        $request = Request::create('/api/admin/settings', 'GET');
        $response = $this->controller->index($request);
        $data = json_decode($response->getContent(), true);
        $this->assertTrue($data['success']);
        $this->assertArrayHasKey('settings', $data['data']);
    }

    public function testCategoriesReturnsSuccess()
    {
        $request = Request::create('/api/admin/settings/categories', 'GET');
        $response = $this->controller->categories($request);
        $data = json_decode($response->getContent(), true);
        $this->assertTrue($data['success']);
        $this->assertArrayHasKey('categories', $data['data']);
    }

    public function testMailSettingsOfferMailkube()
    {
        $request = Request::create('/api/admin/settings', 'GET');
        $response = $this->controller->index($request);
        $settings = json_decode($response->getContent(), true)['data']['settings'];
        $this->assertContains('mailkube', $settings['mail_transport']['options']);
        $this->assertMatchesRegularExpression('/\bin:[^|]*\bmailkube\b/', $settings['mail_transport']['validation']);
        $this->assertContains('mailkube', $settings['mail_provider_preset']['options']);
        $this->assertContains('mailkube_smtp', $settings['mail_provider_preset']['options']);
    }

    public function testMailkubeTransportPassesMailValidation()
    {
        // update() would write the settings to the test database.
        $validate = new ReflectionMethod(SettingsController::class, 'validateMailSettingsBeforeUpdate');
        $response = $validate->invoke($this->controller, [
            'smtp_enabled' => true,
            'mail_transport' => 'mailkube',
            'smtp_from' => 'noreply@example.com',
            'mail_api_key' => 'mk_test',
        ]);
        $this->assertNull($response);
    }

    public function testVpnDetectionProviderDefaultsToProxycheck()
    {
        $request = Request::create('/api/admin/settings', 'GET');
        $response = $this->controller->index($request);
        $settings = json_decode($response->getContent(), true)['data']['settings'];
        $this->assertSame('proxycheck', $settings['vpn_detection_provider']['value']);
        $this->assertSame(['proxycheck', 'vpndetection', 'ip2location', 'ip2proxy'], $settings['vpn_detection_provider']['options']);
    }
}
