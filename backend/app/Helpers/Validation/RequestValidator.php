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

namespace App\Helpers\Validation;

use App\Helpers\DomainName;
use App\Helpers\ApiResponse;
use Illuminate\Validation\Factory;
use Illuminate\Validation\Validator;
use Illuminate\Translation\Translator;
use Illuminate\Translation\ArrayLoader;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Declarative request validation, in the style of Laravel's $request->validate().
 *
 *     $data = RequestValidator::json($request, [
 *         'name' => 'required|string|min:2|max:255',
 *         'description' => 'nullable|string|max:65535',
 *         'port' => 'required|port',
 *     ]);
 *     if ($data instanceof Response) {
 *         return $data; // 400 for a malformed body, 422 with per-field errors otherwise
 *     }
 *
 * The returned array holds only the fields named in the rules (extra keys are dropped),
 * with surrounding whitespace trimmed from strings, except password-like fields.
 *
 * Every Laravel rule that does not need a database works (exists/unique do not: keep those
 * lookups in the controller). FeatherPanel adds: hostname, host, port, no_control_chars,
 * single_line and max_bytes:N (byte length, for TEXT columns).
 */
final class RequestValidator
{
    /** Deepest nesting accepted in a JSON body. */
    public const MAX_JSON_DEPTH = 64;

    /** Keys whose string values are never trimmed (same list as Laravel's TrimStrings). */
    private const NO_TRIM_KEYS = [
        'password',
        'password_confirmation',
        'current_password',
        'new_password',
        'new_password_confirmation',
        'old_password',
    ];

    /** Rules whose failure means a value is missing. */
    private const MISSING_RULES = [
        'Required', 'RequiredIf', 'RequiredUnless', 'RequiredWith', 'RequiredWithAll', 'RequiredWithout',
        'RequiredWithoutAll', 'RequiredArrayKeys', 'Present', 'Filled', 'Accepted', 'AcceptedIf',
    ];

    /** Rules whose failure means a value is too short, too long, too small or too big. */
    private const LENGTH_RULES = [
        'Min', 'Max', 'Between', 'Size', 'Digits', 'DigitsBetween', 'MinDigits', 'MaxDigits', 'Gt', 'Gte', 'Lt', 'Lte', 'MaxBytes',
    ];

    private static ?Factory $factory = null;

    /**
     * Shared validator factory. Built once per process (worker mode keeps it across requests).
     */
    public static function factory(): Factory
    {
        if (self::$factory instanceof Factory) {
            return self::$factory;
        }

        $loader = new ArrayLoader();
        $loader->addMessages('en', 'validation', ValidationMessages::en());
        $factory = new Factory(new Translator($loader, 'en'));
        self::registerCustomRules($factory);

        return self::$factory = $factory;
    }

    /**
     * Build a validator for an array, for callers that want the Illuminate API directly.
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed> $rules
     * @param array<string, string> $messages
     * @param array<string, string> $attributes
     */
    public static function make(array $data, array $rules, array $messages = [], array $attributes = []): Validator
    {
        return self::factory()->make($data, $rules, $messages, $attributes);
    }

    /**
     * Validate an array. Returns the validated data, or a 422 response listing every failure.
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed> $rules
     * @param array<string, string> $messages
     * @param array<string, string> $attributes
     *
     * @return array<string, mixed>|Response
     */
    public static function data(array $data, array $rules, array $messages = [], array $attributes = [], bool $trim = true): array | Response
    {
        if ($trim) {
            $data = self::trimStrings($data);
        }

        $validator = self::make($data, $rules, $messages, $attributes);
        try {
            if ($validator->fails()) {
                return self::failedResponse($validator);
            }

            return $validator->validated();
        } catch (\BadMethodCallException | \InvalidArgumentException | \RuntimeException $e) {
            // A rule the factory cannot run (typo, or a database rule). This is a bug in the
            // caller, not in the user's input, so do not blame the input.
            throw new \LogicException('Invalid validation rules: ' . $e->getMessage(), 0, $e);
        }
    }

    /**
     * Decode the JSON body and validate it.
     *
     * @param array<string, mixed> $rules
     * @param array<string, string> $messages
     * @param array<string, string> $attributes
     * @param bool $allowEmpty treat an empty body as {} (for endpoints where every field is optional)
     *
     * @return array<string, mixed>|Response
     */
    public static function json(Request $request, array $rules, array $messages = [], array $attributes = [], bool $allowEmpty = false): array | Response
    {
        $body = self::decodeJson($request, $allowEmpty);
        if ($body instanceof Response) {
            return $body;
        }

        return self::data($body, $rules, $messages, $attributes);
    }

    /**
     * Validate the query string.
     *
     * @param array<string, mixed> $rules
     * @param array<string, string> $messages
     * @param array<string, string> $attributes
     *
     * @return array<string, mixed>|Response
     */
    public static function query(Request $request, array $rules, array $messages = [], array $attributes = []): array | Response
    {
        return self::data($request->query->all(), $rules, $messages, $attributes);
    }

