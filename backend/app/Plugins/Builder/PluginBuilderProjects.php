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

namespace App\Plugins\Builder;

use App\Controllers\Admin\CloudPluginsController;

/**
 * Draft Builder Studio projects stored under storage/addons/.builder-projects.
 */
class PluginBuilderProjects
{
    public const ID_REGEX = '/^[a-z0-9][a-z0-9_-]{0,63}$/';

    private string $dir;

    public function __construct(?string $dir = null)
    {
        $base = defined('APP_ADDONS_DIR')
            ? dirname((string) APP_ADDONS_DIR)
            : dirname(__DIR__, 3) . '/storage';
        $this->dir = rtrim($dir ?? ($base . '/addons/.builder-projects'), '/');
    }

    public function dir(): string
    {
        return $this->dir;
    }

    /**
     * @return list<array{id: string, name: string, description: string, updated_at: string, created_at: string, identifier: string}>
     */
    public function list(): array
    {
        $this->ensureDir();
        $out = [];
        foreach (glob($this->dir . '/*.json') ?: [] as $file) {
            $decoded = $this->readFile($file);
            if ($decoded === null) {
                continue;
            }
            $out[] = $this->summary($decoded);
        }
        usort($out, static fn (array $a, array $b): int => strcmp($b['updated_at'], $a['updated_at']));

        return $out;
    }

    /**
     * @return array{id: string, name: string, description: string, created_at: string, updated_at: string, demo: bool, tip_step: int, spec: array<string, mixed>}|null
     */
    public function get(string $id): ?array
    {
        if (!$this->isSafeId($id)) {
            return null;
        }
        $path = $this->path($id);
        if (!is_file($path)) {
            return null;
        }

        return $this->readFile($path);
    }

    /**
     * @param array<string, mixed> $spec
     * @param array{name?: string, description?: string, demo?: bool, tip_step?: int} $meta
     *
     * @return array{id: string, name: string, description: string, created_at: string, updated_at: string, demo: bool, tip_step: int, spec: array<string, mixed>}
     */
    public function create(array $spec, array $meta = []): array
    {
        $this->ensureDir();
        $id = $this->newId();
        $now = gmdate('c');
        $normalized = PluginBuilderSpec::normalize($spec);
        $project = [
            'id' => $id,
            'name' => $this->str($meta['name'] ?? ($normalized['meta']['name'] ?? 'Untitled project'), 120) ?: 'Untitled project',
            'description' => $this->str($meta['description'] ?? ($normalized['meta']['description'] ?? ''), 500),
            'created_at' => $now,
            'updated_at' => $now,
            'demo' => (bool) ($meta['demo'] ?? false),
            'tip_step' => max(0, min(3, (int) ($meta['tip_step'] ?? 0))),
            'spec' => $normalized,
        ];
        $this->write($project);

        return $project;
    }

    /**
     * @param array<string, mixed> $patch
     *
     * @return array{id: string, name: string, description: string, created_at: string, updated_at: string, demo: bool, tip_step: int, spec: array<string, mixed>}|null
     */
    public function update(string $id, array $patch): ?array
    {
        $current = $this->get($id);
        if ($current === null) {
            return null;
        }
        if (isset($patch['spec']) && is_array($patch['spec'])) {
            $current['spec'] = PluginBuilderSpec::normalize($patch['spec']);
        }
        if (array_key_exists('name', $patch)) {
            $current['name'] = $this->str($patch['name'] ?? '', 120) ?: $current['name'];
        }
        if (array_key_exists('description', $patch)) {
            $current['description'] = $this->str($patch['description'] ?? '', 500);
        }
        if (array_key_exists('demo', $patch)) {
            $current['demo'] = (bool) $patch['demo'];
        }
        if (array_key_exists('tip_step', $patch)) {
            $current['tip_step'] = max(0, min(3, (int) $patch['tip_step']));
        }
        $current['updated_at'] = gmdate('c');
        $this->write($current);

        return $current;
    }

    public function delete(string $id): bool
    {
        if (!$this->isSafeId($id)) {
            return false;
        }
        $path = $this->path($id);
        if (!is_file($path)) {
            return false;
        }

        return @unlink($path);
    }

