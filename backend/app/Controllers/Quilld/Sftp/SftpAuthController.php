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

namespace App\Controllers\Quilld\Sftp;

use App\App;
use App\Chat\User;
use App\Permissions;
use App\Chat\WebSpace;
use App\Chat\UserSshKey;
use App\Helpers\ApiResponse;
use App\Chat\WebSpaceSubuser;
use App\Helpers\WebSpaceGateway;
use App\Chat\WebSpaceSftpAccount;
use App\Helpers\PermissionHelper;
use App\WebSpaceSubuserPermissions;
use App\Plugins\Events\Events\QuilldEvent;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * FeatherQuilld → panel SFTP auth for WebSpaces (username.uuidShort).
 */
class SftpAuthController
{
    public function authenticate(Request $request): Response
    {
        try {
            $data = json_decode($request->getContent(), true);
            if (
                !is_array($data)
                || !isset($data['type'], $data['username'], $data['password'])
                || !in_array($data['type'], ['password', 'public_key'], true)
            ) {
                return ApiResponse::sendManualResponse(['error' => 'Invalid request data'], 400);
            }

            $parsed = $this->parseUsername((string) $data['username']);
            if ($parsed === null) {
                return ApiResponse::sendManualResponse(['error' => 'Invalid username format'], 400);
            }

            $space = WebSpace::getByUuidShort($parsed['serverId']);
            if (!$space) {
                return ApiResponse::sendManualResponse(['error' => 'WebSpace not found'], 404);
            }
            // Only answer for WebSpaces that run on the web node asking.
            $webNode = $request->attributes->get('quilld_node');
            if (!is_array($webNode) || (int) ($space['web_node_id'] ?? 0) !== (int) ($webNode['id'] ?? -1)) {
                return ApiResponse::sendManualResponse(['error' => 'WebSpace not found'], 404);
            }

            $type = (string) $data['type'];
            $password = (string) $data['password'];

            // Extra SFTP accounts (account_name.uuidShort) - password only.
            if ($type === 'password') {
                $extra = WebSpaceSftpAccount::authenticate((int) $space['id'], $parsed['username'], $password);
                if ($extra !== null) {
                    App::getInstance(true)->getLogger()->info(
                        'Quilld SFTP auth success for extra account on webspace ' . ($space['uuid'] ?? '')
                    );

                    return ApiResponse::sendManualResponse([
                        'server' => (string) $space['uuid'],
                        'user' => 'sftp:' . $extra['account']['account_name'],
                        'permissions' => ['file.read', 'file.create', 'file.update', 'file.delete', 'file.sftp'],
                        'root' => $extra['root'],
                    ], 200);
                }
            }

            $user = $this->authenticateUser($parsed['username'], $password, $type);
            if (!$user) {
                return ApiResponse::sendManualResponse(['error' => 'Invalid credentials'], 401);
            }

            $userUuid = (string) ($user['uuid'] ?? '');
            $spaceUuid = (string) ($space['uuid'] ?? '');
            if ($userUuid === '' || $spaceUuid === '' || !WebSpaceGateway::canUserAccessWebSpace($userUuid, $spaceUuid)) {
                return ApiResponse::sendManualResponse(['error' => 'Access denied'], 403);
            }

            $permissions = $this->resolvePermissions($user, $space);
            if ($permissions === null) {
                return ApiResponse::sendManualResponse(['error' => 'SFTP access denied'], 403);
            }

            App::getInstance(true)->getLogger()->info('Quilld SFTP auth success for webspace ' . $spaceUuid);

            self::emitPluginEvent(QuilldEvent::onQuilldSftpAuthenticated(), [
                'webspace_uuid' => $spaceUuid,
                'user_uuid' => $userUuid,
                'permissions' => $permissions,
            ]);

            return ApiResponse::sendManualResponse([
                'server' => $spaceUuid,
                'user' => $userUuid,
                'permissions' => $permissions,
            ], 200);
        } catch (\Throwable $e) {
            App::getInstance(true)->getLogger()->error('Quilld SFTP auth error: ' . $e->getMessage());

            return ApiResponse::sendManualResponse(['error' => 'Internal server error'], 500);
        }
    }

