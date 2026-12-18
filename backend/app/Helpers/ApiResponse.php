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

use Symfony\Component\HttpFoundation\Response;

class ApiResponse
{
    /**
     * Compact JSON: pretty printing roughly doubled every response body (whitespace
     * on each nested level), which costs encode time on the panel, transfer time on
     * installs without compression, and parse time in the browser.
     */
    public const PRETTYPRINT = false;

    /**
     * Flags passed to json_encode for every response. Set to JSON_PRETTY_PRINT
     * (together with PRETTYPRINT) only when debugging response bodies by hand.
     */
    private const JSON_FLAGS = 0;

    private const SECURITY_HEADERS = [
        'X-Content-Type-Options' => 'nosniff',
        'X-Frame-Options' => 'DENY',
        'Content-Security-Policy' => "default-src 'none'",
        'Referrer-Policy' => 'no-referrer',
    ];

    public static function success(?array $data = null, string $message = 'OK', int $status = 200): Response
    {
        $status = self::normalizeStatusForCdnSafeJson($status);

        return new Response(json_encode([
            'success' => true,
            'message' => $message,
            'data' => $data,
            'error' => false,
            'error_message' => null,
            'error_code' => null,
        ], self::JSON_FLAGS), $status, [
            'Content-Type' => 'application/json',
            'Access-Control-Allow-Origin' => '*',
            'Access-Control-Allow-Methods' => 'GET, POST, PUT, PATCH, DELETE, OPTIONS',
            'Access-Control-Allow-Headers' => 'Content-Type, Authorization, X-Requested-With, X-Panel-Public-Key, X-Panel-Private-Key, X-Api-Key, X-Api-Secret, X-Panel-User-Uuid',
            'Access-Control-Allow-Credentials' => 'true',
            ...self::SECURITY_HEADERS,
        ]);
    }

    public static function error(string $error_message = 'Error', ?string $error_code = null, int $status = 400, ?array $data = null): Response
    {
        $status = self::normalizeStatusForCdnSafeJson($status);

        return new Response(json_encode([
            'success' => false,
            'message' => $error_message,
            'data' => $data,
            'error' => true,
            'error_message' => $error_message,
            'error_code' => $error_code,
            'errors' => [
                [
                    'code' => $error_code,
                    'detail' => $error_message,
                    'status' => $status,
                ],
            ],
        ], self::JSON_FLAGS), $status, [
            'Content-Type' => 'application/json',
            'Access-Control-Allow-Origin' => '*',
            'Access-Control-Allow-Methods' => 'GET, POST, PUT, PATCH, DELETE, OPTIONS',
            'Access-Control-Allow-Headers' => 'Content-Type, Authorization, X-Requested-With, X-Panel-Public-Key, X-Panel-Private-Key, X-Api-Key, X-Api-Secret, X-Panel-User-Uuid',
            'Access-Control-Allow-Credentials' => 'true',
            ...self::SECURITY_HEADERS,
        ]);
    }

    public static function exception(string $message = 'Error', ?string $error = null, array $trace = []): Response
    {
        if ($error instanceof \Exception) {
            $error = $error->getMessage();
        }

        return new Response(json_encode([
            'success' => false,
            'message' => $message,
            'data' => [],
            'error' => $error,
            'error_message' => $error,
            'error_code' => null,
            'errors' => [
                [
                    'code' => 'INTERNAL_SERVER_ERROR',
                    'detail' => $error,
                    'status' => 500,
                ],
            ],
            'trace' => $trace,
        ], self::JSON_FLAGS), 500, [
            'Content-Type' => 'application/json',
            'Access-Control-Allow-Origin' => '*',
            'Access-Control-Allow-Methods' => 'GET, POST, PUT, PATCH, DELETE, OPTIONS',
            'Access-Control-Allow-Headers' => 'Content-Type, Authorization, X-Requested-With, X-Panel-Public-Key, X-Panel-Private-Key, X-Api-Key, X-Api-Secret, X-Panel-User-Uuid',
            'Access-Control-Allow-Credentials' => 'true',
        ]);
    }

    /**
     * Validation failure in the standard error envelope, Laravel style.
     *
     * Keeps the usual error_message / error_code fields (the first failure) so existing
     * clients keep working, and adds every failure per field:
     *  - data.errors: { field: [message, ...] }
     *  - errors: [{ code, detail, status, field }, ...]
     *
     * @param array<string, list<string>> $fieldErrors messages keyed by field name
     * @param array<string, string> $fieldCodes error code per field (falls back to $errorCode)
     */
    public static function validationError(array $fieldErrors, string $errorCode = 'VALIDATION_FAILED', int $status = 422, array $fieldCodes = []): Response
    {
        $status = self::normalizeStatusForCdnSafeJson($status);
        $firstField = array_key_first($fieldErrors);
        $firstMessage = $firstField !== null ? (string) ($fieldErrors[$firstField][0] ?? 'The given data was invalid.') : 'The given data was invalid.';

        $errors = [];
        foreach ($fieldErrors as $field => $messages) {
            foreach ($messages as $message) {
                $errors[] = [
                    'code' => $fieldCodes[$field] ?? $errorCode,
                    'detail' => $message,
                    'status' => $status,
                    'field' => (string) $field,
                ];
            }
        }

        return new Response(json_encode([
            'success' => false,
            'message' => $firstMessage,
            'data' => ['errors' => $fieldErrors],
            'error' => true,
            'error_message' => $firstMessage,
            'error_code' => $errorCode,
            'errors' => $errors,
        ], self::JSON_FLAGS), $status, [
            'Content-Type' => 'application/json',
            'Access-Control-Allow-Origin' => '*',
            'Access-Control-Allow-Methods' => 'GET, POST, PUT, PATCH, DELETE, OPTIONS',
            'Access-Control-Allow-Headers' => 'Content-Type, Authorization, X-Requested-With, X-Panel-Public-Key, X-Panel-Private-Key, X-Api-Key, X-Api-Secret, X-Panel-User-Uuid',
            'Access-Control-Allow-Credentials' => 'true',
            ...self::SECURITY_HEADERS,
        ]);
    }

    public static function sendManualResponse(array $data, int $status = 200): Response
    {
        $status = self::normalizeStatusForCdnSafeJson($status);

        return new Response(json_encode($data, self::JSON_FLAGS), $status, [
            'Content-Type' => 'application/json',
            'Access-Control-Allow-Origin' => '*',
            'Access-Control-Allow-Methods' => 'GET, POST, PUT, PATCH, DELETE, OPTIONS',
            'Access-Control-Allow-Headers' => 'Content-Type, Authorization, X-Requested-With, X-Panel-Public-Key, X-Panel-Private-Key, X-Api-Key, X-Api-Secret, X-Panel-User-Uuid',
            'Access-Control-Allow-Credentials' => 'true',
            ...self::SECURITY_HEADERS,
        ]);
    }

    /**
     * Some reverse proxies (notably Cloudflare) replace 502 response bodies with HTML error pages,
     * which breaks API clients expecting JSON. Never emit 502 from the panel; use 503 instead.
     */
    private static function normalizeStatusForCdnSafeJson(int $status): int
    {
        return $status === 502 ? 503 : $status;
    }
}
