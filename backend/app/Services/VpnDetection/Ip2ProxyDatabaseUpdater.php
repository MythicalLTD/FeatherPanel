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

namespace App\Services\VpnDetection;

use GuzzleHttp\Client;
use GuzzleHttp\RequestOptions;
use GuzzleHttp\ClientInterface;

/**
 * Keeps the offline IP2Proxy database current (https://www.ip2location.com/free/downloader).
 */
class Ip2ProxyDatabaseUpdater
{
    public const OFF = 'off';

    /** Database codes that can be downloaded. PX1 is missing because it has no proxy types. */
    public const DATABASES = [
        'PX2LITEBIN', 'PX2BIN', 'PX3BIN', 'PX4BIN', 'PX5BIN', 'PX6BIN',
        'PX7BIN', 'PX8BIN', 'PX9BIN', 'PX10BIN', 'PX11BIN', 'PX12BIN',
    ];

    private const DOWNLOAD_URL = 'https://www.ip2location.com/download';
    private const DATABASE_FILE = 'auto-update.BIN';
    private const STATE_FILE = '.auto-update.json';
    private const TEMP_PREFIX = '.auto-update-';

    private const UPDATE_SECONDS = 86400;
    /** Downloads per account are limited, so a failure is not repeated every minute. */
    private const RETRY_SECONDS = 21600;

    private string $directory;

    private ClientInterface $httpClient;

    public function __construct(?string $directory = null, ?ClientInterface $httpClient = null)
    {
        $this->directory = $directory ?? Ip2ProxyDatabaseService::defaultDirectory();
        // The cron runner is stopped after 15 minutes and other tasks follow, so stay well below that.
        $this->httpClient = $httpClient ?? new Client([
            'connect_timeout' => 10,
            'timeout' => 300,
            'http_errors' => false,
        ]);
    }

    /**
     * Whether an update should start now. A changed token or database is tried at once.
     */
    public function isDue(string $token, string $database, ?int $now = null): bool
    {
        $state = $this->readState();

        return ($state['key'] ?? null) !== self::stateKey($token, $database) || ($now ?? time()) >= (int) ($state['next'] ?? 0);
    }

    /**
     * Download, check and install the database. The current one is kept when anything fails.
     *
     * @return ?string Error message, or null on success
     */
    public function update(string $token, string $database): ?string
    {
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0755, true) && !is_dir($this->directory)) {
            return 'Cannot create storage/data/ip2proxy';
        }

        // Written first, so an interrupted run also waits before it uses up another download.
        if (!$this->writeState($token, $database, self::RETRY_SECONDS, 'The download is still running or was interrupted')) {
            return 'Cannot write to storage/data/ip2proxy';
        }

        $error = null;
        try {
            $this->install($token, $database);
        } catch (\Throwable $e) {
            // Guzzle puts the full URL, and with it the token, in its messages.
            $error = str_replace($token, '[token]', (string) preg_replace('#https?://\S+#i', '[url]', $e->getMessage()));
        } finally {
            $this->removeTempFiles();
        }
        $this->writeState($token, $database, $error === null ? self::UPDATE_SECONDS : self::RETRY_SECONDS, $error);

        return $error;
    }

    /**
     * Why the last update failed, or null when it worked or none ran yet.
     */
    public function lastError(): ?string
    {
        $error = $this->readState()['error'] ?? null;

        return is_string($error) ? $error : null;
    }

    private function install(string $token, string $database): void
    {
        $this->removeTempFiles();
        $archive = $this->directory . '/' . self::TEMP_PREFIX . 'archive';
        $extracted = $this->directory . '/' . self::TEMP_PREFIX . 'database';

        $response = $this->httpClient->request('GET', self::DOWNLOAD_URL, [
            RequestOptions::QUERY => ['token' => $token, 'file' => $database],
            RequestOptions::SINK => $archive,
            RequestOptions::ALLOW_REDIRECTS => ['max' => 5, 'protocols' => ['https']],
        ]);
        if ($response->getStatusCode() !== 200) {
            throw new \RuntimeException('Download failed (HTTP ' . $response->getStatusCode() . ')');
        }

        $this->extract($archive, $extracted);

        $problem = (new Ip2ProxyDatabaseService($this->directory))->problem($extracted);
        if ($problem !== null) {
            throw new \RuntimeException($problem);
        }
        // Atomic, so a lookup that runs meanwhile sees either the old or the new database.
        if (!@rename($extracted, $this->directory . '/' . self::DATABASE_FILE)) {
            throw new \RuntimeException('Cannot replace the database file');
        }
    }

    private function extract(string $archive, string $target): void
    {
        $zip = new \ZipArchive();
        if ($zip->open($archive, \ZipArchive::RDONLY) !== true) {
            // Refusals such as "NO PERMISSION" are sent as plain text with status 200.
            $text = trim((string) preg_replace('/\s+/', ' ', strip_tags((string) @file_get_contents($archive, false, null, 0, 200))));
            throw new \RuntimeException(
                $text !== '' && preg_match('/^[\x20-\x7E]+$/', $text) === 1 ? 'IP2Location answered: ' . $text : 'The download is not a zip archive'
            );
        }

        try {
            for ($index = 0; $index < $zip->numFiles; ++$index) {
                $entry = $zip->statIndex($index);
                if ($entry === false || preg_match('/\.bin$/i', $entry['name']) !== 1) {
                    continue;
                }
                $source = $zip->getStreamIndex($index);
                $destination = @fopen($target, 'wb');
                if ($source === false || $destination === false) {
                    throw new \RuntimeException('Cannot extract the database');
                }
                $copied = stream_copy_to_stream($source, $destination);
                fclose($source);
                if (!fclose($destination) || $copied !== $entry['size']) {
                    throw new \RuntimeException('The database could not be extracted completely');
                }

                return;
            }
        } finally {
            $zip->close();
        }

        throw new \RuntimeException('The archive has no .BIN file');
    }

    private function removeTempFiles(): void
    {
        foreach (glob($this->directory . '/' . self::TEMP_PREFIX . '*') ?: [] as $file) {
            @unlink($file);
        }
    }

    private static function stateKey(string $token, string $database): string
    {
        return hash('sha256', $database . '|' . $token);
    }

    private function readState(): array
    {
        $state = json_decode((string) @file_get_contents($this->directory . '/' . self::STATE_FILE), true);

        return is_array($state) ? $state : [];
    }

    private function writeState(string $token, string $database, int $wait, ?string $error): bool
    {
        return @file_put_contents($this->directory . '/' . self::STATE_FILE, json_encode([
            'key' => self::stateKey($token, $database),
            'next' => time() + $wait,
            'error' => $error,
        ], JSON_INVALID_UTF8_SUBSTITUTE)) !== false;
    }
}
