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
use App\Chat\MailTemplate;
use App\Chat\MailComponent;
use App\Mail\MailTemplateHtml;
use PHPUnit\Framework\TestCase;
use App\Mail\MailTemplateComponents;
use Symfony\Component\HttpFoundation\Request;
use App\Controllers\Admin\MailComponentsController;

class MailComponentsControllerTest extends TestCase
{
    private MailComponentsController $controller;
    private string $adminUuid = '223e4567-e89b-12d3-a456-426614174111';
    /** @var list<int> */
    private array $createdComponentIds = [];
    /** @var list<int> */
    private array $createdTemplateIds = [];

    protected function setUp(): void
    {
        $this->controller = new MailComponentsController();
        App::getInstance(false, true, true);
        $this->ensureTable();
        MailComponent::ensureBuiltins();
        $existing = User::getUserByUuid($this->adminUuid);
        if (!$existing) {
            User::createUser([
                'uuid' => $this->adminUuid,
                'username' => 'mailcomptest',
                'first_name' => 'Mail',
                'last_name' => 'Components',
                'email' => 'mailcomponents@example.com',
                'password' => password_hash('TestPassword123', PASSWORD_BCRYPT),
                'role_id' => 4,
                'avatar' => 'https://cdn.mythical.systems/featherpanel/logo.png',
                'remember_token' => bin2hex(random_bytes(16)),
            ]);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->createdTemplateIds as $id) {
            MailTemplate::hardDelete($id);
        }
        foreach ($this->createdComponentIds as $id) {
            MailComponent::delete($id);
        }
        $admin = User::getUserByUuid($this->adminUuid);
        if ($admin) {
            User::hardDeleteUser($admin['id']);
        }
    }

    public function testIndexIncludesBuiltins(): void
    {
        $response = $this->controller->index($this->request('GET', '/api/admin/mail-components'));
        $data = json_decode((string) $response->getContent(), true);
        $this->assertTrue($data['success']);
        $slugs = array_column($data['data']['components'], 'slug');
        $this->assertContains('default_header', $slugs);
        $this->assertContains('default_footer', $slugs);
        $this->assertContains('support_box', $slugs);
    }

    public function testCreateUpdatePropagatesIntoTemplateHtml(): void
    {
        $created = $this->controller->create($this->request('POST', '/api/admin/mail-components', [
            'name' => 'Promo banner',
            'slug' => 'promo_banner_test',
            'description' => 'A reusable banner',
            'blocks' => [
                ['type' => 'text', 'text' => 'Original banner copy', 'align' => 'left'],
            ],
        ]));
        $payload = json_decode((string) $created->getContent(), true);
        $this->assertTrue($payload['success'], $payload['error_message'] ?? '');
        $this->assertSame(201, $created->getStatusCode());
        $id = (int) $payload['data']['component']['id'];
        $this->createdComponentIds[] = $id;

        $templateBody = MailTemplateHtml::compile([
            ['type' => 'component', 'slug' => 'promo_banner_test'],
            ['type' => 'heading', 'text' => 'Hello'],
        ], ['title' => 'Hello']);
        $first = MailTemplateComponents::expand($templateBody);
        $this->assertStringContainsString('Original banner copy', $first);

        $updated = $this->controller->update($this->request('PATCH', '/api/admin/mail-components/' . $id, [
            'name' => 'Promo banner',
            'slug' => 'promo_banner_test',
            'blocks' => [
                ['type' => 'text', 'text' => 'Updated banner copy', 'align' => 'left'],
            ],
        ]), $id);
        $updatePayload = json_decode((string) $updated->getContent(), true);
        $this->assertTrue($updatePayload['success'], $updatePayload['error_message'] ?? '');

        $second = MailTemplateComponents::expand($templateBody);
        $this->assertStringContainsString('Updated banner copy', $second);
        $this->assertStringNotContainsString('Original banner copy', $second);
    }

