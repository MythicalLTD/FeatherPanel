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
use Symfony\Component\HttpFoundation\Response;
use App\Controllers\User\CalagopusClientCompatController;

/**
 * The web console's command snippet bar uses the account command-snippets CRUD with a normal session.
 */
class CommandSnippetsConsoleTest extends TestCase
{
    private const EGG = '6f1c2a3b-4d5e-4f60-8a7b-9c0d1e2f3a4b';

    private CalagopusClientCompatController $controller;
    /** @var list<array<string, mixed>> */
    private array $users = [];

    protected function setUp(): void
    {
        App::getInstance(false, true, true);
        \App\Chat\Database::getPdoConnection();
        $this->controller = new CalagopusClientCompatController();
    }

    protected function tearDown(): void
    {
        $pdo = \App\Chat\Database::getPdoConnection();
        foreach ($this->users as $user) {
            $pdo->prepare('DELETE FROM featherpanel_command_snippets WHERE user_uuid = ?')->execute([$user['uuid']]);
            User::hardDeleteUser((int) $user['id']);
        }
        $this->users = [];
    }

    public function testSessionUserCanCreateListUpdateAndDelete(): void
    {
        $user = $this->makeUser('snip');

        $created = $this->call($user, 'POST', ['name' => 'Save world', 'command' => 'save-all flush', 'eggs' => [self::EGG]]);
        $this->assertSame(201, $created[0]);
        $snippet = $created[1]['command_snippet'];
        $this->assertSame('Save world', $snippet['name']);
        $this->assertSame([self::EGG], $snippet['eggs']);

        $list = $this->json($this->controller->listCommandSnippets($this->request($user, 'GET', null, ['search' => 'save'])));
        $this->assertSame(1, $list['command_snippets']['total']);
        $this->assertSame($snippet['uuid'], $list['command_snippets']['data'][0]['uuid']);

        $miss = $this->json($this->controller->listCommandSnippets($this->request($user, 'GET', null, ['search' => 'nothing-like-this'])));
        $this->assertSame(0, $miss['command_snippets']['total']);

        $update = $this->controller->updateCommandSnippet(
            $this->request($user, 'PUT', ['name' => 'Save all', 'command' => 'save-all', 'eggs' => []]),
            $snippet['uuid']
        );
        $this->assertSame(204, $update->getStatusCode());
        $list = $this->json($this->controller->listCommandSnippets($this->request($user, 'GET')));
        $this->assertSame('Save all', $list['command_snippets']['data'][0]['name']);
        $this->assertSame([], $list['command_snippets']['data'][0]['eggs']);

        $this->assertSame(204, $this->controller->deleteCommandSnippet($this->request($user, 'DELETE'), $snippet['uuid'])->getStatusCode());
        $this->assertSame(0, $this->json($this->controller->listCommandSnippets($this->request($user, 'GET')))['command_snippets']['total']);
    }

    public function testOtherUsersCannotTouchSnippets(): void
    {
        $owner = $this->makeUser('own');
        $other = $this->makeUser('oth');
        $snippet = $this->call($owner, 'POST', ['name' => 'Restart', 'command' => 'restart', 'eggs' => []])[1]['command_snippet'];

        $this->assertSame(404, $this->controller->updateCommandSnippet(
            $this->request($other, 'PUT', ['name' => 'x', 'command' => 'y', 'eggs' => []]),
            $snippet['uuid']
        )->getStatusCode());
        $this->assertSame(404, $this->controller->deleteCommandSnippet($this->request($other, 'DELETE'), $snippet['uuid'])->getStatusCode());
        $this->assertSame(0, $this->json($this->controller->listCommandSnippets($this->request($other, 'GET')))['command_snippets']['total']);
    }

    public function testInvalidPayloadsAreRejected(): void
    {
        $user = $this->makeUser('bad');
        foreach ([
            ['name' => '', 'command' => 'x', 'eggs' => []],
            ['name' => 'x', 'command' => 'x', 'eggs' => ['not-a-uuid']],
            ['name' => str_repeat('a', 192), 'command' => 'x', 'eggs' => []],
            ['name' => 'x', 'eggs' => []],
        ] as $payload) {
            $this->assertSame(400, $this->call($user, 'POST', $payload)[0]);
        }
    }

    public function testAnonymousRequestIsRejected(): void
    {
        $this->assertSame(401, $this->controller->listCommandSnippets(Request::create('/api/client/account/command-snippets', 'GET'))->getStatusCode());
    }

    /**
     * @param array<string, mixed> $user
     * @param array<string, mixed> $body
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function call(array $user, string $method, array $body): array
    {
        $response = $this->controller->createCommandSnippet($this->request($user, $method, $body));

        return [$response->getStatusCode(), $this->json($response)];
    }

    /**
     * @param array<string, mixed> $user
     * @param array<string, mixed>|null $body
     * @param array<string, string> $query
     */
    private function request(array $user, string $method, ?array $body = null, array $query = []): Request
    {
        $request = Request::create('/api/client/account/command-snippets', $method, $query, [], [], [], $body === null ? null : (string) json_encode($body));
        $request->attributes->set('user', $user);

        return $request;
    }

    /**
     * @return array<string, mixed>
     */
    private function makeUser(string $prefix): array
    {
        $uuid = sprintf('%08x-%04x-4%03x-a%03x-%012x', random_int(0, 0xFFFFFFFF), random_int(0, 0xFFFF), random_int(0, 0xFFF), random_int(0, 0xFFF), random_int(0, 0xFFFFFFFFFFFF));
        $suffix = bin2hex(random_bytes(3));
        $this->assertNotFalse(User::createUser([
            'uuid' => $uuid,
            'username' => $prefix . $suffix,
            'first_name' => 'Snippet',
            'last_name' => 'Tester',
            'email' => $prefix . $suffix . '@example.com',
            'password' => password_hash('TestPassword123', PASSWORD_BCRYPT),
        ]));
        $user = User::getUserByUuid($uuid);
        $this->assertIsArray($user);
        $this->users[] = $user;

        return $user;
    }

    /**
     * @return array<string, mixed>
     */
    private function json(Response $response): array
    {
        $decoded = json_decode((string) $response->getContent(), true);

        return is_array($decoded) ? $decoded : [];
    }
}
