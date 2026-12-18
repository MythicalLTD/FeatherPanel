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

namespace App\Controllers\Admin;

use App\Chat\Activity;
use App\Chat\SpellGitEntry;
use App\Helpers\ApiResponse;
use App\Chat\SpellGitRepository;
use App\CloudFlare\CloudFlareRealIP;
use App\Services\Spells\SpellGitSync;
use App\Services\Spells\SpellGitImporter;
use App\Services\Spells\SpellVersionService;
use Symfony\Component\HttpFoundation\Request;
use App\Services\Spells\SpellGitSyncException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Admin API for custom Git repositories with eggs/spells. Credentials are write-only.
 */
class SpellGitRepositoriesController
{
    private const MAX_IMPORT_BATCH = 50;

    public function index(Request $request): Response
    {
        $repositories = array_map(static function (array $row): array {
            return SpellGitRepository::toPublic($row) + ['egg_count' => SpellGitEntry::countForRepository((int) $row['id'])];
        }, SpellGitRepository::all());

        return ApiResponse::success(['repositories' => $repositories, 'local_allowed' => SpellGitSync::localAllowed()], 'Git repositories fetched successfully');
    }

    public function show(Request $request, int $id): Response
    {
        $row = SpellGitRepository::getById($id);
        if (!$row) {
            return ApiResponse::error('Git repository not found', 'SPELL_GIT_REPOSITORY_NOT_FOUND', 404);
        }

        return ApiResponse::success(['repository' => SpellGitRepository::toPublic($row) + ['egg_count' => SpellGitEntry::countForRepository($id)]], 'Git repository fetched successfully');
    }

    public function create(Request $request): Response
    {
        $body = json_decode($request->getContent(), true);
        if (!is_array($body)) {
            return ApiResponse::error('Invalid JSON in request body', 'INVALID_JSON', 400);
        }
        [$data, $error] = self::normalize($body, null);
        if ($error !== null) {
            return $error;
        }
        $id = SpellGitRepository::create($data);
        if ($id === false) {
            return ApiResponse::error('Failed to create Git repository', 'SPELL_GIT_REPOSITORY_CREATE_FAILED', 500);
        }
        self::log($request, 'create_spell_git_repository', 'Added spell Git repository: ' . $data['name']);

        return ApiResponse::success(['repository' => SpellGitRepository::toPublic((array) SpellGitRepository::getById($id)) + ['egg_count' => 0]], 'Git repository created successfully', 201);
    }

    public function update(Request $request, int $id): Response
    {
        $existing = SpellGitRepository::getById($id);
        if (!$existing) {
            return ApiResponse::error('Git repository not found', 'SPELL_GIT_REPOSITORY_NOT_FOUND', 404);
        }
        $body = json_decode($request->getContent(), true);
        if (!is_array($body)) {
            return ApiResponse::error('Invalid JSON in request body', 'INVALID_JSON', 400);
        }
        [$data, $error] = self::normalize($body, $existing);
        if ($error !== null) {
            return $error;
        }
        if (!SpellGitRepository::update($id, $data)) {
            return ApiResponse::error('Failed to update Git repository', 'SPELL_GIT_REPOSITORY_UPDATE_FAILED', 500);
        }
        $row = (array) SpellGitRepository::getById($id);
        self::log($request, 'update_spell_git_repository', 'Updated spell Git repository: ' . $row['name']);

        return ApiResponse::success(['repository' => SpellGitRepository::toPublic($row) + ['egg_count' => SpellGitEntry::countForRepository($id)]], 'Git repository updated successfully');
    }

    public function delete(Request $request, int $id): Response
    {
        $existing = SpellGitRepository::getById($id);
        if (!$existing) {
            return ApiResponse::error('Git repository not found', 'SPELL_GIT_REPOSITORY_NOT_FOUND', 404);
        }
        if (!SpellGitRepository::delete($id)) {
            return ApiResponse::error('Failed to delete Git repository', 'SPELL_GIT_REPOSITORY_DELETE_FAILED', 500);
        }
        @unlink(SpellGitSync::baseDir() . '/' . preg_replace('/[^a-f0-9-]/', '', (string) $existing['uuid']) . '.known_hosts');
        self::log($request, 'delete_spell_git_repository', 'Removed spell Git repository: ' . $existing['name']);

        return ApiResponse::success([], 'Git repository deleted successfully');
    }

