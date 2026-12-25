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
use App\Cli\Support\Subcommands;
use App\Cli\Utils\PluginCommandLocator;

class Help extends App implements CommandBuilder
{
    public static function execute(array $args): void
    {
        $commands = [];
        foreach (glob(__DIR__ . '/*.php') ?: [] as $file) {
            $name = basename($file, '.php');
            $class = "App\\Cli\\Commands\\$name";
            if (is_subclass_of($class, CommandBuilder::class)) {
                $commands[lcfirst($name)] = $class;
            }
        }
        $plugins = [];
        foreach (PluginCommandLocator::listCommandFiles() as $file) {
            $class = PluginCommandLocator::loadCommand($file);
            if ($class !== null) {
                $plugins[lcfirst($file['name'])] = $class;
            }
        }

        $topic = lcfirst((string) ($args[1] ?? ''));
        $class = $plugins[$topic] ?? $commands[$topic] ?? null;
        if ($class !== null) {
            Output::line($class::getDescription());
            if ($class::getSubCommands() !== []) {
                Output::line();
                Subcommands::help($topic, $class::getSubCommands());
            }

            return;
        }
        if ($topic !== '') {
            Output::error("Unknown command \"$topic\"");
            exit(1);
        }

        Output::line('Usage: php cli <command> [subcommand] [options]');
        Output::line();
        self::section('Commands', $commands);
        self::section('Plugin commands', $plugins);
        Output::line('Run "php cli help <command>" to see what a command can do, or "php cli tui" for the full-screen UI.');
    }

    public static function getDescription(): string
    {
        return 'List all commands, or explain one: help [command]';
    }

    public static function getSubCommands(): array
    {
        return [];
    }

    /** @param array<string, class-string> $commands */
    private static function section(string $title, array $commands): void
    {
        if ($commands === []) {
            return;
        }
        $width = max(array_map(mb_strwidth(...), array_keys($commands)));
        Output::line(Output::style($title, '1'));
        foreach ($commands as $name => $class) {
            Output::line('  ' . Output::style(str_pad($name, $width), '36') . '  ' . Output::clean(preg_replace('/&[0-9a-fk-or]/i', '', $class::getDescription())));
        }
        Output::line();
    }
}
