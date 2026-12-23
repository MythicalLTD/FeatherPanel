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
use App\Cli\CommandBuilder;
use App\Cli\Support\Output;
use App\Cli\Support\Prompt;
use App\Helpers\PhpMyAdmin;
use App\Cli\Support\Arguments;
use App\Cli\Support\Subcommands;
use App\Cli\Support\CliException;

class Module extends App implements CommandBuilder
{
    /** Module id => name and description. phpMyAdmin is the only one so far. */
    private const MODULES = [
        'pma' => ['phpMyAdmin', 'Web-based MySQL database administration'],
    ];

    public static function execute(array $args): void
    {
        Subcommands::run(null, $args, self::getSubCommands(), [
            'install' => self::install(...),
            'ensure' => self::ensure(...),
            'list' => self::list(...),
            'uninstall' => self::uninstall(...),
        ], [], ['yes'], needsPanel: false);
    }

    public static function getDescription(): string
    {
        return 'Manage optional modules such as phpMyAdmin';
    }

    public static function getSubCommands(): array
    {
        return [
            'install' => 'Install a module: module install <module>',
            'ensure' => 'Put back the files of an installed module if they are missing: module ensure <module>',
            'list' => 'List the modules and whether they are installed',
            'uninstall' => 'Remove a module: module uninstall <module> [--yes]',
        ];
    }

    private static function list(): void
    {
        $rows = [];
        foreach (self::MODULES as $id => [$name, $description]) {
            $rows[] = [$id, $name, PhpMyAdmin::isInstalled(), $description];
        }
        Output::table(['id', 'name', 'installed', 'description'], $rows);
    }

    private static function install(Arguments $args): void
    {
        $name = self::name($args);
        if (PhpMyAdmin::isInstalled()) {
            // Also renews the marker that brings the files back after an update.
            PhpMyAdmin::ensureInstalled();
            Output::line("$name is already installed.");

            return;
        }
        Output::line("Installing $name...");
        PhpMyAdmin::downloadPhpMyAdmin();
        Output::success("Installed $name");
    }

    private static function ensure(Arguments $args): void
    {
        $name = self::name($args);
        PhpMyAdmin::ensureInstalled();
        PhpMyAdmin::isInstalled()
            ? Output::success("$name is installed")
            : Output::line("$name was never installed, nothing to do.");
    }

    private static function uninstall(Arguments $args): void
    {
        $name = self::name($args);
        if (!PhpMyAdmin::isInstalled()) {
            throw new CliException("$name is not installed");
        }
        Prompt::confirm("Remove $name?", $args->has('yes'));
        PhpMyAdmin::deletePhpMyAdmin();
        Output::success("Removed $name");
    }

    private static function name(Arguments $args): string
    {
        $id = strtolower($args->requirePositional(0, 'module'));

        return self::MODULES[$id][0] ?? throw new CliException("Unknown module \"$id\". Available: " . implode(', ', array_keys(self::MODULES)));
    }
}
