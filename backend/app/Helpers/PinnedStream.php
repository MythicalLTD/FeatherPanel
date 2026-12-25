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

namespace App\Helpers;

use GuzzleHttp\Client;
use GuzzleHttp\Psr7\Utils;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\PumpStream;
use Psr\Http\Message\ResponseInterface;
use GuzzleHttp\Handler\CurlMultiHandler;

/**
 * Streamed HTTP requests that keep the addresses pinned with CURLOPT_RESOLVE.
 *
 * Guzzle's own 'stream' option switches to the PHP stream handler, which ignores every
 * cURL option and resolves the host again, so a DNS answer that changed after the address
 * check (DNS rebinding) could reach an internal host. Here the transfer stays on cURL and
 * only advances while the body is being read.
 */
final class PinnedStream
{
    /**
     * Send a request and return as soon as the response headers are in.
     * 'read_timeout' limits the wait for the next piece of the body, in seconds.
     *
     * @param array<string, mixed> $options Guzzle options including the 'curl' pin
     *
     * @throws \Throwable when the request fails before a response arrives
     */
    public static function request(string $method, string $url, array $options): ResponseInterface
    {
        $readTimeout = (float) ($options['read_timeout'] ?? 0);
        unset($options['stream'], $options['read_timeout']);

        $state = new class () {
            public string $buffer = '';
            public bool $done = false;
            public ?\Throwable $error = null;
            public ?ResponseInterface $head = null;
        };
        $handler = new CurlMultiHandler();
        $client = new Client(['handler' => HandlerStack::create($handler)]);
        $promise = $client->requestAsync($method, $url, [
            'on_headers' => static function (ResponseInterface $response) use ($state): void {
                // Skip interim responses such as 100 Continue.
                if ($response->getStatusCode() >= 200) {
                    $state->head = $response;
                }
            },
            'sink' => FnStream::decorate(Utils::streamFor(''), [
                'write' => static function (string $chunk) use ($state): int {
                    $state->buffer .= $chunk;

                    return strlen($chunk);
                },
            ]),
        ] + $options);
        $promise->then(
            static function (ResponseInterface $response) use ($state): void {
                $state->head ??= $response;
                $state->done = true;
            },
            static function (mixed $reason) use ($state): void {
                $state->error = $reason instanceof \Throwable ? $reason : new \RuntimeException('HTTP request failed');
                $state->done = true;
            }
        );

        while ($state->head === null && !$state->done) {
            $handler->tick();
        }
        if ($state->head === null) {
            throw $state->error ?? new \RuntimeException('HTTP request failed');
        }

        $pump = new PumpStream(static function () use ($state, $handler, $readTimeout): string | false {
            $started = microtime(true);
            while ($state->buffer === '' && !$state->done) {
                if ($readTimeout > 0 && microtime(true) - $started > $readTimeout) {
                    throw new \RuntimeException('Timed out while reading the response');
                }
                $handler->tick();
            }
            if ($state->buffer === '') {
                if ($state->error !== null) {
                    throw $state->error;
                }

                return false;
            }
            $chunk = $state->buffer;
            $state->buffer = '';

            return $chunk;
        });

        return $state->head->withBody(FnStream::decorate($pump, [
            'close' => static function () use ($promise, $pump): void {
                // Stops the transfer when the caller does not want the rest.
                $promise->cancel();
                $pump->close();
            },
        ]));
    }

    /**
     * Read at most $maxBytes of the body, then drop the rest of the transfer. A body that
     * breaks off returns what was read so far: the status is already known by then.
     */
    public static function readLimited(ResponseInterface $response, int $maxBytes): string
    {
        $body = $response->getBody();
        $read = '';
        try {
            while (!$body->eof() && strlen($read) < $maxBytes) {
                $chunk = $body->read(min(8192, $maxBytes - strlen($read)));
                if ($chunk === '') {
                    break;
                }
                $read .= $chunk;
            }
        } catch (\Throwable) {
        } finally {
            $body->close();
        }

        return $read;
    }
}