    public function testDeleteWarnsWhenComponentIsUsed(): void
    {
        $created = $this->controller->create($this->request('POST', '/api/admin/mail-components', [
            'name' => 'Used box',
            'slug' => 'used_box_test',
            'blocks' => [
                ['type' => 'text', 'text' => 'Used in a template', 'align' => 'left'],
            ],
        ]));
        $payload = json_decode((string) $created->getContent(), true);
        $this->assertTrue($payload['success'], $payload['error_message'] ?? '');
        $id = (int) $payload['data']['component']['id'];
        $this->createdComponentIds[] = $id;

        $templateId = MailTemplate::create([
            'name' => 'component_usage_test_' . bin2hex(random_bytes(3)),
            'subject' => 'Hello',
            'body' => MailTemplateHtml::compile([
                ['type' => 'component', 'slug' => 'used_box_test'],
            ], ['title' => 'Hello']),
        ]);
        $this->assertNotFalse($templateId);
        $this->createdTemplateIds[] = (int) $templateId;

        $blocked = $this->controller->delete($this->request('DELETE', '/api/admin/mail-components/' . $id), $id);
        $blockedPayload = json_decode((string) $blocked->getContent(), true);
        $this->assertFalse($blockedPayload['success']);
        $this->assertSame('COMPONENT_IN_USE', $blockedPayload['error_code']);
        $this->assertNotEmpty($blockedPayload['data']['used_by'] ?? []);

        $forced = $this->controller->delete($this->request('DELETE', '/api/admin/mail-components/' . $id . '?force=1'), $id);
        $forcedPayload = json_decode((string) $forced->getContent(), true);
        $this->assertTrue($forcedPayload['success'], $forcedPayload['error_message'] ?? '');
        $this->createdComponentIds = array_values(array_filter($this->createdComponentIds, fn ($item) => $item !== $id));
    }

    public function testCannotDeleteBuiltinAndCycleIsRejected(): void
    {
        $header = MailComponent::getBySlug('default_header');
        $this->assertNotNull($header);
        $blocked = $this->controller->delete($this->request('DELETE', '/api/admin/mail-components/' . $header['id']), (int) $header['id']);
        $payload = json_decode((string) $blocked->getContent(), true);
        $this->assertFalse($payload['success']);
        $this->assertSame('COMPONENT_LOCKED', $payload['error_code']);

        $created = $this->controller->create($this->request('POST', '/api/admin/mail-components', [
            'name' => 'Loop box',
            'slug' => 'loop_box_test',
            'blocks' => [
                ['type' => 'component', 'slug' => 'loop_box_test'],
            ],
        ]));
        $cyclePayload = json_decode((string) $created->getContent(), true);
        $this->assertFalse($cyclePayload['success']);
        $this->assertSame('COMPONENT_CYCLE', $cyclePayload['error_code']);

        $textLoop = $this->controller->create($this->request('POST', '/api/admin/mail-components', [
            'name' => 'Loop text',
            'slug' => 'loop_text_test',
            'blocks' => [
                ['type' => 'text', 'text' => 'See {component:loop_text_test}', 'align' => 'left'],
            ],
        ]));
        $textPayload = json_decode((string) $textLoop->getContent(), true);
        $this->assertFalse($textPayload['success']);
        $this->assertSame('COMPONENT_CYCLE', $textPayload['error_code']);
    }

    public function testBodyOnlyUpdateKeepsSubmittedHtml(): void
    {
        $created = $this->controller->create($this->request('POST', '/api/admin/mail-components', [
            'name' => 'Legal note',
            'slug' => 'legal_note_test',
            'blocks' => [
                ['type' => 'text', 'text' => 'Original terms', 'align' => 'left'],
            ],
        ]));
        $payload = json_decode((string) $created->getContent(), true);
        $this->assertTrue($payload['success'], $payload['error_message'] ?? '');
        $id = (int) $payload['data']['component']['id'];
        $this->createdComponentIds[] = $id;

        $updated = $this->controller->update($this->request('PATCH', '/api/admin/mail-components/' . $id, [
            'body' => '<p>Updated terms apply.</p>',
        ]), $id);
        $updatePayload = json_decode((string) $updated->getContent(), true);
        $this->assertTrue($updatePayload['success'], $updatePayload['error_message'] ?? '');
        $this->assertStringContainsString('Updated terms apply.', (string) $updatePayload['data']['component']['body']);
        $this->assertStringNotContainsString('Original terms', (string) $updatePayload['data']['component']['body']);

        $expanded = MailTemplateComponents::expand('{component:legal_note_test}');
        $this->assertStringContainsString('Updated terms apply.', $expanded);
    }

