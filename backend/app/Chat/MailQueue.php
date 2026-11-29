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

/**
 * MailQueue service/model for CRUD operations on the featherpanel_mail_queue table.
 */
class MailQueue
{
    /** Marks a body that carries a live one-time code; such bodies are never shown back in the panel. */
    public const ONE_TIME_CODE_MARKER = '<!-- fp:one-time-code -->';
    private static string $table = 'featherpanel_mail_queue';

    /**
     * Hide the body of a mail that carries a one-time code, so a signed-in
     * session (or an admin viewing the account) cannot read the code back
     * from the panel instead of the inbox.
     */
    public static function redactOneTimeCode(array $mail): array
    {
        if (isset($mail['body']) && is_string($mail['body']) && str_contains($mail['body'], self::ONE_TIME_CODE_MARKER)) {
            $mail['body'] = '<p>This message contained a one-time code. It is only shown in your mailbox.</p>';
        }

        return $mail;
    }

    /**
     * @return int|bool New queue row id on success, true when SMTP is disabled (nothing queued), false on validation or DB failure
     */
    public static function create(array $data): int | bool
    {
        $app = \App\App::getInstance(false, true);
        $config = new \App\Config\ConfigFactory($app->getDatabase()->getPdo());
        if ($config->getSetting(\App\Config\ConfigInterface::SMTP_ENABLED, 'false') !== 'true') {
            $app->getLogger()->warning('Mail disabled skipping enqueue/send');

            return true;
        }

        $required = ['user_uuid', 'subject', 'body'];
        foreach ($required as $field) {
            if (!isset($data[$field]) || trim($data[$field]) === '') {
                return false;
            }
        }
        $filtered = self::filterOutgoingMail($data);
        if ($filtered === false) {
            return true;
        }
        $data = $filtered;
        $pdo = Database::getPdoConnection();
        $data = Database::filterColumns(self::$table, $data);
        if ($data === []) {
            return false;
        }
        $fields = array_keys($data);
        $placeholders = array_map(fn ($f) => ':' . $f, $fields);
        $sql = 'INSERT INTO ' . self::$table . ' (`' . implode('`, `', $fields) . '`) VALUES (' . implode(',', $placeholders) . ')';
        $stmt = $pdo->prepare($sql);
        if ($stmt->execute($data)) {
            $id = (int) $pdo->lastInsertId();

            \App\Helpers\IAsyncRunnerService::notifyMailPending($id);
            self::emitMailSent($id, $data);

            return $id;
        }

        return false;
    }

    public static function getById(int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }
        $pdo = Database::getPdoConnection();
        $stmt = $pdo->prepare('SELECT * FROM ' . self::$table . ' WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $id]);

        return $stmt->fetch(\PDO::FETCH_ASSOC) ?: null;
    }

    public static function getByIds(array $ids): array
    {
        if (empty($ids)) {
            return [];
        }
        $pdo = Database::getPdoConnection();
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $sql = 'SELECT * FROM ' . self::$table . ' WHERE id IN (' . $placeholders . ')';
        $stmt = $pdo->prepare($sql);
        $stmt->execute($ids);
        $results = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        $byId = [];
        foreach ($results as $row) {
            $byId[$row['id']] = $row;
        }

        return $byId;
    }

    public static function getPending(int $limit = 15): array
    {
        $pdo = Database::getPdoConnection();
        $sql = 'SELECT * FROM ' . self::$table . " WHERE status = 'pending' AND locked = 'false' ORDER BY created_at DESC LIMIT ?";
        $stmt = $pdo->prepare($sql);
        $stmt->bindValue(1, $limit, \PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    public static function getAll(bool $includeDeleted = false): array
    {
        $pdo = Database::getPdoConnection();
        $sql = 'SELECT * FROM ' . self::$table;
        if (!$includeDeleted) {
            $sql .= " WHERE deleted = 'false'";
        }
        $stmt = $pdo->query($sql);

        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    public static function update(int $id, array $data): bool
    {
        if ($id <= 0 || empty($data)) {
            return false;
        }
        unset($data['id']);
        $pdo = Database::getPdoConnection();
        $data = Database::filterColumns(self::$table, $data);
        $fields = array_keys($data);
        if (empty($fields)) {
            return false;
        }
        $set = implode(', ', array_map(fn ($f) => "`$f` = :$f", $fields));
        $sql = 'UPDATE ' . self::$table . ' SET ' . $set . ' WHERE id = :id';
        $stmt = $pdo->prepare($sql);
        $data['id'] = $id;

        return $stmt->execute($data);
    }

    public static function softDelete(int $id): bool
    {
        if ($id <= 0) {
            return false;
        }
        $pdo = Database::getPdoConnection();
        $sql = 'UPDATE ' . self::$table . " SET deleted = 'true' WHERE id = :id";
        $stmt = $pdo->prepare($sql);

        return $stmt->execute(['id' => $id]);
    }

    public static function hardDelete(int $id): bool
    {
        if ($id <= 0) {
            return false;
        }
        $pdo = Database::getPdoConnection();
        $sql = 'DELETE FROM ' . self::$table . ' WHERE id = :id';
        $stmt = $pdo->prepare($sql);

        return $stmt->execute(['id' => $id]);
    }

    public static function restore(int $id): bool
    {
        if ($id <= 0) {
            return false;
        }
        $pdo = Database::getPdoConnection();
        $sql = 'UPDATE ' . self::$table . " SET deleted = 'false' WHERE id = :id";
        $stmt = $pdo->prepare($sql);

        return $stmt->execute(['id' => $id]);
    }

    public static function deleteAllMailQueueByUserId(string $userUuid): bool
    {
        $pdo = Database::getPdoConnection();
        $stmt = $pdo->prepare('DELETE FROM ' . self::$table . ' WHERE user_uuid = :user_uuid');

        return $stmt->execute(['user_uuid' => $userUuid]);
    }

    /**
     * Re-queue a failed mail for delivery.
     */
    public static function retry(int $id): bool
    {
        if ($id <= 0) {
            return false;
        }

        $mail = self::getById($id);
        if (!$mail || ($mail['status'] ?? '') !== 'failed' || ($mail['deleted'] ?? 'false') === 'true') {
            return false;
        }

        $updated = self::update($id, [
            'status' => 'pending',
            'locked' => 'false',
        ]);
        if (!$updated) {
            return false;
        }

        \App\Helpers\IAsyncRunnerService::notifyMailPending($id);

        return true;
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>|false
     */
    private static function filterOutgoingMail(array $data): array | false
    {
        try {
            $filtered = \App\Plugins\PluginEvents::getInstance()->filterCancellable('onMailSending', $data);
        } catch (\Throwable $e) {
            return $data;
        }
        if ($filtered === false || (is_array($filtered) && !empty($filtered['cancel']))) {
            return false;
        }
        if (!is_array($filtered)) {
            return $data;
        }
        foreach (['user_uuid', 'subject', 'body'] as $field) {
            if (!isset($filtered[$field]) || trim((string) $filtered[$field]) === '') {
                return $data;
            }
        }

        return $filtered;
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function emitMailSent(int $id, array $data): void
    {
        try {
            \App\Plugins\PluginEvents::getInstance()->emit('onMailSent', [[
                'id' => $id,
                'user_uuid' => $data['user_uuid'] ?? '',
                'subject' => $data['subject'] ?? '',
                'body' => $data['body'] ?? '',
            ]]);
        } catch (\Throwable $e) {
        }
    }
}