    /**
     * Match an OpenSSH authorized_keys line or base64 SSH wire blob against stored user keys.
     */
    public static function userHasMatchingPublicKey(int $userId, string $keyMaterial): bool
    {
        return UserSshKey::userHasMatchingPublicKey($userId, $keyMaterial);
    }

    /**
     * @param array<string, mixed> $user
     * @param array<string, mixed> $space
     *
     * @return list<string>|null
     */
    private function resolvePermissions(array $user, array $space): ?array
    {
        $userUuid = (string) ($user['uuid'] ?? '');
        $fullAccess = PermissionHelper::hasPermission($userUuid, Permissions::ADMIN_WEBSPACES_EDIT)
            || (isset($space['owner_id']) && (int) $space['owner_id'] === (int) $user['id']);
        if ($fullAccess) {
            return self::resolveFilePermissions(true, false, []);
        }

        $subuser = WebSpaceSubuser::getByUserAndWebSpace((int) $user['id'], (int) $space['id']);
        $granted = $subuser['permissions'] ?? [];

        return self::resolveFilePermissions(
            false,
            PermissionHelper::hasPermission($userUuid, Permissions::ADMIN_WEBSPACES_VIEW),
            array_merge(
                is_array($granted) ? $granted : [],
                WebSpaceGateway::teamPermissions((int) $user['id'], (int) $space['id'])
            )
        );
    }

    /**
     * SFTP permissions by the same rules as WebSpaceGateway::hasPermission(): the owner and
     * edit-capable staff get everything, staff holding only admin.webspaces.view may read,
     * and a subuser (or team member) needs file.sftp and gets the file permissions granted.
     *
     * Only file.* names are returned: FeatherQuilld takes an empty list, "*" and
     * websocket.connect as write access.
     *
     * @param array<mixed> $granted subuser and team permissions
     *
     * @return list<string>|null null when the user may not use SFTP
     */
    private static function resolveFilePermissions(bool $fullAccess, bool $viewOnlyStaff, array $granted): ?array
    {
        if ($fullAccess || in_array('*', $granted, true)) {
            return ['*'];
        }

        $allowed = $viewOnlyStaff
            ? [WebSpaceSubuserPermissions::FILE_READ, WebSpaceSubuserPermissions::FILE_READ_CONTENT]
            : [];
        if (in_array(WebSpaceSubuserPermissions::FILE_SFTP, $granted, true)) {
            $allowed = array_merge($allowed, $granted);
        }

        $permissions = array_values(array_intersect([
            WebSpaceSubuserPermissions::FILE_READ,
            WebSpaceSubuserPermissions::FILE_READ_CONTENT,
            WebSpaceSubuserPermissions::FILE_CREATE,
            WebSpaceSubuserPermissions::FILE_UPDATE,
            WebSpaceSubuserPermissions::FILE_DELETE,
        ], $allowed));

        return $permissions === [] ? null : $permissions;
    }

    /**
     * @return array{username: string, serverId: string}|null
     */
    private function parseUsername(string $username): ?array
    {
        if (!preg_match('/^(.+)\.([a-zA-Z0-9]{8})$/i', $username, $matches)) {
            return null;
        }

        return [
            'username' => strtolower($matches[1]),
            'serverId' => strtolower($matches[2]),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function authenticateUser(string $username, string $password, string $type): ?array
    {
        $user = User::getUserByUsername($username);
        // Banned and deleted accounts cannot sign in
        if (!$user || (($user['banned'] ?? 'false') === 'true') || (($user['deleted'] ?? 'false') === 'true')) {
            return null;
        }

        if ($type === 'password') {
            $password = trim($password);
            if ($password === '' || !password_verify($password, (string) $user['password'])) {
                return null;
            }

            return $user;
        }

        if ($type === 'public_key') {
            return self::userHasMatchingPublicKey((int) $user['id'], $password) ? $user : null;
        }

        return null;
    }

    private static function emitPluginEvent(string $event, array $payload): void
    {
        global $eventManager;
        if (isset($eventManager) && $eventManager !== null) {
            $eventManager->emit($event, $payload);
        }
    }
}