    /**
     * Import a builder.json object, a wrapped project, or a passworded .fpa archive.
     *
     * @return array{id: string, name: string, description: string, created_at: string, updated_at: string, demo: bool, tip_step: int, spec: array<string, mixed>}
     */
    public function import(string $raw, string $filename = ''): array
    {
        $spec = $this->specFromImportPayload($raw, $filename);

        return $this->create($spec, [
            'name' => (string) ($spec['meta']['name'] ?? 'Imported project'),
            'description' => (string) ($spec['meta']['description'] ?? 'Imported into Builder Studio'),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function specFromImportPayload(string $raw, string $filename = ''): array
    {
        $trim = ltrim($raw);
        if ($trim !== '' && ($trim[0] === '{' || $trim[0] === '[')) {
            $decoded = json_decode($raw, true);
            if (!is_array($decoded)) {
                throw new \InvalidArgumentException('Invalid JSON project file.');
            }
            if (is_array($decoded['spec'] ?? null)) {
                return PluginBuilderSpec::normalize($decoded['spec']);
            }

            return PluginBuilderSpec::normalize($decoded);
        }

        $temp = sys_get_temp_dir() . '/fpb-import-' . bin2hex(random_bytes(8));
        if (!@mkdir($temp, 0755, true)) {
            throw new \RuntimeException('Could not create a temporary import directory.');
        }
        $archive = $temp . '/upload.fpa';
        try {
            if (@file_put_contents($archive, $raw) === false) {
                throw new \RuntimeException('Could not store the uploaded archive.');
            }
            $zip = new \ZipArchive();
            $opened = $zip->open($archive);
            if ($opened !== true) {
                throw new \InvalidArgumentException('Not a valid .fpa archive or JSON file.');
            }
            $zip->setPassword(CloudPluginsController::PASSWORD);
            $extract = $temp . '/out';
            @mkdir($extract, 0755, true);
            if (!$zip->extractTo($extract)) {
                $zip->close();
                throw new \InvalidArgumentException('Could not read the .fpa archive. It may be corrupted or use a different password.');
            }
            $zip->close();
            $builder = $this->findBuilderJson($extract);
            if ($builder === null) {
                throw new \InvalidArgumentException('The archive does not contain builder.json.');
            }
            $decoded = json_decode($builder, true);
            if (!is_array($decoded)) {
                throw new \InvalidArgumentException('builder.json is invalid.');
            }
            $spec = is_array($decoded['spec'] ?? null) ? $decoded['spec'] : $decoded;

            return PluginBuilderSpec::normalize($spec);
        } finally {
            PluginBuilderInstaller::rrmdir($temp);
        }
    }

    private function findBuilderJson(string $root): ?string
    {
        $direct = $root . '/builder.json';
        if (is_file($direct)) {
            $raw = file_get_contents($direct);

            return $raw === false ? null : $raw;
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iterator as $file) {
            if ($file->isFile() && $file->getFilename() === 'builder.json') {
                $raw = file_get_contents($file->getPathname());

                return $raw === false ? null : $raw;
            }
        }

        return null;
    }

    /**
     * @param array{id: string, name: string, description: string, created_at: string, updated_at: string, demo: bool, tip_step: int, spec: array<string, mixed>} $project
     *
     * @return array{id: string, name: string, description: string, updated_at: string, created_at: string, identifier: string, demo: bool}
     */
    private function summary(array $project): array
    {
        return [
            'id' => $project['id'],
            'name' => $project['name'],
            'description' => $project['description'],
            'created_at' => $project['created_at'],
            'updated_at' => $project['updated_at'],
            'identifier' => (string) ($project['spec']['meta']['identifier'] ?? ''),
            'demo' => (bool) $project['demo'],
        ];
    }

    /**
     * @return array{id: string, name: string, description: string, created_at: string, updated_at: string, demo: bool, tip_step: int, spec: array<string, mixed>}|null
     */
    private function readFile(string $path): ?array
    {
        $raw = @file_get_contents($path);
        if ($raw === false) {
            return null;
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || !is_string($decoded['id'] ?? null) || !is_array($decoded['spec'] ?? null)) {
            return null;
        }

        return [
            'id' => $decoded['id'],
            'name' => $this->str($decoded['name'] ?? 'Untitled project', 120) ?: 'Untitled project',
            'description' => $this->str($decoded['description'] ?? '', 500),
            'created_at' => $this->str($decoded['created_at'] ?? gmdate('c'), 40),
            'updated_at' => $this->str($decoded['updated_at'] ?? gmdate('c'), 40),
            'demo' => (bool) ($decoded['demo'] ?? false),
            'tip_step' => max(0, min(3, (int) ($decoded['tip_step'] ?? 0))),
            'spec' => PluginBuilderSpec::normalize($decoded['spec']),
        ];
    }

    /**
     * @param array{id: string, name: string, description: string, created_at: string, updated_at: string, demo: bool, tip_step: int, spec: array<string, mixed>} $project
     */
    private function write(array $project): void
    {
        $this->ensureDir();
        $json = json_encode($project, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            throw new \RuntimeException('Could not encode the project.');
        }
        if (@file_put_contents($this->path($project['id']), $json) === false) {
            throw new \RuntimeException('Could not save the project.');
        }
    }

    private function path(string $id): string
    {
        return $this->dir . '/' . $id . '.json';
    }

    private function newId(): string
    {
        for ($i = 0; $i < 8; ++$i) {
            $id = 'p_' . bin2hex(random_bytes(4));
            if (!is_file($this->path($id))) {
                return $id;
            }
        }

        return 'p_' . str_replace('.', '', uniqid('', true));
    }

    private function isSafeId(string $id): bool
    {
        return preg_match(self::ID_REGEX, $id) === 1;
    }

    private function ensureDir(): void
    {
        if (is_dir($this->dir)) {
            return;
        }
        if (!@mkdir($this->dir, 0755, true) && !is_dir($this->dir)) {
            throw new \RuntimeException('Could not create the builder projects directory.');
        }
        @file_put_contents($this->dir . '/.gitignore', "*\n!.gitignore\n");
    }

    private function str(mixed $value, int $max): string
    {
        $text = is_string($value) ? trim($value) : '';
        if (strlen($text) > $max) {
            return substr($text, 0, $max);
        }

        return $text;
    }
}