    public function sync(Request $request, int $id): Response
    {
        $row = SpellGitRepository::getById($id);
        if (!$row) {
            return ApiResponse::error('Git repository not found', 'SPELL_GIT_REPOSITORY_NOT_FOUND', 404);
        }
        $result = SpellGitSync::syncRepository($row);
        self::log($request, 'sync_spell_git_repository', 'Synced spell Git repository: ' . $row['name'] . ' (' . $result['status'] . ')');
        $repository = SpellGitRepository::toPublic((array) SpellGitRepository::getById($id)) + ['egg_count' => SpellGitEntry::countForRepository($id)];
        if ($result['status'] !== SpellGitRepository::STATUS_OK) {
            return ApiResponse::error((string) $result['error'], 'SPELL_GIT_SYNC_FAILED', 422, ['repository' => $repository]);
        }

        return ApiResponse::success(['repository' => $repository, 'result' => $result], 'Git repository synced successfully');
    }

    public function eggs(Request $request, int $id): Response
    {
        $row = SpellGitRepository::getById($id);
        if (!$row) {
            return ApiResponse::error('Git repository not found', 'SPELL_GIT_REPOSITORY_NOT_FOUND', 404);
        }

        return ApiResponse::success([
            'repository' => SpellGitRepository::toPublic($row) + ['egg_count' => SpellGitEntry::countForRepository($id)],
            'eggs' => SpellGitSync::describeEntries($id),
        ], 'Eggs fetched successfully');
    }

    public function import(Request $request, int $id): Response
    {
        $row = SpellGitRepository::getById($id);
        if (!$row) {
            return ApiResponse::error('Git repository not found', 'SPELL_GIT_REPOSITORY_NOT_FOUND', 404);
        }
        $body = json_decode($request->getContent(), true);
        if (!is_array($body)) {
            return ApiResponse::error('Invalid JSON in request body', 'INVALID_JSON', 400);
        }
        $entryIds = is_array($body['entry_ids'] ?? null) ? array_values(array_unique(array_map('intval', $body['entry_ids']))) : [];
        $entryIds = array_values(array_filter($entryIds, static fn (int $v): bool => $v > 0));
        if ($entryIds === [] || count($entryIds) > self::MAX_IMPORT_BATCH) {
            return ApiResponse::error('Select between 1 and ' . self::MAX_IMPORT_BATCH . ' eggs to import', 'INVALID_ENTRY_IDS', 400);
        }
        $realmId = is_numeric($body['realm_id'] ?? null) ? (int) $body['realm_id'] : 0;
        $mode = ($body['mode'] ?? SpellGitImporter::MODE_AUTO) === SpellGitImporter::MODE_CREATE ? SpellGitImporter::MODE_CREATE : SpellGitImporter::MODE_AUTO;
        $options = [
            'removed_variables' => ($body['removed_variables'] ?? '') === SpellVersionService::REMOVED_DELETE ? SpellVersionService::REMOVED_DELETE : SpellVersionService::REMOVED_KEEP,
            'notify_servers' => !empty($body['notify_servers']),
        ];
        $admin = $request->attributes->get('user');

        $results = [];
        $failed = 0;
        foreach ($entryIds as $entryId) {
            $entry = SpellGitEntry::getById($entryId);
            if (!$entry || (int) $entry['repository_id'] !== $id) {
                $results[] = ['entry_id' => $entryId, 'action' => 'failed', 'error' => 'Egg not found in this repository', 'error_code' => 'SPELL_GIT_ENTRY_NOT_FOUND'];
                ++$failed;
                continue;
            }
            try {
                $results[] = SpellGitImporter::import($row, $entry, $realmId, $mode, $options, $admin['uuid'] ?? null);
            } catch (SpellGitSyncException $e) {
                $results[] = ['entry_id' => $entryId, 'action' => 'failed', 'error' => $e->getMessage(), 'error_code' => $e->getErrorCode()];
                ++$failed;
            } catch (\Throwable $e) {
                $results[] = ['entry_id' => $entryId, 'action' => 'failed', 'error' => 'Import failed', 'error_code' => 'IMPORT_FAILED'];
                ++$failed;
            }
        }
        $done = count($results) - $failed;
        self::log($request, 'import_spell_git_repository', 'Imported ' . $done . ' egg(s) from spell Git repository: ' . $row['name']);

        if ($done === 0) {
            return ApiResponse::error((string) ($results[0]['error'] ?? 'Import failed'), (string) ($results[0]['error_code'] ?? 'IMPORT_FAILED'), 422, ['results' => $results]);
        }

        return ApiResponse::success(['results' => $results, 'eggs' => SpellGitSync::describeEntries($id)], 'Eggs imported successfully');
    }