    public function testCannotRenameInUseSlug(): void
    {
        $created = $this->controller->create($this->request('POST', '/api/admin/mail-components', [
            'name' => 'Named box',
            'slug' => 'named_box_test',
            'blocks' => [
                ['type' => 'text', 'text' => 'Named copy', 'align' => 'left'],
            ],
        ]));
        $payload = json_decode((string) $created->getContent(), true);
        $this->assertTrue($payload['success'], $payload['error_message'] ?? '');
        $id = (int) $payload['data']['component']['id'];
        $this->createdComponentIds[] = $id;

        $templateId = MailTemplate::create([
            'name' => 'component_rename_test_' . bin2hex(random_bytes(3)),
            'subject' => 'Hello',
            'body' => MailTemplateHtml::compile([
                ['type' => 'component', 'slug' => 'named_box_test'],
            ], ['title' => 'Hello']),
        ]);
        $this->assertNotFalse($templateId);
        $this->createdTemplateIds[] = (int) $templateId;

        $renamed = $this->controller->update($this->request('PATCH', '/api/admin/mail-components/' . $id, [
            'slug' => 'named_box_renamed',
        ]), $id);
        $renamePayload = json_decode((string) $renamed->getContent(), true);
        $this->assertFalse($renamePayload['success']);
        $this->assertSame('COMPONENT_SLUG_IN_USE', $renamePayload['error_code']);
        $this->assertNotNull(MailComponent::getBySlug('named_box_test'));
    }

    public function testPreviewBySlugKeepsHtmlOnlyBody(): void
    {
        $created = $this->controller->create($this->request('POST', '/api/admin/mail-components', [
            'name' => 'Html only',
            'slug' => 'html_only_preview_test',
            'body' => '<p>Standalone legal copy.</p>',
        ]));
        $payload = json_decode((string) $created->getContent(), true);
        $this->assertTrue($payload['success'], $payload['error_message'] ?? '');
        $id = (int) $payload['data']['component']['id'];
        $this->createdComponentIds[] = $id;

        $preview = $this->controller->preview($this->request('POST', '/api/admin/mail-components/preview', [
            'slug' => 'html_only_preview_test',
        ]));
        $previewPayload = json_decode((string) $preview->getContent(), true);
        $this->assertTrue($previewPayload['success'], $previewPayload['error_message'] ?? '');
        $this->assertStringContainsString('Standalone legal copy.', (string) $previewPayload['data']['html']);
    }

    public function testNameOnlyUpdateKeepsHtmlOnlyBody(): void
    {
        $created = $this->controller->create($this->request('POST', '/api/admin/mail-components', [
            'name' => 'Legal footer',
            'slug' => 'legal_footer_rename_test',
            'body' => '<p>Standalone legal copy remains.</p>',
        ]));
        $payload = json_decode((string) $created->getContent(), true);
        $this->assertTrue($payload['success'], $payload['error_message'] ?? '');
        $id = (int) $payload['data']['component']['id'];
        $this->createdComponentIds[] = $id;

        $updated = $this->controller->update($this->request('PATCH', '/api/admin/mail-components/' . $id, [
            'name' => 'Legal footer (renamed)',
        ]), $id);
        $updatePayload = json_decode((string) $updated->getContent(), true);
        $this->assertTrue($updatePayload['success'], $updatePayload['error_message'] ?? '');
        $this->assertSame('Legal footer (renamed)', $updatePayload['data']['component']['name']);
        $this->assertStringContainsString('Standalone legal copy remains.', (string) $updatePayload['data']['component']['body']);
    }

    /**
     * @param array<string, mixed>|null $payload
     */
    private function request(string $method, string $uri, ?array $payload = null): Request
    {
        $request = Request::create($uri, $method, [], [], [], [], $payload !== null ? json_encode($payload, JSON_THROW_ON_ERROR) : '');
        $request->attributes->set('user', ['uuid' => $this->adminUuid]);

        return $request;
    }

    private function ensureTable(): void
    {
        $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/storage/migrations/2026-11-29.18.00-mail-components.sql');
        if ($sql !== '' && !MailComponent::tableReady()) {
            \App\Chat\Database::getPdoConnection()->exec($sql);
        }
    }
}
