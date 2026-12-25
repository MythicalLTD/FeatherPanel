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

namespace App\Chat;

use App\App;
use App\Helpers\AvatarHelper;
use App\Helpers\Impersonation;
use App\Config\ConfigInterface;

/**
 * User service/model for CRUD operations on the featherpanel_users table.
 */
class User
{
    /**
     * Columns that hold secrets (password hash, session token, TOTP secret, one-time codes,
     * third-party access tokens) and must never be returned to API clients.
     *
     * @var string[]
     */
    public const SENSITIVE_FIELDS = [
        'password',
        'remember_token',
        'two_fa_key',
        'mail_verify',
        'email_login_code',
        'account_deletion_otp',
        'discord_oauth2_access_token',
    ];
    /**
     * @var string The users table name
     */
    private static string $table = 'featherpanel_users';

    private static ?array $columnsCache = null;

    /**
     * Get the name of the table.
     */
    public static function getTableName(): string
    {
        return self::$table;
    }

    /**
     * Create a new user.
     *
     * @param array $data Associative array of user fields (must include required fields)
     *
     * @return int|false The new user's ID or false on failure
     */
    public static function createUser(array $data, bool $skipEmailValidation = false): int | false
    {
        // Required fields for user creation
        $required = [
            'username',
            'first_name',
            'last_name',
            'email',
            'password',
            'uuid',
        ];

        $columns = self::getColumns();
        $columns = array_map(fn ($c) => $c['Field'], $columns);
        $missing = array_diff($required, $columns);
        if (!empty($missing)) {
            return false;
        }

        foreach ($required as $field) {
            if (!isset($data[$field]) || !is_string($data[$field]) || trim($data[$field]) === '') {
                return false;
            }
        }
        if ($skipEmailValidation) {
            // Email validation
            if (!filter_var($data['email'], FILTER_VALIDATE_EMAIL)) {
                return false;
            }
        }
        // UUID validation (basic)
        if (!preg_match('/^[a-f0-9\-]{36}$/i', $data['uuid'])) {
            return false;
        }

        // Build explicit fields and insert arrays (same pattern as Location.php)
        $fields = ['username', 'first_name', 'last_name', 'email', 'password', 'uuid'];
        $insert = [];
        foreach ($fields as $field) {
            $insert[$field] = $data[$field] ?? null;
        }

        // remember_token has no DB default always generate one if not supplied
        $fields[] = 'remember_token';
        $insert['remember_token'] = $data['remember_token'] ?? self::generateAccountToken();

        // Add optional fields if provided
        $optionalFields = [
            'role_id',
            'avatar',
            'first_ip',
            'last_ip',
            'banned',
            'two_fa_enabled',
            'two_fa_key',
            'external_id',
            'ticket_signature',
            'oidc_provider',
            'oidc_subject',
            'oidc_email',
            'ldap_provider_uuid',
            'ldap_dn',
            'mail_verify',
        ];
        foreach ($optionalFields as $field) {
            if (isset($data[$field])) {
                $insert[$field] = $data[$field];
                $fields[] = $field;
            }
        }

        // Without an explicit role the account gets the default registration role
        // (never a hard-coded id: the seeded roles may have been deleted).
        if (!isset($insert['role_id']) || (int) $insert['role_id'] <= 0) {
            $defaultRoleId = \App\Helpers\RoleSafeguards::defaultRegistrationRoleId();
            if ($defaultRoleId !== null) {
                if (!in_array('role_id', $fields, true)) {
                    $fields[] = 'role_id';
                }
                $insert['role_id'] = $defaultRoleId;
            }
        }

        // Handle optional ID for migrations (EXACT same pattern as Location.php)
        // NOTE: ID 1 is reserved for the main user and should be skipped
        $hasId = false;
        if (isset($data['id'])) {
            // Accept both int and numeric string IDs
            if (is_int($data['id']) || (is_string($data['id']) && ctype_digit((string) $data['id']))) {
                $idValue = (int) $data['id'];
                // Skip ID 1 (reserved for main user)
                if ($idValue > 1 && $idValue > 0) {
                    $insert['id'] = $idValue;
                    $fields[] = 'id';
                    $hasId = true;
                }
            }
        }

        $pdo = Database::getPdoConnection();
        $fieldList = '`' . implode('`, `', $fields) . '`';
        $placeholders = ':' . implode(', :', $fields);
        $sql = 'INSERT INTO ' . self::$table . ' (' . $fieldList . ') VALUES (' . $placeholders . ')';
        $stmt = $pdo->prepare($sql);
        if ($stmt->execute($insert)) {
            return $hasId ? $insert['id'] : (int) $pdo->lastInsertId();
        }

        return false;
    }