    /**
     * Validate input. $existing is null when creating. Secrets left empty on update are kept.
     *
     * @param array<string, mixed> $body
     * @param array<string, mixed>|null $existing
     *
     * @return array{0: array<string, mixed>, 1: Response|null}
     */
    public static function normalize(array $body, ?array $existing): array
    {
        $fail = static fn (string $message, string $code): array => [[], ApiResponse::error($message, $code, 400)];
        $creating = $existing === null;
        $data = [];

        if ($creating || array_key_exists('name', $body)) {
            $name = is_string($body['name'] ?? null) ? trim($body['name']) : '';
            if ($name === '' || mb_strlen($name) > 191) {
                return $fail('Name is required and must be at most 191 characters', 'INVALID_NAME');
            }
            $data['name'] = $name;
        }
        if (array_key_exists('description', $body)) {
            $description = is_string($body['description']) ? trim($body['description']) : '';
            if (mb_strlen($description) > 2000) {
                return $fail('Description must be at most 2000 characters', 'INVALID_DESCRIPTION');
            }
            $data['description'] = $description === '' ? null : $description;
        }

        $authType = array_key_exists('auth_type', $body) ? $body['auth_type'] : ($existing['auth_type'] ?? SpellGitRepository::AUTH_NONE);
        if (!is_string($authType) || !in_array($authType, SpellGitRepository::AUTH_TYPES, true)) {
            return $fail('Choose a valid authentication type', 'INVALID_AUTH_TYPE');
        }
        $data['auth_type'] = $authType;

        $url = array_key_exists('git_url', $body) ? $body['git_url'] : ($existing['git_url'] ?? '');
        $url = is_string($url) ? trim($url) : '';
        $urlChanged = $creating || $url !== (string) ($existing['git_url'] ?? '') || $authType !== ($existing['auth_type'] ?? null);
        $urlError = SpellGitSync::validateUrl($url, $authType, $urlChanged);
        if ($urlError !== null) {
            return $fail($urlError, 'SPELL_GIT_INVALID_URL');
        }
        $data['git_url'] = $url;

        if ($creating || array_key_exists('branch', $body)) {
            $branch = is_string($body['branch'] ?? null) && trim($body['branch']) !== '' ? trim($body['branch']) : 'main';
            if (!SpellGitSync::validBranch($branch)) {
                return $fail('Enter a valid branch name', 'SPELL_GIT_INVALID_BRANCH');
            }
            $data['branch'] = $branch;
        }

        if ($creating || array_key_exists('auto_sync', $body)) {
            $data['auto_sync'] = filter_var($body['auto_sync'] ?? false, FILTER_VALIDATE_BOOLEAN);
        }
        if ($creating || array_key_exists('sync_interval_minutes', $body)) {
            $interval = $body['sync_interval_minutes'] ?? 60;
            if (!is_numeric($interval) || (int) $interval < 5 || (int) $interval > 10080) {
                return $fail('Sync interval must be between 5 and 10080 minutes', 'INVALID_SYNC_INTERVAL');
            }
            $data['sync_interval_minutes'] = (int) $interval;
        }

        // Credentials
        $hasSecret = !$creating && !empty($existing['auth_secret_encrypted']);
        $secret = is_string($body['auth_secret'] ?? null) ? $body['auth_secret'] : '';
        $username = array_key_exists('auth_username', $body) ? (is_string($body['auth_username']) ? trim($body['auth_username']) : '') : null;
        if ($authType === SpellGitRepository::AUTH_NONE) {
            $data['auth_username'] = null;
            $data['auth_secret'] = null;
        } else {
            if ($authType !== ($existing['auth_type'] ?? null) && $secret === '') {
                return $fail('Enter the credentials for this authentication type', 'SPELL_GIT_MISSING_CREDENTIALS');
            }
            if ($secret === '' && !$hasSecret) {
                return $fail('Enter the credentials for this authentication type', 'SPELL_GIT_MISSING_CREDENTIALS');
            }
            if ($secret !== '') {
                if (strlen($secret) > 16384) {
                    return $fail('The credential is too long', 'INVALID_AUTH_SECRET');
                }
                if ($authType === SpellGitRepository::AUTH_SSH_KEY && !preg_match('/-----BEGIN [A-Z ]*PRIVATE KEY-----/', $secret)) {
                    return $fail('Paste a private key in OpenSSH or PEM format', 'INVALID_SSH_KEY');
                }
                $data['auth_secret'] = $authType === SpellGitRepository::AUTH_SSH_KEY ? trim(str_replace("\r\n", "\n", $secret)) . "\n" : trim($secret);
            }
            if ($authType === SpellGitRepository::AUTH_SSH_KEY) {
                $data['auth_username'] = null;
            } elseif ($username !== null) {
                if (mb_strlen($username) > 191 || preg_match('/[\s:]/', $username)) {
                    return $fail('Enter a valid username', 'INVALID_AUTH_USERNAME');
                }
                $data['auth_username'] = $username === '' ? null : $username;
            }
            if ($authType === SpellGitRepository::AUTH_HTTP_BASIC) {
                $effectiveUser = $data['auth_username'] ?? ($username === null ? SpellGitRepository::credentials((array) $existing)['username'] : null);
                if ($effectiveUser === null || $effectiveUser === '') {
                    return $fail('HTTP basic authentication needs a username', 'SPELL_GIT_MISSING_CREDENTIALS');
                }
            }
        }

        if ($creating || array_key_exists('ssh_host_key', $body)) {
            $hostKey = is_string($body['ssh_host_key'] ?? null) ? trim(str_replace("\r\n", "\n", $body['ssh_host_key'])) : '';
            if ($hostKey !== '') {
                if (strlen($hostKey) > 8192) {
                    return $fail('The pinned host key is too long', 'INVALID_SSH_HOST_KEY');
                }
                foreach (explode("\n", $hostKey) as $line) {
                    $line = trim($line);
                    if ($line === '' || str_starts_with($line, '#')) {
                        continue;
                    }
                    if (!preg_match('#^\S+\s+(ssh-(rsa|ed25519|dss)|ecdsa-sha2-nistp(256|384|521)|sk-\S+)\s+[A-Za-z0-9+/=]+(\s.*)?$#', $line)) {
                        return $fail('The pinned host key must be in known_hosts format: host key-type key', 'INVALID_SSH_HOST_KEY');
                    }
                }
            }
            $data['ssh_host_key'] = $hostKey === '' ? null : $hostKey;
        }

        return [$data, null];
    }

    private static function log(Request $request, string $name, string $context): void
    {
        $admin = $request->attributes->get('user');
        // Activity rows require a user, so skip logging when there is no authenticated user.
        if (!is_array($admin) || !isset($admin['uuid']) || !is_string($admin['uuid']) || $admin['uuid'] === '') {
            return;
        }
        Activity::createActivity([
            'user_uuid' => $admin['uuid'],
            'name' => $name,
            'context' => $context,
            'ip_address' => CloudFlareRealIP::getRealIP(),
        ]);
    }
}
