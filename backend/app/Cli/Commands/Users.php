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

namespace App\Cli\Commands;

use App\Cli\App;
use App\Chat\User;
use App\Cli\CommandBuilder;
use App\Cli\Support\Output;
use App\Cli\Support\Prompt;
use App\Cli\Support\Arguments;
use App\Cli\Support\Subcommands;
use App\Cli\Services\UserManager;
use App\Cli\Support\CliException;

class Users extends App implements CommandBuilder
{
    /** Option name => user column. */
    private const PROFILE_OPTIONS = [
        'username' => 'username',
        'email' => 'email',
        'first-name' => 'first_name',
        'last-name' => 'last_name',
    ];

    public static function execute(array $args): void
    {
        Subcommands::run('users', $args, self::getSubCommands(), [
            'list' => self::list(...),
            'show' => self::show(...),
            'create' => self::create(...),
            'edit' => self::edit(...),
            'password' => self::password(...),
            'role' => self::role(...),
            'ban' => self::ban(...),
            'unban' => self::unban(...),
            'verify' => self::verify(...),
            'disable-2fa' => self::disableTwoFactor(...),
            'logout' => self::logout(...),
            'delete' => self::delete(...),
        ], [
            ...array_keys(self::PROFILE_OPTIONS), 'role', 'search', 'page', 'limit', 'reason',
        ], ['json', 'yes', 'banned', 'random-password', 'password-stdin', 'no-email']);
    }

    public static function getDescription(): string
    {
        return 'Manage users: full-screen UI, or subcommands for scripts';
    }

    public static function getSubCommands(): array
    {
        return [
            'list' => 'List users [--search=text] [--role=name] [--banned] [--page=1] [--limit=25] [--json]',
            'show' => 'Show one user: users show <user> [--json]',
            'create' => 'Create a user, asking for anything not passed [--username] [--email] [--first-name] [--last-name] [--role=name] [--random-password | --password-stdin] [--no-email] [--json]',
            'edit' => 'Change a profile: users edit <user> [--username] [--email] [--first-name] [--last-name] [--role=name]',
            'password' => 'Set a new password: users password <user> [--random-password | --password-stdin]',
            'role' => 'Change the role: users role <user> <role>',
            'ban' => 'Ban a user: users ban <user> --reason=text',
            'unban' => 'Unban a user: users unban <user>',
            'verify' => 'Mark the e-mail address as verified: users verify <user>',
            'disable-2fa' => 'Turn off two-factor authentication: users disable-2fa <user> [--yes]',
            'logout' => 'Sign the user out everywhere: users logout <user>',
            'delete' => 'Permanently delete a user: users delete <user> [--yes]',
        ];
    }

    private static function list(Arguments $args): void
    {
        $page = $args->int('page', 1, 1, 1000000);
        $limit = $args->int('limit', 25, 1, 500);
        $search = $args->get('search') ?? '';
        $roleId = $args->has('role') ? (int) UserManager::findRole((string) $args->get('role'))['id'] : null;
        $banned = $args->has('banned') ? true : null;

        $query = static fn (int $page, int $limit): array => User::searchUsers(page: $page, limit: $limit, search: $search, roleId: $roleId, banned: $banned);
        $rows = $query($page, $limit);
        $more = count($rows) === $limit && $query($page * $limit + 1, 1) !== [];
        $rows = array_map(UserManager::describe(...), $rows);

        if ($args->has('json')) {
            Output::json($rows);

            return;
        }
        if ($rows === []) {
            Output::line('No users found.');

            return;
        }
        Output::table(['id', 'username', 'email', 'role', 'status', 'last seen'], array_map(static fn (array $user): array => [
            $user['id'], $user['username'], $user['email'], $user['role'], $user['banned'] ? 'banned' : 'active', $user['last_seen'],
        ], $rows));
        if ($more) {
            Output::line('More results: --page=' . ($page + 1));
        }
    }

    private static function show(Arguments $args): void
    {
        $user = UserManager::describe(self::user($args));
        $args->has('json') ? Output::json($user) : Output::details($user);
    }

    private static function create(Arguments $args): void
    {
        $fields = [];
        foreach (self::PROFILE_OPTIONS as $option => $field) {
            $value = $args->get($option);
            if ($value !== null) {
                $fields[$field] = UserManager::validateField($field, $value);
                continue;
            }
            $label = ucfirst(str_replace('_', ' ', $field));
            $fields[$field] = self::retry(static fn (): string => UserManager::validateField($field, Prompt::ask($label, "--$option")));
        }
        $roleId = $args->has('role') ? (int) UserManager::findRole((string) $args->get('role'))['id'] : null;
        $fields['password'] = self::newPassword($args);

        $user = UserManager::describe(UserManager::create($fields, $roleId, !$args->has('no-email')));
        if ($args->has('json')) {
            Output::json($user + ($args->has('random-password') ? ['password' => $fields['password']] : []));

            return;
        }
        Output::success("Created user {$user['username']} (id {$user['id']}, role {$user['role']})");
        self::printRandomPassword($args, $fields['password']);
    }