    /**
     * Decode a JSON object body. Returns 400 INVALID_JSON for malformed or non-object bodies.
     *
     * @return array<string, mixed>|Response
     */
    public static function decodeJson(Request $request, bool $allowEmpty = false): array | Response
    {
        $raw = (string) $request->getContent();
        if (trim($raw) === '') {
            return $allowEmpty ? [] : ApiResponse::error('Request body must be a JSON object', 'INVALID_JSON', 400);
        }

        try {
            $decoded = json_decode($raw, true, self::MAX_JSON_DEPTH, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (\JsonException) {
            return ApiResponse::error('Invalid JSON in request body', 'INVALID_JSON', 400);
        }

        if (!is_array($decoded) || (array_is_list($decoded) && $decoded !== [])) {
            return ApiResponse::error('Request body must be a JSON object', 'INVALID_JSON', 400);
        }

        return $decoded;
    }

    /**
     * Turn a failed validator into the API error response.
     */
    public static function failedResponse(Validator $validator, int $status = 422): Response
    {
        $messages = $validator->errors()->toArray();
        $codes = [];
        foreach ($validator->failed() as $field => $rules) {
            $codes[$field] = self::codeForRule((string) array_key_first($rules));
        }
        // Order codes like the messages so the first message and the top-level code agree.
        $firstField = array_key_first($messages);
        $topCode = $firstField !== null ? ($codes[$firstField] ?? 'VALIDATION_FAILED') : 'VALIDATION_FAILED';

        return ApiResponse::validationError($messages, $topCode, $status, $codes);
    }

    /**
     * Map a failed rule to one of the panel's existing error codes, so clients that already
     * know MISSING_REQUIRED_FIELDS / INVALID_DATA_LENGTH / INVALID_DATA_TYPE keep working.
     */
    public static function codeForRule(string $rule): string
    {
        if (in_array($rule, self::MISSING_RULES, true)) {
            return 'MISSING_REQUIRED_FIELDS';
        }
        if (in_array($rule, self::LENGTH_RULES, true)) {
            return 'INVALID_DATA_LENGTH';
        }

        return 'INVALID_DATA_TYPE';
    }

    /**
     * Trim surrounding whitespace from every string, except password-like fields.
     *
     * @param array<mixed> $data
     *
     * @return array<mixed>
     */
    public static function trimStrings(array $data): array
    {
        foreach ($data as $key => $value) {
            if (is_string($value)) {
                if (!is_string($key) || !in_array(strtolower($key), self::NO_TRIM_KEYS, true)) {
                    $data[$key] = trim($value);
                }
            } elseif (is_array($value)) {
                $data[$key] = self::trimStrings($value);
            }
        }

        return $data;
    }

    public static function isValidHostname(mixed $value): bool
    {
        if (!is_string($value) || $value === '' || strlen($value) > 253) {
            return false;
        }
        $ascii = DomainName::toAscii($value);
        if ($ascii === '' || strlen($ascii) > 253) {
            return false;
        }

        return (bool) preg_match('/^(?=.{1,253}$)(?!-)[a-z0-9-]{1,63}(?<!-)(\.(?!-)[a-z0-9-]{1,63}(?<!-))*$/', $ascii);
    }

    public static function isValidPort(mixed $value): bool
    {
        if (is_int($value)) {
            return $value >= 1 && $value <= 65535;
        }
        if (is_string($value) && ctype_digit($value) && strlen($value) <= 5) {
            $port = (int) $value;

            return $port >= 1 && $port <= 65535;
        }

        return false;
    }

    private static function registerCustomRules(Factory $factory): void
    {
        $factory->extend('hostname', static fn (string $attribute, mixed $value): bool => self::isValidHostname($value));
        $factory->extend(
            'host',
            static fn (string $attribute, mixed $value): bool => is_string($value)
                && (filter_var($value, FILTER_VALIDATE_IP) !== false || self::isValidHostname($value))
        );
        $factory->extend('port', static fn (string $attribute, mixed $value): bool => self::isValidPort($value));
        // Tabs and line breaks are allowed; NUL and the other control characters are not.
        $factory->extend(
            'no_control_chars',
            static fn (string $attribute, mixed $value): bool => !is_string($value) || !preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value)
        );
        // Byte length, for TEXT-style columns whose limit is in bytes (e.g. max_bytes:65535).
        $factory->extend(
            'max_bytes',
            static fn (string $attribute, mixed $value, array $parameters): bool => !is_string($value)
                || strlen($value) <= (int) ($parameters[0] ?? 0)
        );
        $factory->replacer('max_bytes', static fn (string $message, string $attribute, string $rule, array $parameters): string => str_replace(':max', (string) ($parameters[0] ?? ''), $message));
        $factory->extend(
            'single_line',
            static fn (string $attribute, mixed $value): bool => !is_string($value) || !preg_match('/[\x00-\x1F\x7F]/', $value)
        );
    }
}
