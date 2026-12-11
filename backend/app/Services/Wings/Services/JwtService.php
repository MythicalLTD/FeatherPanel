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

namespace App\Services\Wings\Services;

use App\Enums\NodeJwtScope;
use App\Services\Wings\Utils\TokenGenerator;

/**
 * JWT Service for Wings API.
 *
 * This service provides high-level methods for generating Wings-compatible JWT tokens
 * for different use cases like server control, WebSocket connections, and file operations.
 */
class JwtService
{
    private TokenGenerator $tokenGenerator;
    private string $panelUrl;
    private string $wingsUrl;
    private string $nodeSecret;

    /**
     * Create a new JWT service instance.
     *
     * @param string $nodeSecret The Wings node's secret key
     * @param string $panelUrl The panel's URL (issuer)
     * @param string $wingsUrl The Wings node's URL (audience)
     * @param int $expiration Token expiration time in seconds (default: 600 = 10 minutes)
     */
    public function __construct(
        string $nodeSecret,
        string $panelUrl = '',
        string $wingsUrl = '',
        int $expiration = 600,
    ) {
        $this->tokenGenerator = new TokenGenerator($nodeSecret, 'HS256', $expiration);
        $this->panelUrl = $panelUrl;
        $this->wingsUrl = $wingsUrl;
        $this->nodeSecret = $nodeSecret;
    }

    /**
     * Set the panel URL.
     */
    public function setPanelUrl(string $panelUrl): void
    {
        $this->panelUrl = $panelUrl;
    }

    /**
     * Get the panel URL.
     */
    public function getPanelUrl(): string
    {
        return $this->panelUrl;
    }

    /**
     * Set the Wings URL.
     */
    public function setWingsUrl(string $wingsUrl): void
    {
        $this->wingsUrl = $wingsUrl;
    }

    /**
     * Get the Wings URL.
     */
    public function getWingsUrl(): string
    {
        return $this->wingsUrl;
    }

    /**
     * Set the node secret.
     */
    public function setNodeSecret(string $nodeSecret): void
    {
        $this->nodeSecret = $nodeSecret;
        $this->tokenGenerator->setSecret($nodeSecret);
    }

    /**
     * Get the node secret.
     */
    public function getNodeSecret(): string
    {
        return $this->nodeSecret;
    }

    /**
     * Generate a JWT token for server control actions.
     *
     * @param string $serverUuid The server UUID
     * @param string $userUuid The user UUID
     * @param array $permissions The user's permissions
     * @param string $action The specific action (start, stop, restart, etc.)
     *
     * @throws \Exception
     *
     * @return string The JWT token
     */
    public function generateServerControlToken(
        string $serverUuid,
        string $userUuid,
        array $permissions,
        string $action = '',
    ): string {
        return $this->tokenGenerator->generateServerActionToken(
            $serverUuid,
            $userUuid,
            $permissions,
            $this->panelUrl,
            $this->wingsUrl,
            $action
        );
    }

    /**
     * Generate a JWT token for WebSocket connections.
     *
     * @param string $serverUuid The server UUID
     * @param string $userUuid The user UUID
     * @param array $permissions The user's permissions
     *
     * @throws \Exception
     *
     * @return string The JWT token
     */
    public function generateWebSocketToken(
        string $serverUuid,
        string $userUuid,
        array $permissions,
        array $additionalClaims = [],
    ): string {
        // Calagopus requires standard claims (iss/aud/sub/nbf) on websocket JWTs.
        // FeatherWings accepts them via jwt.Payload (optional issuer/audience).
        return $this->tokenGenerator->generateWingsApiToken(
            $serverUuid,
            $userUuid,
            $permissions,
            $this->panelUrl,
            $this->wingsUrl,
            array_merge(
                [
                    'scope' => NodeJwtScope::Websocket->value,
                ],
                $additionalClaims
            )
        );
    }

    /**
     * Generate a JWT token for backup operations.
     *
     * @param string $serverUuid The server UUID
     * @param string $userUuid The user UUID
     * @param array $permissions The user's permissions
     * @param string $backupUuid The backup UUID (if applicable)
     * @param string $operation The backup operation (create, download, restore, delete)
     *
     * @throws \Exception
     *
     * @return string The JWT token
     */
    public function generateBackupToken(
        string $serverUuid,
        string $userUuid,
        array $permissions,
        string $backupUuid = '',
        string $operation = '',
    ): string {
        return $this->tokenGenerator->generateBackupOperationToken(
            $serverUuid,
            $userUuid,
            $permissions,
            $this->panelUrl,
            $this->wingsUrl,
            $backupUuid,
            $operation
        );
    }

