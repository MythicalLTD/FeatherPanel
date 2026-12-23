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

namespace App\Cli\Tui\Sections;

use App\Chat\User;
use App\Cli\Tui\Tui;
use App\Cli\Tui\Action;
use App\Cli\Tui\Section;
use App\Cli\Tui\Modals\Field;
use App\Helpers\RoleSafeguards;
use App\Cli\Services\UserManager;
use App\Cli\Support\CliException;
use App\Cli\Tui\Modals\FormModal;
use App\Cli\Tui\Modals\InfoModal;
use App\Cli\Tui\Modals\ConfirmModal;

class UsersSection extends Section
{
    public function id(): string
    {
        return 'users';
    }

    public function title(): string
    {
        return 'Users';
    }

    public function columns(): array
    {
        return ['ID' => 5, 'Username' => 18, 'Email' => 0, 'Role' => 13, 'Status' => 10];
    }

    public function load(int $page, int $limit, string $search): array
    {
        $roles = UserManager::roleNames();
        $rows = array_map(
            static fn (array $user): array => $user + ['role_name' => $roles[(int) $user['role_id']] ?? '?'],
            array_values(User::searchUsers(page: $page, limit: $limit, search: $search))
        );

        return ['rows' => $rows, 'total' => User::getCount($search)];
    }

    public function cells(array $row): array
    {
        $status = match (true) {
            UserManager::isBanned($row) => ['banned', 'danger'],
            trim((string) ($row['mail_verify'] ?? '')) !== '' => ['unverified', 'warning'],
            default => ['active', 'success'],
        };

        return [(string) $row['id'], $row['username'], $row['email'], $row['role_name'], $status];
    }

    public function open(Tui $tui, array $row): void
    {
        $tui->open(new InfoModal((string) $row['username'], UserManager::describe(self::fresh($row))));
    }

    public function actions(?array $row): array
    {
        $create = new Action('c', 'create', self::create(...));
        if ($row === null) {
            return [$create];
        }

        $actions = [
            $create,
            new Action('e', 'edit', self::edit(...)),
            new Action('w', 'password', self::password(...)),
            UserManager::isBanned($row) ? new Action('b', 'unban', self::unban(...)) : new Action('b', 'ban', self::ban(...)),
            new Action('d', 'delete', self::delete(...)),
        ];
        if (trim((string) ($row['mail_verify'] ?? '')) !== '') {
            $actions[] = new Action('v', 'verify e-mail', self::verify(...));
        }
        if (($row['two_fa_enabled'] ?? 'false') === 'true') {
            $actions[] = new Action('t', 'turn off 2FA', self::disableTwoFactor(...));
        }

        return $actions;
    }

    private static function create(Tui $tui): void
    {
        $tui->open(new FormModal('Create user', [
            Field::text('username', 'Username'),
            Field::text('email', 'Email'),
            Field::text('first_name', 'First name'),
            Field::text('last_name', 'Last name'),
            Field::choice('role_id', 'Role', UserManager::roleNames(), (string) (RoleSafeguards::defaultRegistrationRoleId() ?? 1)),
            Field::choice('send_email', 'Welcome e-mail', ['yes' => 'Send', 'no' => 'Do not send'], 'yes'),
            Field::password('password', 'Password'),
            Field::password('password_repeat', 'Repeat password'),
        ], static function (array $values): string {
            self::requireSame($values);
            $user = UserManager::create($values, (int) $values['role_id'], $values['send_email'] === 'yes');

            return "Created {$user['username']} (id {$user['id']})";
        }));
    }

    /** @param array<string, mixed> $row */
    private static function edit(Tui $tui, array $row): void
    {
        $user = self::fresh($row);
        $tui->open(new FormModal('Edit ' . $user['username'], [
            Field::text('username', 'Username', (string) $user['username']),
            Field::text('email', 'Email', (string) $user['email']),
            Field::text('first_name', 'First name', (string) $user['first_name']),
            Field::text('last_name', 'Last name', (string) $user['last_name']),
            Field::choice('role_id', 'Role', UserManager::roleNames(), (string) $user['role_id']),
        ], static function (array $values) use ($user): string {
            $changed = UserManager::update(self::fresh($user), $values);

            return $changed === [] ? 'Nothing changed' : "Updated {$values['username']}: " . implode(', ', $changed);
        }));
    }

    /** @param array<string, mixed> $row */
    private static function password(Tui $tui, array $row): void
    {
        $tui->open(new FormModal('New password for ' . $row['username'], [
            Field::password('password', 'Password'),
            Field::password('password_repeat', 'Repeat password'),
        ], static function (array $values) use ($row): string {
            self::requireSame($values);
            UserManager::update(self::fresh($row), ['password' => $values['password']]);

            return "New password set for {$row['username']}";
        }, 'This signs the user out everywhere.'));
    }

    /** @param array<string, mixed> $row */
    private static function ban(Tui $tui, array $row): void
    {
        $tui->open(new FormModal('Ban ' . $row['username'], [
            Field::text('reason', 'Reason'),
        ], static function (array $values) use ($row): string {
            UserManager::ban(self::fresh($row), $values['reason']);

            return "Banned {$row['username']}";
        }, 'Signs the user out, stops their web spaces and e-mails them the reason.'));
    }

    /** @param array<string, mixed> $row */
    private static function unban(Tui $tui, array $row): void
    {
        $tui->open(new ConfirmModal('Unban user', "Unban {$row['username']}? They will be told by e-mail.", static function () use ($row): string {
            UserManager::unban(self::fresh($row));

            return "Unbanned {$row['username']}";
        }));
    }

    /** @param array<string, mixed> $row */
    private static function verify(Tui $tui, array $row): void
    {
        $tui->open(new ConfirmModal('Verify e-mail', "Mark {$row['email']} as verified?", static function () use ($row): string {
            UserManager::verifyEmail(self::fresh($row));

            return "Marked {$row['email']} as verified";
        }));
    }

    /** @param array<string, mixed> $row */
    private static function disableTwoFactor(Tui $tui, array $row): void
    {
        $tui->open(new ConfirmModal('Turn off 2FA', "Turn off two-factor authentication for {$row['username']}?", static function () use ($row): string {
            UserManager::disableTwoFactor(self::fresh($row));

            return "Two-factor authentication is off for {$row['username']}";
        }));
    }

    /** @param array<string, mixed> $row */
    private static function delete(Tui $tui, array $row): void
    {
        $tui->open(new ConfirmModal(
            'Delete user',
            "Permanently delete {$row['username']} ({$row['email']})? This cannot be undone.",
            static function () use ($row): string {
                UserManager::delete(self::fresh($row));

                return "Deleted {$row['username']}";
            },
            (string) $row['username']
        ));
    }

    /** @param array<string, string> $values */
    private static function requireSame(array $values): void
    {
        if ($values['password'] !== $values['password_repeat']) {
            throw new CliException('The passwords do not match');
        }
    }

    /**
     * The row as it is now: someone may have changed it since the list was loaded.
     *
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private static function fresh(array $row): array
    {
        return UserManager::find((string) $row['uuid']);
    }
}
