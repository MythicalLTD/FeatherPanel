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

namespace App\Tests\Services\Dns\Support;

/**
 * In-memory DNS transport: records every call, never opens a socket.
 *
 * @phpstan-type Call array{method: string, url: string, headers: array<string, string>, json: ?array<mixed>}
 */
final class CapturingDnsTransport
{
    /** @var list<Call> */
    public array $calls = [];

    /** @var (callable(string, string, array<string, string>, ?array<mixed>): array{status: int, body: mixed})|null */
    private $responder;

    /**
     * @param (callable(string, string, array<string, string>, ?array<mixed>): array{status: int, body: mixed})|null $responder
     */
    public function __construct(?callable $responder = null)
    {
        $this->responder = $responder;
    }

    /**
     * @param array<string, string> $headers
     * @param array<mixed>|null $json
     *
     * @return array{status: int, body: mixed}
     */
    public function __invoke(string $method, string $url, array $headers, ?array $json): array
    {
        $this->calls[] = [
            'method' => $method,
            'url' => $url,
            'headers' => $headers,
            'json' => $json,
        ];
        if ($this->responder !== null) {
            return ($this->responder)($method, $url, $headers, $json);
        }

        return ['status' => 200, 'body' => []];
    }

    /**
     * @return Call|null
     */
    public function last(): ?array
    {
        return $this->calls === [] ? null : $this->calls[array_key_last($this->calls)];
    }

    /**
     * @return list<Call>
     */
    public function ofMethod(string $method): array
    {
        return array_values(array_filter($this->calls, static fn (array $c): bool => $c['method'] === $method));
    }
}