    private static function edit(Arguments $args): void
    {
        $user = self::user($args);
        $changes = [];
        foreach (self::PROFILE_OPTIONS as $option => $field) {
            if ($args->has($option)) {
                $changes[$field] = (string) $args->get($option);
            }
        }
        if ($args->has('role')) {
            $changes['role_id'] = (string) UserManager::findRole((string) $args->get('role'))['id'];
        }
        if ($changes === []) {
            throw new CliException('Nothing to change: pass --username, --email, --first-name, --last-name or --role');
        }
        $changed = UserManager::update($user, $changes);
        Output::success($changed === [] ? 'Nothing changed, the values are the same' : "Updated {$user['username']}: " . implode(', ', $changed));
    }

    private static function password(Arguments $args): void
    {
        $user = self::user($args);
        $password = self::newPassword($args);
        UserManager::update($user, ['password' => $password]);
        Output::success("New password set for {$user['username']}, their sessions were signed out");
        self::printRandomPassword($args, $password);
    }

    private static function role(Arguments $args): void
    {
        $user = self::user($args);
        $role = UserManager::findRole($args->requirePositional(1, 'role'));
        UserManager::update($user, ['role_id' => (string) $role['id']]);
        Output::success("{$user['username']} now has the role {$role['display_name']}");
    }

    private static function ban(Arguments $args): void
    {
        $user = self::user($args);
        UserManager::ban($user, $args->get('reason') ?? ($args->rest(1) ?: Prompt::ask('Reason', '--reason')));
        Output::success("Banned {$user['username']}");
    }

    private static function unban(Arguments $args): void
    {
        $user = self::user($args);
        UserManager::unban($user);
        Output::success("Unbanned {$user['username']}");
    }

    private static function verify(Arguments $args): void
    {
        $user = self::user($args);
        UserManager::verifyEmail($user);
        Output::success("Marked {$user['email']} as verified");
    }

    private static function disableTwoFactor(Arguments $args): void
    {
        $user = self::user($args);
        Prompt::confirm("Turn off two-factor authentication for {$user['username']} ({$user['email']})?", $args->has('yes'));
        UserManager::disableTwoFactor($user);
        Output::success("Two-factor authentication is off for {$user['username']}");
    }

    private static function logout(Arguments $args): void
    {
        $user = self::user($args);
        UserManager::signOut($user);
        Output::success("Signed {$user['username']} out everywhere");
    }

    private static function delete(Arguments $args): void
    {
        $user = self::user($args);
        Prompt::confirm("Permanently delete {$user['username']} ({$user['email']}, id {$user['id']})?", $args->has('yes'));
        UserManager::delete($user);
        Output::success("Deleted {$user['username']}");
    }

    /** @return array<string, mixed> */
    private static function user(Arguments $args): array
    {
        return UserManager::find($args->requirePositional(0, 'user'));
    }

    private static function newPassword(Arguments $args): string
    {
        if ($args->has('random-password')) {
            return UserManager::randomPassword();
        }
        if ($args->has('password-stdin')) {
            return UserManager::validateField('password', rtrim((string) fgets(STDIN), "\r\n"));
        }

        return self::retry(static function (): string {
            $option = '--random-password or --password-stdin';
            $password = UserManager::validateField('password', Prompt::secret('Password', $option));
            if (!hash_equals($password, Prompt::secret('Repeat password', $option))) {
                throw new CliException('The passwords do not match');
            }

            return $password;
        });
    }

    private static function printRandomPassword(Arguments $args, string $password): void
    {
        if ($args->has('random-password')) {
            Output::line('Password: ' . $password);
        }
    }

    /**
     * Ask again after a typo instead of losing the answers given so far.
     *
     * @param callable(): string $ask
     */
    private static function retry(callable $ask): string
    {
        for ($attempt = 1;; ++$attempt) {
            try {
                return $ask();
            } catch (CliException $e) {
                if ($attempt >= 3 || !Prompt::isInteractive() || feof(STDIN)) {
                    throw $e;
                }
                Output::warning($e->getMessage());
            }
        }
    }
}
