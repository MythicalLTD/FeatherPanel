<?php

declare(strict_types=1);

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

// Use --dry-run to inspect counts without moving files. Database rows stay unchanged.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/../storage/packages/autoload.php';

$backend = dirname(__DIR__);
Dotenv\Dotenv::createImmutable($backend . '/storage/config')->safeLoad();
$env = static fn (string $key, string $default = ''): string => (string) ($_ENV[$key] ?? getenv($key) ?: $default);
$pdo = new PDO(
    'mysql:host=' . $env('DATABASE_HOST', '127.0.0.1') . ';port=' . $env('DATABASE_PORT', '3306') . ';dbname=' . $env('DATABASE_DATABASE') . ';charset=utf8mb4',
    $env('DATABASE_USER'),
    $env('DATABASE_PASSWORD'),
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
);
$dryRun = in_array('--dry-run', $argv, true);
$public = realpath($backend . '/public/attachments');
$private = $backend . '/storage/ticket-attachments';
if (!$dryRun && !is_dir($private) && !mkdir($private, 0750, true)) {
    throw new RuntimeException('Cannot create private attachment directory');
}
$moved = $missing = $alreadyPrivate = 0;
$rows = $pdo->query('SELECT DISTINCT file_path FROM featherpanel_ticket_attachments');
foreach ($rows as $row) {
    $path = ltrim((string) $row['file_path'], '/');
    if (str_starts_with($path, 'ticket-attachments/')) {
        ++$alreadyPrivate;
        continue;
    }
    $filename = str_starts_with($path, 'attachments/') ? substr($path, strlen('attachments/')) : $path;
    if ($filename === '' || $filename === '.' || $filename === '..' || strpbrk($filename, "/\\\0") !== false) {
        throw new RuntimeException('Unsafe attachment path; migration stopped');
    }
    $destination = $private . '/' . $filename;
    $source = $public === false ? false : realpath($public . '/' . $filename);
    if ($source === false || !is_file($source)) {
        if (is_file($destination)) {
            ++$alreadyPrivate;
        } else {
            ++$missing;
        }
        continue;
    }
    if (!str_starts_with($source, $public . DIRECTORY_SEPARATOR) || is_link($public . '/' . $filename)) {
        throw new RuntimeException('Attachment symlink rejected; migration stopped');
    }
    if (file_exists($destination)) {
        throw new RuntimeException('Private attachment already exists alongside public copy; migration stopped');
    }
    if (!$dryRun && !rename($source, $destination)) {
        throw new RuntimeException('Could not move attachment; migration stopped');
    }
    if (!$dryRun) {
        chmod($destination, 0640);
    }
    ++$moved;
}
printf("%s: %d files, %d already private, %d missing source files.\n", $dryRun ? 'Would move' : 'Moved', $moved, $alreadyPrivate, $missing);