    /**
     * Generate a one-time JWT token for direct Wings file downloads.
     *
     * @param string $serverUuid The server UUID
     * @param string $userUuid The user UUID (required by Wings revocation checks)
     * @param string $filePath The file path on the server
     *
     * @throws \Exception
     *
     * @return string The JWT token
     */
    public function generateFileDownloadToken(string $serverUuid, string $userUuid, string $filePath, array $ignoredFiles = []): string
    {
        $claims = [
            'scope' => NodeJwtScope::FileDownload->value,
            'file_path' => $filePath,
        ];
        if ($ignoredFiles !== []) {
            $claims['ignored_files'] = array_values($ignoredFiles);
        }

        return $this->tokenGenerator->generateWingsApiToken(
            $serverUuid,
            $userUuid,
            [],
            $this->panelUrl,
            $this->wingsUrl,
            $claims
        );
    }

    /**
     * Generate a one-time JWT token for direct Wings file uploads.
     *
     * @param string $serverUuid The server UUID
     * @param string $userUuid The user UUID (required by Wings revocation checks)
     * @param string $uniqueId Unique request ID (one-time use on Wings)
     *
     * @throws \Exception
     *
     * @return string The JWT token
     */
    public function generateFileUploadToken(string $serverUuid, string $userUuid, string $uniqueId = '', array $ignoredFiles = []): string
    {
        $additionalClaims = [
            'scope' => NodeJwtScope::FileUpload->value,
        ];
        if ($uniqueId !== '') {
            $additionalClaims['unique_id'] = $uniqueId;
        }
        if ($ignoredFiles !== []) {
            $additionalClaims['ignored_files'] = array_values($ignoredFiles);
        }

        return $this->tokenGenerator->generateWingsApiToken(
            $serverUuid,
            $userUuid,
            [],
            $this->panelUrl,
            $this->wingsUrl,
            $additionalClaims
        );
    }

    /**
     * Generate a one-time JWT for downloading a directory as an archive (Calagopus).
     *
     * @param string $serverUuid The server UUID
     * @param string $userUuid The user UUID
     * @param string $directoryPath Directory path on the server
     *
     * @throws \Exception
     *
     * @return string The JWT token
     */
    public function generateDirectoryDownloadToken(string $serverUuid, string $userUuid, string $directoryPath, array $ignoredFiles = []): string
    {
        return $this->tokenGenerator->generateDirectoryDownloadToken(
            $serverUuid,
            $userUuid,
            $directoryPath,
            '',
            $this->panelUrl,
            $this->wingsUrl,
            $ignoredFiles
        );
    }

    /**
     * Build a signed Wings URL for directory download.
     */
    public function generateDirectoryDownloadUrl(string $serverUuid, string $userUuid, string $directoryPath, array $ignoredFiles = []): string
    {
        $token = $this->generateDirectoryDownloadToken($serverUuid, $userUuid, $directoryPath, $ignoredFiles);
        $baseUrl = rtrim($this->wingsUrl, '/');
        $encodedPath = urlencode($directoryPath);

        return "{$baseUrl}/download/directory?token={$token}&server={$serverUuid}&directory={$encodedPath}";
    }

    /**
     * Generate a JWT token for file operations.
     *
     * @param string $serverUuid The server UUID
     * @param string $userUuid The user UUID
     * @param array $permissions The user's permissions
     * @param string $operation The file operation (read, write, delete, upload, download)
     * @param string $filePath The file path (if applicable)
     *
     * @throws \Exception
     *
     * @return string The JWT token
     */
    public function generateFileOperationToken(
        string $serverUuid,
        string $userUuid,
        array $permissions,
        string $operation = '',
        string $filePath = '',
    ): string {
        $additionalClaims = [
            'type' => 'file',
        ];

        if (!empty($operation)) {
            $additionalClaims['operation'] = $operation;
        }

        if (!empty($filePath)) {
            $additionalClaims['file_path'] = $filePath;
        }

        return $this->tokenGenerator->generateWingsApiToken(
            $serverUuid,
            $userUuid,
            $permissions,
            $this->panelUrl,
            $this->wingsUrl,
            $additionalClaims
        );
    }

