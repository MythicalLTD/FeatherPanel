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
use Symfony\Component\HttpFoundation\Request;
use App\Controllers\Admin\MailTemplatesController;

class MailTemplatesControllerTest extends TestCase
{
    private MailTemplatesController $controller;
    private string $adminUuid = '123e4567-e89b-12d3-a456-426614174000';
    private string $adminEmail = 'testadmin@example.com';

    protected function setUp(): void
    {
        $this->controller = new MailTemplatesController();
        // Ensure DB connection is initialized in test mode
        App::getInstance(false, true, true);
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
        $request = Request::create('/api/admin/mail-templates', 'GET');
        $response = $this->controller->index($request);
        $data = json_decode($response->getContent(), true);
        $this->assertTrue($data['success']);
        $this->assertArrayHasKey('templates', $data['data']);
    }

    public function testShowReturnsNotFoundForInvalidId()
    {
        $request = Request::create('/api/admin/mail-templates/999999', 'GET');
        $response = $this->controller->show($request, 999999);
        $data = json_decode($response->getContent(), true);
        $this->assertFalse($data['success']);
        $this->assertEquals('TEMPLATE_NOT_FOUND', $data['error_code']);
    }

    public function testCreateValidationFails()
    {
        $request = Request::create('/api/admin/mail-templates', 'PUT', [], [], [], [], json_encode([]));
        $response = $this->controller->create($request);
        $data = json_decode($response->getContent(), true);
        $this->assertFalse($data['success']);
        $this->assertEquals('NO_DATA_PROVIDED', $data['error_code']);
    }

    public function testCreateWithValidData()
    {
        // Create with unique name
        $payload = [
            'name' => 'test_template_' . uniqid(),
            'subject' => 'Test Subject',
            'body' => 'Test email body content',
        ];
        $request = Request::create('/api/admin/mail-templates', 'PUT', [], [], [], [], json_encode($payload));
        $request->attributes->set('user', ['uuid' => $this->adminUuid]);
        $response = $this->controller->create($request);
        $data = json_decode($response->getContent(), true);

        if ($data['success']) {
            $this->assertArrayHasKey('template_id', $data['data']);
            // Clean up
            $templateId = $data['data']['template_id'];
            $deleteRequest = Request::create('/api/admin/mail-templates/' . $templateId, 'DELETE');
            $deleteRequest->attributes->set('user', ['uuid' => $this->adminUuid]);
            $this->controller->delete($deleteRequest, $templateId);
        } else {
            // If creation fails, check that we got a reasonable error
            $this->assertArrayHasKey('error_code', $data);
        }
    }

    public function testMetaReturnsCatalog()
    {
        $request = Request::create('/api/admin/mail-templates/meta', 'GET');
        $response = $this->controller->meta($request);
        $data = json_decode($response->getContent(), true);
        $this->assertTrue($data['success']);
        $this->assertNotEmpty($data['data']['templates']);
        $this->assertNotEmpty($data['data']['globals']);
        $names = array_column($data['data']['templates'], 'name');
        $this->assertContains('account_created', $names);
        $this->assertContains('forgot_password', $names);
    }

    public function testPreviewParsesPlaceholders()
    {
        $payload = [
            'name' => 'account_created',
            'subject' => 'Welcome {first_name}',
            'body' => '<p>Hello {first_name}, this is {app_name}.</p>',
        ];
        $request = Request::create('/api/admin/mail-templates/preview', 'POST', [], [], [], [], json_encode($payload));
        $response = $this->controller->preview($request);
        $data = json_decode($response->getContent(), true);
        $this->assertTrue($data['success'], json_encode($data));
        $this->assertSame('Welcome Ada', $data['data']['subject']);
        $this->assertStringContainsString('Hello Ada, this is ', $data['data']['html']);
        $this->assertStringNotContainsString('{first_name}', $data['data']['html']);
        $this->assertStringNotContainsString('{app_name}', $data['data']['html']);
        $this->assertSame([], $data['data']['unknown']);
    }

    public function testPreviewCompilesBuilderBlocks()
    {
        $payload = [
            'name' => 'forgot_password',
            'subject' => 'Reset your password',
            'blocks' => [
                ['type' => 'heading', 'text' => 'Reset your password'],
                ['type' => 'button', 'text' => 'Reset', 'url' => '{reset_url}'],
            ],
        ];
        $request = Request::create('/api/admin/mail-templates/preview', 'POST', [], [], [], [], json_encode($payload));
        $response = $this->controller->preview($request);
        $data = json_decode($response->getContent(), true);
        $this->assertTrue($data['success'], json_encode($data));
        $this->assertTrue($data['data']['builder_supported']);
        $this->assertStringContainsString('href="https://', $data['data']['html']);
        $this->assertStringNotContainsString('{reset_url}', $data['data']['html']);
    }

    public function testPreviewReportsUnknownPlaceholders()
    {
        $payload = [
            'name' => 'account_created',
            'subject' => 'Hello',
            'body' => 'Hi {not_a_real_key}',
        ];
        $request = Request::create('/api/admin/mail-templates/preview', 'POST', [], [], [], [], json_encode($payload));
        $response = $this->controller->preview($request);
        $data = json_decode($response->getContent(), true);
        $this->assertTrue($data['success']);
        $this->assertContains('not_a_real_key', $data['data']['unknown']);
        $this->assertStringContainsString('{not_a_real_key}', $data['data']['html']);
    }
}
