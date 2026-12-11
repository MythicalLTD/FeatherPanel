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

namespace App\Controllers\Wings\Sftp;

use App\App;
use App\Chat\Node;
use App\Chat\User;
use App\Chat\Server;
use App\Permissions;
use App\Chat\Subuser;
use App\Chat\UserSshKey;
use App\Helpers\ApiResponse;
use OpenApi\Attributes as OA;
use App\Helpers\ServerGateway;
use App\Helpers\PermissionHelper;
use App\Helpers\UserIgnoredFiles;
use App\Plugins\Events\Events\WingsEvent;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

#[OA\Schema(
    schema: 'SftpAuthRequest',
    type: 'object',
    required: ['type', 'username', 'password', 'ip'],
    properties: [
        new OA\Property(property: 'type', type: 'string', enum: ['password', 'public_key'], description: 'Authentication type'),
        new OA\Property(property: 'username', type: 'string', description: 'Username in format username.serverid'),
        new OA\Property(property: 'password', type: 'string', description: 'Password or public key content'),
        new OA\Property(property: 'ip', type: 'string', description: 'Client IP address'),
        new OA\Property(property: 'session_id', type: 'string', description: 'Session ID'),
        new OA\Property(property: 'client_version', type: 'string', description: 'SFTP client version'),
    ]
)]
#[OA\Schema(
    schema: 'SftpAuthSuccessResponse',
    type: 'object',
    properties: [
        new OA\Property(property: 'server', type: 'string', description: 'Server UUID'),
        new OA\Property(property: 'user', type: 'string', description: 'User UUID'),
        new OA\Property(property: 'permissions', type: 'array', items: new OA\Items(type: 'string'), description: 'File permissions'),
    ]
)]
#[OA\Schema(
    schema: 'SftpAuthErrorResponse',
    type: 'object',
    properties: [
        new OA\Property(property: 'error', type: 'string', description: 'Error message'),
    ]
)]
class SftpAuthController
{
    #[OA\Post(
        path: '/api/remote/sftp/auth',
        summary: 'SFTP authentication',
        description: 'Handle SFTP authentication requests from Wings daemon. Supports both password and public key authentication. Requires Wings node token authentication.',
        tags: ['Wings - SFTP'],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(ref: '#/components/schemas/SftpAuthRequest')
        ),
        responses: [
            new OA\Response(
                response: 200,
                description: 'SFTP authentication successful',
                content: new OA\JsonContent(ref: '#/components/schemas/SftpAuthSuccessResponse')
            ),
            new OA\Response(
                response: 400,
                description: 'Bad request - Invalid request data or username format',
                content: new OA\JsonContent(ref: '#/components/schemas/SftpAuthErrorResponse')
            ),
            new OA\Response(
                response: 401,
                description: 'Unauthorized - Invalid Wings node token or credentials',
                content: new OA\JsonContent(ref: '#/components/schemas/SftpAuthErrorResponse')
            ),
            new OA\Response(
                response: 403,
                description: 'Forbidden - Invalid Wings node token or access denied',
                content: new OA\JsonContent(ref: '#/components/schemas/SftpAuthErrorResponse')
            ),
            new OA\Response(
                response: 404,
                description: 'Not found - Server not found',
                content: new OA\JsonContent(ref: '#/components/schemas/SftpAuthErrorResponse')
            ),
            new OA\Response(
                response: 500,
                description: 'Internal server error',
                content: new OA\JsonContent(ref: '#/components/schemas/SftpAuthErrorResponse')
            ),
        ]
    )]
    public function authenticate(Request $request): Response
    {
        try {
            $data = json_decode($request->getContent(), true);

            // Validate request data
            if (!$this->validateRequestData($data)) {
                App::getInstance(true)->getLogger()->warning('SFTP auth failed: Invalid request data');

                return ApiResponse::sendManualResponse([
                    'error' => 'Invalid request data',
                ], 400);
            }

            $type = $data['type'];
            $username = $data['username'];
            $password = $data['password'];
            $ip = $data['ip'];
            $sessionId = $data['session_id'] ?? '';
            $clientVersion = $data['client_version'] ?? '';

            // Parse username format: username.serverid
            $parsedUsername = $this->parseUsername($username);
            if (!$parsedUsername) {
                App::getInstance(true)->getLogger()->warning('SFTP auth failed: Invalid username format');

                return ApiResponse::sendManualResponse([
                    'error' => 'Invalid username format',
                ], 400);
            }

            // Find server by short ID
            $server = Server::getServerByUuidShort($parsedUsername['serverId']);
            if (!$server) {
                App::getInstance(true)->getLogger()->warning('SFTP auth failed: Server not found');

                return ApiResponse::sendManualResponse([
                    'error' => 'Server not found',
                ], 404);
            }

            // Only answer for servers that run on the node asking.
            $node = Node::getNodeByWingsAuth(
                (string) $request->attributes->get('wings_token_id'),
                (string) $request->attributes->get('wings_token_secret')
            );
            if (!$node || (int) $server['node_id'] !== (int) $node['id']) {
                App::getInstance(true)->getLogger()->warning('SFTP auth failed: Server is not on the requesting node');

                return ApiResponse::sendManualResponse([
                    'error' => 'Server not found',
                ], 404);
            }

            // Authenticate user
            $user = $this->authenticateUser($parsedUsername['username'], $password, $type);
            if (!$user) {
                App::getInstance(true)->getLogger()->warning('SFTP auth failed: Invalid credentials');

                return ApiResponse::sendManualResponse([
                    'error' => 'Invalid credentials',
                ], 401);
            }

            // Check if user has access to this server
            if (!$this->userHasServerAccess($user['id'], $server['id'])) {
                App::getInstance(true)->getLogger()->warning('SFTP auth failed: User does not have server access');

                return ApiResponse::sendManualResponse([
                    'error' => 'Access denied',
                ], 403);
            }

            // Get user's file permissions for this server
            $permissions = $this->getUserFilePermissions($user['id'], $server['id']);

            // Log successful authentication
            App::getInstance(true)->getLogger()->info('SFTP auth success');

            // Emit event
            global $eventManager;
            $eventManager->emit(
                WingsEvent::onWingsSftpAuthentication(),
                [
                    'server' => $server,
                    'user' => $user,
                    'permissions' => $permissions,
                    'auth_type' => $type,
                    'ip' => $ip,
                    'session_id' => $sessionId,
                    'client_version' => $clientVersion,
                ]
            );

            // Return success response in exact schema format; ignored_files only for subusers that have patterns.
            $body = [
                'server' => $server['uuid'],
                'user' => $user['uuid'],
                'permissions' => $permissions,
            ];
            $ignoredFiles = UserIgnoredFiles::forUser((int) $user['id'], (int) $server['id']);
            if ($ignoredFiles !== []) {
                $body['ignored_files'] = $ignoredFiles;
            }

            return ApiResponse::sendManualResponse($body, 200);
        } catch (\Exception $e) {
            App::getInstance(true)->getLogger()->error('SFTP auth error: ' . $e->getMessage());

            return ApiResponse::sendManualResponse([
                'error' => 'Internal server error',
            ], 500);
        }
    }

    /**
     * Validate the request data.
     *
     * @param array|null $data The request data
     *
     * @return bool True if valid, false otherwise
     */
    private function validateRequestData(?array $data): bool
    {
        if (!$data || !is_array($data)) {
            return false;
        }

        $required = ['type', 'username', 'password', 'ip'];
        foreach ($required as $field) {
            if (!isset($data[$field])) {
                return false;
            }
            // Do not use empty() for password: empty('0') is true in PHP
            if ($field === 'password') {
                if (!is_string($data[$field])) {
                    return false;
                }
                continue;
            }
            if ($data[$field] === '' || $data[$field] === null) {
                return false;
            }
        }

        // Validate authentication type
        if (!in_array($data['type'], ['password', 'public_key'])) {
            return false;
        }

        return true;
    }

    /**
     * Parse username in format: username.serverid.
     *
     * @param string $username The full username
     *
     * @return array|null Array with 'username' and 'serverId' keys, or null if invalid
     */
    private function parseUsername(string $username): ?array
    {
        // Username format: username.serverid (serverid = 8 chars)
        if (!preg_match('/^(.+)\.([a-zA-Z0-9]{8})$/i', $username, $matches)) {
            return null;
        }

        return [
            // Lowercase matches panel SFTP username (see ServerUserController: strtolower(username).uuidShort)
            'username' => strtolower($matches[1]),
            'serverId' => strtolower($matches[2]),
        ];
    }

    /**
     * Authenticate user based on authentication type.
     *
     * @param string $username The username
     * @param string $password The password or public key
     * @param string $type The authentication type
     *
     * @return array|null User data if authenticated, null otherwise
     */
    private function authenticateUser(string $username, string $password, string $type): ?array
    {
        // Find user by username
        $user = User::getUserByUsername($username);
        if (!$user) {
            return null;
        }

        // Banned and deleted accounts cannot sign in
        if ($user['banned'] === 'true' || ($user['deleted'] ?? 'false') === 'true') {
            return null;
        }

        if ($type === 'password') {
            // Match LoginController: trimmed password (avoids SFTP failing when panel login works after copy/paste whitespace)
            $password = trim($password);
            if ($password === '') {
                return null;
            }
            if (!\App\Helpers\PasswordHasher::verify($password, (string) $user['password'])) {
                return null;
            }
            \App\Helpers\PasswordHasher::upgradeAfterLogin($user, $password);
        } elseif ($type === 'public_key') {
            // The offered key must be one of the user's saved SSH keys (Account > SSH keys)
            if (!$this->validatePublicKey($password)) {
                return null;
            }

            if (!$this->userHasPublicKey((int) $user['id'], $password)) {
                return null;
            }
        } else {
            return null;
        }

        return $user;
    }

    /**
     * Validate public key format.
     *
     * @param string $publicKey The public key content
     *
     * @return bool True if valid, false otherwise
     */
    private function validatePublicKey(string $publicKey): bool
    {
        // Basic validation - check if it looks like an SSH public key
        $lines = explode("\n", trim($publicKey));
        if (empty($lines)) {
            return false;
        }

        $firstLine = trim($lines[0]);

        // Check common SSH key formats
        $validFormats = [
            '/^ssh-rsa\s+[A-Za-z0-9+\/=]+/',
            '/^ssh-ed25519\s+[A-Za-z0-9+\/=]+/',
            '/^ecdsa-sha2-nistp256\s+[A-Za-z0-9+\/=]+/',
            '/^ecdsa-sha2-nistp384\s+[A-Za-z0-9+\/=]+/',
            '/^ecdsa-sha2-nistp521\s+[A-Za-z0-9+\/=]+/',
        ];

        foreach ($validFormats as $format) {
            if (preg_match($format, $firstLine)) {
                return true;
            }
        }

        // Bare base64 wire blob (no algorithm prefix)
        return preg_match('/^[A-Za-z0-9+\/]{50,}={0,3}$/', $firstLine) === 1;
    }

    /**
     * Check if user has a specific public key.
     *
     * @param int $userId The user ID
     * @param string $publicKey The public key content
     *
     * @return bool True if the key matches one of the user's saved SSH keys
     */
    private function userHasPublicKey(int $userId, string $publicKey): bool
    {
        return UserSshKey::userHasMatchingPublicKey($userId, $publicKey);
    }

    /**
     * Check if user has access to a specific server.
     *
     * @param int $userId The user ID
     * @param int $serverId The server ID
     *
     * @return bool True if user has access, false otherwise
     */
    private function userHasServerAccess(int $userId, int $serverId): bool
    {
        $user = User::getUserById($userId);
        $server = Server::getServerById($serverId);
        if (!$user || !$server) {
            return false;
        }

        return ServerGateway::canUserAccessServer($user['uuid'], $server['uuid']);
    }

    /**
     * Get user's file permissions for a specific server.
     *
     * @param int $userId The user ID
     * @param int $serverId The server ID
     *
     * @return array Array of permission strings
     */
    private function getUserFilePermissions(int $userId, int $serverId): array
    {
        // Get server details
        $server = Server::getServerById($serverId);
        if (!$server) {
            return [];
        }

        // Admins with server management permissions get full file access
        $user = User::getUserById($userId);
        if (
            $user && (
                PermissionHelper::hasPermission($user['uuid'], Permissions::ADMIN_SERVERS_VIEW)
                || PermissionHelper::hasPermission($user['uuid'], Permissions::ADMIN_SERVERS_EDIT)
                || PermissionHelper::hasPermission($user['uuid'], Permissions::ADMIN_SERVERS_DELETE)
            )
        ) {
            return [
                'file.read',
                'file.read-content',
                'file.create',
                'file.update',
                'file.delete',
            ];
        }

        // System servers have no owner or subusers; staff access is handled above.
        if (Server::isSystem($server)) {
            return [];
        }

        // Check if user is the owner
        if ($server['owner_id'] !== null && (int) $server['owner_id'] === $userId) {
            // Owner gets full permissions
            return [
                'file.read',
                'file.read-content',
                'file.create',
                'file.update',
                'file.delete',
            ];
        }

        // Subuser permissions mapping → SFTP file permissions
        $subuser = \App\Helpers\TeamAccess::effectiveSubuserRow($userId, $serverId);
        if ($subuser) {
            $rawPermissions = $subuser['permissions'] ?? '[]';
            $perms = is_array($rawPermissions) ? $rawPermissions : (json_decode($rawPermissions, true) ?: []);

            // Wildcard grants full access
            if (in_array('*', $perms, true)) {
                return [
                    'file.read',
                    'file.read-content',
                    'file.create',
                    'file.update',
                    'file.delete',
                ];
            }

            $result = [];
            // Current panel permissions (file.*)
            if (in_array('file.read', $perms, true)) {
                $result[] = 'file.read';
            }
            if (in_array('file.read-content', $perms, true)) {
                $result[] = 'file.read-content';
            }
            if (in_array('file.create', $perms, true)) {
                $result[] = 'file.create';
            }
            if (in_array('file.update', $perms, true)) {
                $result[] = 'file.update';
            }
            if (in_array('file.delete', $perms, true)) {
                $result[] = 'file.delete';
            }
            // Legacy permission names (files.*) for backward compatibility
            if (in_array('files.read', $perms, true) || in_array('files.download', $perms, true)) {
                $result[] = 'file.read';
                $result[] = 'file.read-content';
            }
            if (in_array('files.write', $perms, true) || in_array('files.upload', $perms, true)) {
                $result[] = 'file.create';
                $result[] = 'file.update';
            }
            if (in_array('files.delete', $perms, true)) {
                $result[] = 'file.delete';
            }

            // Default to read-only if no file-related permissions resolved
            if (empty($result)) {
                $result = ['file.read', 'file.read-content'];
            }

            return array_values(array_unique($result));
        }

        // Default for non-owners without subuser link: read-only
        return ['file.read', 'file.read-content'];
    }
}