    /**
     * Generate a JWT token for Docker operations.
     *
     * @param string $serverUuid The server UUID
     * @param string $userUuid The user UUID
     * @param array $permissions The user's permissions
     * @param string $operation The Docker operation (rebuild, logs, etc.)
     *
     * @throws \Exception
     *
     * @return string The JWT token
     */
    public function generateDockerOperationToken(
        string $serverUuid,
        string $userUuid,
        array $permissions,
        string $operation = '',
    ): string {
        $additionalClaims = [
            'type' => 'docker',
        ];

        if (!empty($operation)) {
            $additionalClaims['operation'] = $operation;
        }

        return $this->tokenGenerator->generateWingsApiToken(
            $serverUuid,
            $userUuid,
            $permissions,
            $this->panelUrl,
            $this->wingsUrl,
            $additionalClaims
        );
    }

    /**
     * Generate a JWT token for system operations.
     *
     * @param string $serverUuid The server UUID
     * @param string $userUuid The user UUID
     * @param array $permissions The user's permissions
     * @param string $operation The system operation (logs, resources, etc.)
     *
     * @throws \Exception
     *
     * @return string The JWT token
     */
    public function generateSystemOperationToken(
        string $serverUuid,
        string $userUuid,
        array $permissions,
        string $operation = '',
    ): string {
        $additionalClaims = [
            'type' => 'system',
        ];

        if (!empty($operation)) {
            $additionalClaims['operation'] = $operation;
        }

        return $this->tokenGenerator->generateWingsApiToken(
            $serverUuid,
            $userUuid,
            $permissions,
            $this->panelUrl,
            $this->wingsUrl,
            $additionalClaims
        );
    }

    /**
     * Generate a generic Wings API token.
     *
     * @param string $serverUuid The server UUID
     * @param string $userUuid The user UUID
     * @param array $permissions The user's permissions
     * @param array $additionalClaims Additional claims to include
     *
     * @throws \Exception
     *
     * @return string The JWT token
     */
    public function generateApiToken(
        string $serverUuid,
        string $userUuid,
        array $permissions,
        array $additionalClaims = [],
    ): string {
        return $this->tokenGenerator->generateWingsApiToken(
            $serverUuid,
            $userUuid,
            $permissions,
            $this->panelUrl,
            $this->wingsUrl,
            $additionalClaims
        );
    }

    /**
     * Get the underlying token generator instance.
     */
    public function getTokenGenerator(): TokenGenerator
    {
        return $this->tokenGenerator;
    }

    /**
     * Validate a JWT token.
     *
     * @param string $token The JWT token to validate
     *
     * @throws \Exception
     *
     * @return array The decoded token payload
     */
    public function validateToken(string $token): array
    {
        return $this->tokenGenerator->decodeToken($token);
    }

    /**
     * Check if a token is expired.
     *
     * @param string $token The JWT token to check
     *
     * @return bool True if expired, false otherwise
     */
    public function isTokenExpired(string $token): bool
    {
        return $this->tokenGenerator->isTokenExpired($token);
    }

    /**
     * Get token expiration time.
     *
     * @param string $token The JWT token
     *
     * @return int|null The expiration timestamp or null if not found
     */
    public function getTokenExpiration(string $token): ?int
    {
        return $this->tokenGenerator->getTokenExpiration($token);
    }

    /**
     * Generate a JWT token for server transfer operations.
     *
     * @param string $serverUuid The destination server UUID (used as subject)
     * @param string $userUuid The user UUID initiating the transfer
     * @param array $permissions The user's permissions
     *
     * @throws \Exception
     *
     * @return string The JWT token
     */
    public function generateTransferToken(
        string $serverUuid,
        string $userUuid,
        array $permissions,
    ): string {
        $additionalClaims = [
            'type' => 'transfer',
            'server_uuid' => $serverUuid,
            'scope' => NodeJwtScope::ServerTransfer->value,
        ];

        return $this->tokenGenerator->generateWingsApiToken(
            $serverUuid,
            $userUuid,
            $permissions,
            $this->panelUrl,
            $this->wingsUrl,
            $additionalClaims
        );
    }

    /**
     * Generate a token accepted by the Calagopus cross-node file transfer receiver.
     */
    public function generateFileTransferToken(
        string $destinationServerUuid,
        string $userUuid,
        string $root,
        string $destinationPath,
    ): string {
        return $this->tokenGenerator->generateWingsApiToken(
            $destinationServerUuid,
            $userUuid,
            [],
            $this->panelUrl,
            $this->wingsUrl,
            [
                'scope' => NodeJwtScope::ServerTransfer->value,
                'server' => $destinationServerUuid,
                'root' => $root,
                'destination_path' => $destinationPath,
            ]
        );
    }
}