    /**
     * Fetch a user by ID.
     */
    public static function getUserById(?int $id): ?array
    {
        // System servers have no owner (owner_id NULL): callers may pass that straight through.
        if ($id === null || $id <= 0) {
            return null;
        }
        $pdo = Database::getPdoConnection();
        $stmt = $pdo->prepare('SELECT * FROM ' . self::$table . ' WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $id]);

        return AvatarHelper::enrichUser($stmt->fetch(\PDO::FETCH_ASSOC) ?: null);
    }

    /**
     * Fetch users by IDs, keyed by id (one query instead of one per row).
     *
     * @param int[] $ids
     *
     * @return array<int, array>
     */
    public static function getUsersByIds(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return [];
        }

        $pdo = Database::getPdoConnection();
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $pdo->prepare('SELECT * FROM ' . self::$table . ' WHERE id IN (' . $placeholders . ')');
        $stmt->execute($ids);

        $map = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $map[(int) $row['id']] = AvatarHelper::enrichUser($row);
        }

        return $map;
    }

    /**
     * Fetch a user by email.
     */
    public static function getUserByEmail(string $email): ?array
    {
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return null;
        }
        $pdo = Database::getPdoConnection();
        $stmt = $pdo->prepare('SELECT * FROM ' . self::$table . ' WHERE email = :email LIMIT 1');
        $stmt->execute(['email' => $email]);

        return AvatarHelper::enrichUser($stmt->fetch(\PDO::FETCH_ASSOC) ?: null);
    }

    /**
     * Get all users (optionally including deleted).
     */
    public static function getAllUsers(bool $includeDeleted = false): array
    {
        $pdo = Database::getPdoConnection();
        $sql = 'SELECT * FROM ' . self::$table;
        if (!$includeDeleted) {
            $sql .= " WHERE deleted = 'false'";
        }
        $stmt = $pdo->query($sql);

        return AvatarHelper::enrichUsers($stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * Get active (non-deleted, non-banned) users for the given role IDs.
     *
     * @param int[] $roleIds
     *
     * @return array<int, array>
     */
    public static function getActiveUsersByRoleIds(array $roleIds): array
    {
        $roleIds = array_values(array_filter(array_map(static fn ($id) => (int) $id, $roleIds), static fn (int $id) => $id > 0));
        if ($roleIds === []) {
            return [];
        }

        $pdo = Database::getPdoConnection();
        $placeholders = implode(',', array_fill(0, count($roleIds), '?'));
        $sql = 'SELECT uuid, email, first_name, last_name, username, role_id FROM ' . self::$table
            . " WHERE role_id IN ($placeholders) AND deleted = 'false' AND banned = 'false'";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($roleIds);

        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * Search users with pagination, filtering, and field selection.
     *
     * @param int $page Page number (1-based)
     * @param int $limit Number of results per page
     * @param string $search Search term for username/email (optional)
     * @param bool $includeDeleted Include deleted users (default: false)
     * @param array $fields Fields to select (e.g. ['username', 'email']) (default: all)
     * @param string $sortBy Field to sort by (default: 'id')
     * @param string $sortOrder 'ASC' or 'DESC' (default: 'ASC')
     */
    public static function searchUsers(
        int $page = 1,
        int $limit = 10,
        string $search = '',
        bool $includeDeleted = false,
        array $fields = [],
        string $sortBy = 'id',
        string $sortOrder = 'ASC',
        ?int $roleId = null,
        ?bool $banned = null,
        ?int $userId = null,
        ?string $uuid = null,
        ?string $externalId = null,
        ?string $ip = null,
        ?bool $emailVerified = null,
    ): array {
        $pdo = Database::getPdoConnection();

        if (empty($fields)) {
            $selectFields = '*';
        } else {
            $selectFields = implode(', ', $fields);
        }

        $sql = "SELECT $selectFields FROM " . self::$table;
        $where = [];
        $params = [];

        if (!$includeDeleted) {
            $where[] = "deleted = 'false'";
        }

        if (!empty($search)) {
            $where[] =
                '(username LIKE :search OR email LIKE :search OR first_name LIKE :search OR last_name LIKE :search OR uuid LIKE :search OR external_id LIKE :search OR CAST(id AS CHAR) LIKE :search)';
            $params['search'] = '%' . $search . '%';
        }

        if ($roleId !== null) {
            $where[] = 'role_id = :role_id';
            $params['role_id'] = $roleId;
        }

        if ($banned !== null) {
            $where[] = 'banned = :banned';
            $params['banned'] = $banned ? 'true' : 'false';
        }

        if ($userId !== null) {
            $where[] = 'id = :user_id';
            $params['user_id'] = $userId;
        }

        if ($uuid !== null && $uuid !== '') {
            $where[] = 'uuid = :uuid';
            $params['uuid'] = $uuid;
        }

        if ($externalId !== null && $externalId !== '') {
            $where[] = 'external_id = :external_id';
            $params['external_id'] = $externalId;
        }

        if ($ip !== null && $ip !== '') {
            $where[] = '(last_ip LIKE :ip OR first_ip LIKE :ip)';
            $params['ip'] = '%' . $ip . '%';
        }

        if ($emailVerified === true) {
            $where[] = "(mail_verify IS NULL OR mail_verify = '')";
        } elseif ($emailVerified === false) {
            $where[] = "(mail_verify IS NOT NULL AND mail_verify != '')";
        }

        if (!empty($where)) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }

        // Security: only known columns may reach the ORDER BY clause.
        if (!in_array($sortBy, ['id', 'username', 'email', 'last_seen', 'first_seen'], true)) {
            $sortBy = 'id';
        }
        $sortOrder = strtoupper($sortOrder) === 'DESC' ? 'DESC' : 'ASC';

        $sql .= " ORDER BY $sortBy $sortOrder";
        $offset = max(0, ($page - 1) * $limit);
        $sql .= ' LIMIT :limit OFFSET :offset';

        $stmt = $pdo->prepare($sql);

        // Bind parameters
        foreach ($params as $key => $value) {
            $stmt->bindValue(':' . $key, $value, \PDO::PARAM_STR);
        }
        $stmt->bindValue(':limit', (int) $limit, \PDO::PARAM_INT);
        $stmt->bindValue(':offset', (int) $offset, \PDO::PARAM_INT);

        $stmt->execute();

        return AvatarHelper::enrichUsers($stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * Update a user by ID.
     */
    public static function updateUser(string $uuid, array $data, ?\PDOException &$error = null): bool
    {
        if (array_key_exists('role_id', $data)) {
            \App\Helpers\PermissionHelper::forgetUser($uuid);
        }
        try {
            if (empty($data)) {
                App::getInstance(true)->getLogger()->error('No data to update');

                return false;
            }
            // Prevent updating primary key/id
            if (isset($data['uuid'])) {
                unset($data['uuid']);
            }
            if (isset($data['id'])) {
                unset($data['id']);
            }

            $columns = self::getColumns();
            $columns = array_map(fn ($c) => $c['Field'], $columns);
            // A password chosen by the user counts as a login method again (SSO only accounts start without one).
            if (array_key_exists('password', $data) && !array_key_exists('password_set', $data) && in_array('password_set', $columns, true)) {
                $data['password_set'] = 'true';
            }
            // Plugins may lift a ban by flipping the flag only: its end date must not apply to a later ban.
            if (in_array($data['banned'] ?? null, ['false', false], true) && in_array('ban_expires_at', $columns, true)) {
                $data['ban_expires_at'] = null;
            }
            $missing = array_diff(array_keys($data), $columns);
            if (!empty($missing)) {
                App::getInstance(true)->getLogger()->error('Invalid fields: ' . implode(', ', $missing));

                return false;
            }
            $pdo = Database::getPdoConnection();
            $fields = array_keys($data);
            if (empty($fields)) {
                App::getInstance(true)->getLogger()->error('No fields to update');

                return false;
            }
            $set = implode(', ', array_map(fn ($f) => "`$f` = :$f", $fields));
            $sql = 'UPDATE ' . self::$table . ' SET ' . $set . ' WHERE uuid = :uuid';
            $stmt = $pdo->prepare($sql);
            $data['uuid'] = $uuid;

            return $stmt->execute($data);
        } catch (\PDOException $e) {
            $error = $e;
            App::getInstance(true)->getLogger()->error('Failed to update user: ' . $e->getMessage());

            return false;
        }
    }

    /**
     * Soft-delete a user (mark as deleted).
     */
    public static function softDeleteUser(int $id): bool
    {
        if ($id <= 0) {
            return false;
        }
        $pdo = Database::getPdoConnection();
        $sql = 'UPDATE ' . self::$table . " SET deleted = 'true' WHERE id = :id";
        $stmt = $pdo->prepare($sql);

        return $stmt->execute(['id' => $id]);
    }

    /**
     * Hard-delete a user (permanently remove).
     */
    public static function hardDeleteUser(int $id): bool
    {
        if ($id <= 0) {
            return false;
        }
        $pdo = Database::getPdoConnection();
        $uuidStmt = $pdo->prepare('SELECT uuid FROM ' . self::$table . ' WHERE id = :id LIMIT 1');
        $uuidStmt->execute(['id' => $id]);
        $uuid = $uuidStmt->fetchColumn();
        $sql = 'DELETE FROM ' . self::$table . ' WHERE id = :id';
        $stmt = $pdo->prepare($sql);
        $success = $stmt->execute(['id' => $id]);
        if ($success && is_string($uuid) && $uuid !== '') {
            $policyDelete = $pdo->prepare("DELETE FROM featherpanel_node_visibility_policies WHERE subject_type = 'user' AND subject_id = :subject_id");
            $policyDelete->execute(['subject_id' => $uuid]);
        }

        return $success;
    }

    /**
     * Restore a soft-deleted user.
     */
    public static function restoreUser(int $id): bool
    {
        if ($id <= 0) {
            return false;
        }
        $pdo = Database::getPdoConnection();
        $sql = 'UPDATE ' . self::$table . " SET deleted = 'false' WHERE id = :id";
        $stmt = $pdo->prepare($sql);

        return $stmt->execute(['id' => $id]);
    }

    /**
     * Get a user by its username.
     */
    public static function getUserByUsername(string $username): ?array
    {
        $pdo = Database::getPdoConnection();
        $stmt = $pdo->prepare('SELECT * FROM ' . self::$table . ' WHERE username = :username LIMIT 1');
        $stmt->execute(['username' => $username]);

        return AvatarHelper::enrichUser($stmt->fetch(\PDO::FETCH_ASSOC) ?: null);
    }

    /**
     * Get a user by its uuid.
     */
    public static function getUserByUuid(string $uuid): ?array
    {
        $pdo = Database::getPdoConnection();
        $stmt = $pdo->prepare('SELECT * FROM ' . self::$table . ' WHERE uuid = :uuid LIMIT 1');
        $stmt->execute(['uuid' => $uuid]);

        return AvatarHelper::enrichUser($stmt->fetch(\PDO::FETCH_ASSOC) ?: null);
    }

    /**
     * Get a user by its mail verify.
     */
    public static function getUserByMailVerify(string $mailVerify): ?array
    {
        $pdo = Database::getPdoConnection();
        $stmt = $pdo->prepare('SELECT * FROM ' . self::$table . ' WHERE mail_verify = :mail_verify LIMIT 1');
        $stmt->execute(['mail_verify' => $mailVerify]);

        return AvatarHelper::enrichUser($stmt->fetch(\PDO::FETCH_ASSOC) ?: null);
    }

    public static function getUserByExternalId(string $externalId): ?array
    {
        $pdo = Database::getPdoConnection();
        $stmt = $pdo->prepare('SELECT * FROM ' . self::$table . ' WHERE external_id = :external_id LIMIT 1');
        $stmt->execute(['external_id' => $externalId]);

        return AvatarHelper::enrichUser($stmt->fetch(\PDO::FETCH_ASSOC) ?: null);
    }

    /**
     * Get a user by LDAP provider UUID and DN.
     */
    public static function getUserByLdapProviderAndDn(string $providerUuid, string $dn): ?array
    {
        $pdo = Database::getPdoConnection();
        $stmt = $pdo->prepare('SELECT * FROM ' . self::$table . ' WHERE ldap_provider_uuid = :provider_uuid AND ldap_dn = :dn LIMIT 1');
        $stmt->execute(['provider_uuid' => $providerUuid, 'dn' => $dn]);

        return AvatarHelper::enrichUser($stmt->fetch(\PDO::FETCH_ASSOC) ?: null);
    }

    /**
     * Get a user by its remember token.
     */
    public static function getUserByRememberToken(string $rememberToken): ?array
    {
        if (UserSession::isSessionToken($rememberToken)) {
            return self::getUserBySessionToken($rememberToken);
        }

        $pdo = Database::getPdoConnection();
        $stmt = $pdo->prepare('SELECT * FROM ' . self::$table . ' WHERE remember_token = :remember_token LIMIT 1');
        $stmt->execute(['remember_token' => $rememberToken]);

        return AvatarHelper::enrichUser($stmt->fetch(\PDO::FETCH_ASSOC) ?: null);
    }

    /**
     * Remove secret columns from a user row before it is serialized into an API response.
     *
     * @param array|null $user The user row
     *
     * @return array|null The user row without sensitive fields
     */
    public static function stripSensitiveFields(?array $user): ?array
    {
        if ($user === null) {
            return null;
        }

        foreach (self::SENSITIVE_FIELDS as $field) {
            unset($user[$field]);
        }

        return $user;
    }

    public static function getColumns(): array
    {
        if (self::$columnsCache !== null) {
            return self::$columnsCache;
        }

        $pdo = Database::getPdoConnection();
        $stmt = $pdo->prepare('SHOW COLUMNS FROM ' . self::$table);
        $stmt->execute();

        return self::$columnsCache = $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * Get the total number of users.
     */
    public static function getCount(
        string $search = '',
        ?int $roleId = null,
        ?bool $banned = null,
        ?int $userId = null,
        ?string $uuid = null,
        ?string $externalId = null,
        ?string $ip = null,
        ?bool $emailVerified = null,
    ): int {
        $pdo = Database::getPdoConnection();
        $sql = 'SELECT COUNT(*) FROM ' . self::$table;
        $where = [];
        $params = [];

        if ($search !== '') {
            $where[] =
                '(username LIKE :search OR email LIKE :search OR first_name LIKE :search OR last_name LIKE :search OR uuid LIKE :search OR external_id LIKE :search OR CAST(id AS CHAR) LIKE :search)';
            $params['search'] = '%' . $search . '%';
        }

        if ($roleId !== null) {
            $where[] = 'role_id = :role_id';
            $params['role_id'] = $roleId;
        }

        if ($banned !== null) {
            $where[] = 'banned = :banned';
            $params['banned'] = $banned ? 'true' : 'false';
        }

        if ($userId !== null) {
            $where[] = 'id = :user_id';
            $params['user_id'] = $userId;
        }

        if ($uuid !== null && $uuid !== '') {
            $where[] = 'uuid = :uuid';
            $params['uuid'] = $uuid;
        }

        if ($externalId !== null && $externalId !== '') {
            $where[] = 'external_id = :external_id';
            $params['external_id'] = $externalId;
        }

        if ($ip !== null && $ip !== '') {
            $where[] = '(last_ip LIKE :ip OR first_ip LIKE :ip)';
            $params['ip'] = '%' . $ip . '%';
        }

        if ($emailVerified === true) {
            $where[] = "(mail_verify IS NULL OR mail_verify = '')";
        } elseif ($emailVerified === false) {
            $where[] = "(mail_verify IS NOT NULL AND mail_verify != '')";
        }

        if (!empty($where)) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }

        $stmt = $pdo->prepare($sql);
        if (!empty($params)) {
            $stmt->execute($params);
        } else {
            $stmt->execute();
        }

        return (int) $stmt->fetchColumn();
    }

    /**
     * Return a non-empty remember token for the user, generating and persisting one if missing.
     *
     * @param mixed $currentRememberToken Value from user row (may be null or absent)
     *
     * @return string|false The token, or false if the database update failed
     */
    public static function ensureRememberToken(string $uuid, mixed $currentRememberToken): string | false
    {
        $token = is_string($currentRememberToken) ? trim($currentRememberToken) : '';
        if ($token !== '') {
            return $token;
        }
        $token = self::generateAccountToken();
        if (!self::updateUser($uuid, ['remember_token' => $token])) {
            return false;
        }

        return $token;
    }

    /**
     * Generate a random account token.
     */
    public static function generateAccountToken(): string
    {
        $appName = App::getInstance(true)->getConfig()->getSetting(ConfigInterface::APP_NAME, 'featherpanel');
        $tokenID = strtolower($appName) . '_authtoken_' . bin2hex(random_bytes(16));

        return $tokenID;
    }

    /**
     * Generate a cryptographically secure version 4 UUID.
     */
    public static function generateUuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr(ord($bytes[6]) & 0x0F | 0x40);
        $bytes[8] = chr(ord($bytes[8]) & 0x3F | 0x80);
        $hex = bin2hex($bytes);

        return sprintf(
            '%s-%s-%s-%s-%s',
            substr($hex, 0, 8),
            substr($hex, 8, 4),
            substr($hex, 12, 4),
            substr($hex, 16, 4),
            substr($hex, 20, 12)
        );
    }

    /**
     * Find other users that may be alts by comparing IP addresses from panel activity,
     * server activity, first/last IP fields, and browser/device sync identifiers.
     *
     * @return array{
     *     source_ips: string[],
     *     source_devices: string[],
     *     potential_alts: array<int, array<string, mixed>>
     * }
     */
    public static function findPotentialAltsByUuid(string $userUuid): array
    {
        if (!preg_match('/^[a-f0-9\-]{36}$/i', $userUuid)) {
            return ['source_ips' => [], 'source_devices' => [], 'potential_alts' => []];
        }

        $user = self::getUserByUuid($userUuid);
        if (!$user) {
            return ['source_ips' => [], 'source_devices' => [], 'potential_alts' => []];
        }

        $ignoredIps = ['127.0.0.1', '::1', '0.0.0.0', ''];
        // IP evidence older than the latest alt detection reset (per user or
        // global) is ignored, so "Clear fingerprint" unlinks in both directions.
        $sourceCutoff = AltDetectionReset::cutoffFor($userUuid);
        $since = $sourceCutoff ?? AltDetectionReset::EPOCH;
        // Rows written while staff impersonated a user carry the staff member's IP.
        $ownPanelActivity = ' AND (a.actor_uuid IS NULL OR a.actor_uuid = a.user_uuid)';
        // Server activity has no actor and Wings reports it as the impersonated user, so
        // skip what was stored during an impersonation. The extra 15 minutes cover the
        // console token, which outlives the impersonation, and the Wings reporting delay.
        $ownServerActivity = ' AND NOT EXISTS (
                               SELECT 1 FROM featherpanel_activity i
                               WHERE i.user_uuid = u.uuid AND i.name = \'impersonation_start\' AND i.actor_uuid != i.user_uuid
                                 AND sa.created_at BETWEEN i.created_at AND i.created_at + INTERVAL ' . (Impersonation::TTL + 900) . ' SECOND)';
        $pdo = Database::getPdoConnection();
        $stmtIps = $pdo->prepare('SELECT DISTINCT a.ip_address FROM featherpanel_activity a WHERE a.user_uuid = ? AND a.ip_address IS NOT NULL AND a.ip_address != \'\' AND a.created_at > ?' . $ownPanelActivity);
        $stmtIps->execute([$userUuid, $since]);
        $sourceIps = array_column($stmtIps->fetchAll(\PDO::FETCH_ASSOC), 'ip_address');
        $stmtIps = $pdo->prepare('SELECT DISTINCT sa.ip FROM featherpanel_server_activities sa INNER JOIN ' . self::$table . ' u ON u.id = sa.user_id WHERE sa.user_id = ? AND sa.ip IS NOT NULL AND sa.ip != \'\' AND sa.`timestamp` > ?' . $ownServerActivity);
        $stmtIps->execute([(int) $user['id'], $since]);
        $sourceIps = array_merge($sourceIps, array_column($stmtIps->fetchAll(\PDO::FETCH_ASSOC), 'ip'));

        $userIpFields = $sourceCutoff === null ? ['first_ip', 'last_ip'] : [];
        if ($sourceCutoff !== null && !empty($user['last_seen']) && strtotime((string) $user['last_seen']) > strtotime($sourceCutoff)) {
            $userIpFields[] = 'last_ip';
        }
        foreach ($userIpFields as $field) {
            $ip = trim((string) ($user[$field] ?? ''));
            if ($ip !== '' && !in_array($ip, $ignoredIps, true)) {
                $sourceIps[] = $ip;
            }
        }

        $sourceIps = array_values(array_unique(array_filter(
            $sourceIps,
            static fn ($ip) => is_string($ip)
                && trim($ip) !== ''
                && !in_array(trim($ip), $ignoredIps, true)
        )));

        $sourceDevices = array_values(array_unique(array_merge(
            UserDevice::getDeviceHashesByUserUuid($userUuid),
            UserDevice::getSignalHashesByUserUuid($userUuid),
        )));

        if (empty($sourceIps) && empty($sourceDevices)) {
            return ['source_ips' => [], 'source_devices' => [], 'potential_alts' => []];
        }

        $ipMatches = [];
        $resetJoin = ' LEFT JOIN ' . AltDetectionReset::TABLE . ' r ON r.user_uuid = u.uuid ';
        $after = 'GREATEST(?, COALESCE(r.reset_at, ?))';
        if (!empty($sourceIps)) {
            $placeholders = implode(',', array_fill(0, count($sourceIps), '?'));

            $sql = 'SELECT u.uuid, u.username, u.email, u.avatar, u.banned, u.first_ip, u.last_ip, u.last_seen, u.role_id,
                           a.ip_address AS shared_ip, \'panel_activity\' AS match_source
                    FROM featherpanel_activity a
                    INNER JOIN ' . self::$table . ' u ON u.uuid = a.user_uuid' . $resetJoin . '
                    WHERE a.ip_address IN (' . $placeholders . ') AND u.uuid != ? AND a.created_at > ' . $after . $ownPanelActivity;
            $params = array_merge($sourceIps, [$userUuid, $since, AltDetectionReset::EPOCH]);
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            $ipMatches = array_merge($ipMatches, $stmt->fetchAll(\PDO::FETCH_ASSOC));

            $sqlServer = 'SELECT u.uuid, u.username, u.email, u.avatar, u.banned, u.first_ip, u.last_ip, u.last_seen, u.role_id,
                                  sa.ip AS shared_ip, \'server_activity\' AS match_source
                           FROM featherpanel_server_activities sa
                           INNER JOIN ' . self::$table . ' u ON u.id = sa.user_id' . $resetJoin . '
                           WHERE sa.ip IN (' . $placeholders . ') AND u.uuid != ? AND sa.`timestamp` > ' . $after . $ownServerActivity;
            $stmtServer = $pdo->prepare($sqlServer);
            $stmtServer->execute($params);
            $ipMatches = array_merge($ipMatches, $stmtServer->fetchAll(\PDO::FETCH_ASSOC));

            // first_ip has no timestamp: it only counts while neither user was reset.
            // last_ip counts when the other user was seen after both resets.
            $cols = 'u.uuid, u.username, u.email, u.avatar, u.banned, u.first_ip, u.last_ip, u.last_seen, u.role_id';
            $sql2 = 'SELECT ' . $cols . ', u.first_ip AS shared_ip, \'user_ip\' AS match_source
                     FROM ' . self::$table . ' u' . $resetJoin . '
                     WHERE u.uuid != ? AND u.first_ip IN (' . $placeholders . ') AND r.reset_at IS NULL AND ? = 0
                     UNION ALL
                     SELECT ' . $cols . ', u.last_ip AS shared_ip, \'user_ip\' AS match_source
                     FROM ' . self::$table . ' u' . $resetJoin . '
                     WHERE u.uuid != ? AND u.last_ip IN (' . $placeholders . ') AND (u.last_seen > ' . $after . ' OR (u.last_seen IS NULL AND r.reset_at IS NULL AND ? = 0))';
            $flag = $sourceCutoff === null ? 0 : 1;
            $params2 = array_merge([$userUuid], $sourceIps, [$flag, $userUuid], $sourceIps, [$since, AltDetectionReset::EPOCH, $flag]);
            $stmt2 = $pdo->prepare($sql2);
            $stmt2->execute($params2);
            $ipMatches = array_merge($ipMatches, $stmt2->fetchAll(\PDO::FETCH_ASSOC));
        }

        $deviceHashes = UserDevice::getDeviceHashesByUserUuid($userUuid);
        $deviceMatches = UserDevice::findUsersByDeviceHashes($deviceHashes, $userUuid);
        foreach ($deviceMatches as &$row) {
            $row['match_source'] = 'device_sync';
        }
        unset($row);

        $signalHashes = UserDevice::getSignalHashesByUserUuid($userUuid);
        $signalMatches = UserDevice::findUsersBySignalHashes($signalHashes, $userUuid);
        foreach ($signalMatches as &$row) {
            $row['match_source'] = 'device_profile';
        }
        unset($row);

        $altsMap = [];
        foreach (array_merge($ipMatches, $deviceMatches, $signalMatches) as $row) {
            $uuid = $row['uuid'];
            if (!isset($altsMap[$uuid])) {
                $altsMap[$uuid] = [
                    'uuid' => $uuid,
                    'username' => $row['username'],
                    'email' => $row['email'],
                    'avatar' => $row['avatar'],
                    'banned' => $row['banned'],
                    'first_ip' => $row['first_ip'],
                    'last_ip' => $row['last_ip'],
                    'last_seen' => $row['last_seen'],
                    'role_id' => $row['role_id'],
                    'shared_ips' => [],
                    'shared_devices' => [],
                    'match_reasons' => [],
                ];
            }

            $matchSource = (string) ($row['match_source'] ?? '');
            if ($matchSource !== '' && !in_array($matchSource, $altsMap[$uuid]['match_reasons'], true)) {
                $altsMap[$uuid]['match_reasons'][] = $matchSource;
            }

            if (isset($row['shared_ip'])) {
                $sharedIp = trim((string) $row['shared_ip']);
                if ($sharedIp !== '' && !in_array($sharedIp, $altsMap[$uuid]['shared_ips'], true)) {
                    $altsMap[$uuid]['shared_ips'][] = $sharedIp;
                }
            }

            if (isset($row['shared_device'])) {
                $sharedDevice = trim((string) $row['shared_device']);
                if ($sharedDevice !== '' && !in_array($sharedDevice, $altsMap[$uuid]['shared_devices'], true)) {
                    $altsMap[$uuid]['shared_devices'][] = $sharedDevice;
                }
            }
        }

        $alts = array_values($altsMap);
        usort($alts, static function (array $a, array $b): int {
            $scoreA = count($a['shared_ips']) + (count($a['shared_devices']) * 2);
            $scoreB = count($b['shared_ips']) + (count($b['shared_devices']) * 2);
            $cmp = $scoreB <=> $scoreA;
            if ($cmp !== 0) {
                return $cmp;
            }

            return strcmp((string) $a['username'], (string) $b['username']);
        });

        foreach ($alts as &$alt) {
            sort($alt['shared_ips']);
            sort($alt['shared_devices']);
            sort($alt['match_reasons']);
            $alt['match_count'] = count($alt['shared_ips']) + count($alt['shared_devices']);
            $alt['confidence'] = in_array('device_sync', $alt['match_reasons'], true)
                && !empty($alt['shared_ips']) ? 'high'
                : (in_array('device_sync', $alt['match_reasons'], true) || in_array('device_profile', $alt['match_reasons'], true) ? 'medium' : 'low');
        }
        unset($alt);

        return [
            'source_ips' => $sourceIps,
            'source_devices' => $sourceDevices,
            'potential_alts' => $alts,
        ];
    }

    /**
     * Resolve a per-device session token (see UserSession) to its user.
     * The session only counts while the user's account token is the one it was issued for.
     */
    private static function getUserBySessionToken(string $token): ?array
    {
        $session = UserSession::findActive($token);
        if ($session === null) {
            return null;
        }
        $pdo = Database::getPdoConnection();
        $stmt = $pdo->prepare('SELECT * FROM ' . self::$table . ' WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => (int) $session['user_id']]);
        $user = $stmt->fetch(\PDO::FETCH_ASSOC) ?: null;
        if ($user === null || !hash_equals((string) $session['account_token_hash'], UserSession::hash((string) ($user['remember_token'] ?? '')))) {
            return null;
        }
        UserSession::touch($session, \App\CloudFlare\CloudFlareRealIP::getRealIP());

        return AvatarHelper::enrichUser($user);
    }
}
