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

use App\Plugins\PluginConfig;
use App\Plugins\PluginHelper;
use App\Controllers\Admin\CloudPluginsController;

/**
 * Installs a generated plugin into the addons directory and packages it as .fpa.
 */
class PluginBuilderInstaller
{
    private string $addonsDir;

    public function __construct(?string $addonsDir = null)
    {
        $this->addonsDir = rtrim($addonsDir ?? (defined('APP_ADDONS_DIR') ? APP_ADDONS_DIR : PluginHelper::getPluginsDir()), '/');
    }

    public function addonsDir(): string
    {
        return $this->addonsDir;
    }

    /**
     * @return array{identifier: string, exists: bool, has_builder: bool, plugin_dir: string}|null
     */
    public function inspect(string $identifier): ?array
    {
        if (!$this->isSafeIdentifier($identifier)) {
            return null;
        }
        $dir = $this->pluginDir($identifier, false);
        $exists = is_dir($dir);

        return [
            'identifier' => $identifier,
            'exists' => $exists,
            'has_builder' => $exists && is_file($dir . '/builder.json'),
            'plugin_dir' => $dir,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function loadSpec(string $identifier): ?array
    {
        $info = $this->inspect($identifier);
        if ($info === null || !$info['has_builder']) {
            return null;
        }
        $raw = file_get_contents($info['plugin_dir'] . '/builder.json');
        if ($raw === false) {
            return null;
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return null;
        }
        $spec = is_array($decoded['spec'] ?? null) ? $decoded['spec'] : $decoded;

        return PluginBuilderSpec::normalize($spec);
    }

    /**
     * @return array<string, string>
     */
    public function readFiles(string $identifier, int $maxBytes = 200000): array
    {
        $info = $this->inspect($identifier);
        if ($info === null || !$info['exists']) {
            return [];
        }

        return self::collectFiles($info['plugin_dir'], $maxBytes);
    }

    /**
     * Write the generated files of a normalized, validated spec into a fresh staging directory.
     * When updating a builder plugin, previous SQL migrations are kept and any new
     * tables or columns are written as a new numbered migration so they actually run.
     *
     * @param array<string, mixed> $spec
     *
     * @return array{identifier: string, dir: string, files: list<string>, migrations: list<string>, migration_warnings: list<string>}
     */
    public function stage(array $spec, bool $force = false): array
    {
        $generated = PluginBuilderGenerator::generate($spec);
        $identifier = $generated['identifier'];
        $files = $generated['files'];
        $info = $this->inspect($identifier);
        if ($info === null) {
            throw new \InvalidArgumentException('Invalid plugin identifier.');
        }
        if ($info['exists'] && !$info['has_builder'] && !$force) {
            throw new PluginBuilderConflictException('A plugin with this identifier already exists and was not created by the builder.');
        }

        $migrations = [];
        $warnings = [];
        if ($info['exists'] && $info['has_builder']) {
            $existing = [];
            $migDir = $info['plugin_dir'] . '/Migrations';
            if (is_dir($migDir)) {
                foreach (scandir($migDir) ?: [] as $file) {
                    if ($file === '.' || $file === '..' || pathinfo($file, PATHINFO_EXTENSION) !== 'sql') {
                        continue;
                    }
                    $full = $migDir . '/' . $file;
                    if (!is_file($full)) {
                        continue;
                    }
                    $existing[] = $file;
                    $key = 'Migrations/' . $file;
                    if (!isset($files[$key])) {
                        $contents = file_get_contents($full);
                        if ($contents !== false) {
                            $files[$key] = $contents;
                        }
                    }
                }
            }
            $previous = $this->loadSpec($identifier) ?? ['tables' => []];
            $upgrade = PluginBuilderGenerator::schemaUpgrade($spec, $previous, $existing);
            if ($upgrade !== null) {
                $warnings = $upgrade['warnings'];
                if ($upgrade['path'] !== '' && $upgrade['sql'] !== '') {
                    $files[$upgrade['path']] = $upgrade['sql'];
                    $migrations[] = $upgrade['path'];
                }
            }
        }

        $dir = sys_get_temp_dir() . '/fpb-install-' . $identifier . '-' . bin2hex(random_bytes(8));
        if (!@mkdir($dir, 0755, true)) {
            throw new \RuntimeException('Failed to create a staging directory.');
        }
        $this->writeFiles($dir, $files);
        $buildWarning = $this->maybeBuildReactApp($dir, $spec);
        if ($buildWarning !== null) {
            $warnings[] = $buildWarning;
        }

        return [
            'identifier' => $identifier,
            'dir' => $dir,
            'files' => array_keys($files),
            'migrations' => $migrations,
            'migration_warnings' => $warnings,
        ];
    }

    /**
     * @param array<string, string> $files
     */
    public function writeFiles(string $dir, array $files): void
    {
        foreach ($files as $relative => $content) {
            $target = $this->safeJoin($dir, $relative);
            $parent = dirname($target);
            if (!is_dir($parent) && !@mkdir($parent, 0755, true) && !is_dir($parent)) {
                throw new \RuntimeException('Failed to create ' . $relative);
            }
            if (file_put_contents($target, $content) === false) {
                throw new \RuntimeException('Failed to write ' . $relative);
            }
        }
    }

    /**
     * Build a password-protected .fpa archive from a generated spec or an installed plugin.
     *
     * @param array<string, mixed>|null $spec
     *
     * @return array{filename: string, contents: string, entries: list<string>}
     */
    public function export(?array $spec, ?string $identifier = null): array
    {
        $tempRoot = sys_get_temp_dir() . '/fpb-export-' . bin2hex(random_bytes(8));
        if (!@mkdir($tempRoot, 0755, true)) {
            throw new \RuntimeException('Failed to create a temporary export directory.');
        }

        try {
            if ($spec !== null) {
                $generated = PluginBuilderGenerator::generate($spec);
                $identifier = $generated['identifier'];
                $source = $tempRoot . '/src';
                $this->writeFiles($source, $generated['files']);
            } else {
                if ($identifier === null || !$this->isSafeIdentifier($identifier)) {
                    throw new \InvalidArgumentException('A valid identifier is required to export an installed plugin.');
                }
                $installed = $this->pluginDir($identifier, false);
                if (!is_dir($installed)) {
                    throw new PluginBuilderNotFoundException('Plugin not found.');
                }
                $source = $installed;
            }

            $archive = $tempRoot . '/' . $identifier . '.fpa';
            $entries = $this->zipDirectory($source, $archive, CloudPluginsController::PASSWORD);
            $contents = file_get_contents($archive);
            if ($contents === false) {
                throw new \RuntimeException('Failed to read the export archive.');
            }

            return [
                'filename' => $identifier . '.fpa',
                'contents' => $contents,
                'entries' => $entries,
            ];
        } finally {
            self::rrmdir($tempRoot);
        }
    }

    /**
     * @return list<string> entry names
     */
    public function zipDirectory(string $source, string $archive, string $password): array
    {
        $source = rtrim($source, '/');
        $zip = new \ZipArchive();
        if ($zip->open($archive, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('Failed to create the .fpa archive.');
        }
        if ($password !== '') {
            $zip->setPassword($password);
        }
        $entries = [];
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($source, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($files as $file) {
            $full = $file->getPathname();
            $relative = substr($full, strlen($source) + 1);
            $relative = str_replace('\\', '/', $relative);
            if ($relative === '' || str_starts_with($relative, 'Storage/') || $relative === 'Storage') {
                continue;
            }
            if ($file->isDir()) {
                $zip->addEmptyDir($relative);
                $entries[] = rtrim($relative, '/') . '/';
                continue;
            }
            if (!$file->isFile()) {
                continue;
            }
            $zip->addFile($full, $relative);
            if ($password !== '') {
                $zip->setEncryptionName($relative, \ZipArchive::EM_AES_256);
            }
            $entries[] = $relative;
        }
        $zip->close();
        sort($entries);

        return $entries;
    }

    public function isSafeIdentifier(string $identifier): bool
    {
        return preg_match(PluginBuilderSpec::IDENTIFIER_REGEX, $identifier) === 1
            && PluginConfig::isValidIdentifier($identifier);
    }

    /**
     * @param array<string, string> $files
     *
     * @return list<array{path: string, language: string, bytes: int, content: string}>
     */
    public static function fileTree(array $files): array
    {
        $tree = [];
        foreach ($files as $path => $content) {
            $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
            $language = match ($ext) {
                'php' => 'php',
                'yml', 'yaml' => 'yaml',
                'json' => 'json',
                'sql' => 'sql',
                'html', 'htm' => 'html',
                'js' => 'javascript',
                'css' => 'css',
                'md' => 'markdown',
                default => 'text',
            };
            $tree[] = [
                'path' => $path,
                'language' => $language,
                'bytes' => strlen($content),
                'content' => $content,
            ];
        }
        usort($tree, static fn (array $a, array $b): int => $a['path'] <=> $b['path']);

        return $tree;
    }

    /**
     * @return array<string, string>
     */
    public static function collectFiles(string $root, int $maxBytes = 200000): array
    {
        $root = rtrim($root, '/');
        $out = [];
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::LEAVES_ONLY
        );
        foreach ($files as $file) {
            if (!$file->isFile()) {
                continue;
            }
            $relative = substr($file->getPathname(), strlen($root) + 1);
            $relative = str_replace('\\', '/', $relative);
            if (str_starts_with($relative, 'Storage/')) {
                continue;
            }
            if ($file->getSize() > $maxBytes) {
                $out[$relative] = '// File is too large to preview (' . $file->getSize() . " bytes).\n";
                continue;
            }
            $content = file_get_contents($file->getPathname());
            $out[$relative] = $content === false ? '' : $content;
        }
        ksort($out);

        return $out;
    }

    public static function rrmdir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($dir);
    }

    /**
     * @param array<string, mixed> $spec
     */
    private function maybeBuildReactApp(string $dir, array $spec): ?string
    {
        if (($spec['frontend']['mode'] ?? 'html') !== 'react') {
            return null;
        }
        $appDir = $dir . '/Frontend/App';
        if (!is_dir($appDir) || !is_file($appDir . '/package.json')) {
            return 'React frontend sources were written; run npm ci && npm run build in Frontend/App.';
        }
        $npm = trim((string) shell_exec('command -v npm 2>/dev/null'));
        if ($npm === '') {
            return 'npm was not found; React sources were installed but not built (build_required).';
        }
        $commands = [
            'cd ' . escapeshellarg($appDir) . ' && npm ci --omit=dev 2>&1',
            'cd ' . escapeshellarg($appDir) . ' && npm run build 2>&1',
        ];
        // Prefer npm install when lockfile is absent.
        if (!is_file($appDir . '/package-lock.json')) {
            $commands[0] = 'cd ' . escapeshellarg($appDir) . ' && npm install 2>&1';
        }
        foreach ($commands as $command) {
            $output = [];
            $code = 0;
            exec($command, $output, $code);
            if ($code !== 0) {
                return 'React build failed (build_required): ' . implode(' ', array_slice($output, -8));
            }
        }

        return null;
    }

    private function pluginDir(string $identifier, bool $mustExist): string
    {
        if (!$this->isSafeIdentifier($identifier) || $this->addonsDir === '') {
            throw new \InvalidArgumentException('Invalid plugin identifier or addons directory.');
        }
        $dir = $this->addonsDir . '/' . $identifier;
        if ($mustExist) {
            $realBase = realpath($this->addonsDir);
            $realDir = realpath($dir);
            if ($realBase === false || $realDir === false || $realDir === $realBase || !str_starts_with($realDir, $realBase . DIRECTORY_SEPARATOR)) {
                throw new \InvalidArgumentException('Plugin path is outside the addons directory.');
            }
        }

        return $dir;
    }

    private function safeJoin(string $base, string $relative): string
    {
        $relative = str_replace('\\', '/', $relative);
        if ($relative === '' || str_starts_with($relative, '/') || str_contains($relative, "\0")) {
            throw new \InvalidArgumentException('Invalid file path.');
        }
        foreach (explode('/', $relative) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                throw new \InvalidArgumentException('Invalid file path.');
            }
        }

        return rtrim($base, '/') . '/' . $relative;
    }
}
