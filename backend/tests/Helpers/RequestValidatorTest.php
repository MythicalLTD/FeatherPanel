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

use PHPUnit\Framework\TestCase;
use App\Helpers\Validation\RequestValidator;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

class RequestValidatorTest extends TestCase
{
    public function testValidDataReturnsOnlyRuledFieldsTrimmed(): void
    {
        $result = RequestValidator::data(
            ['name' => '  Main  ', 'password' => ' secret ', 'is_admin' => true],
            ['name' => 'required|string|max:255', 'password' => 'required|string']
        );

        $this->assertIsArray($result);
        $this->assertSame(['name' => 'Main', 'password' => ' secret '], $result);
    }

    public function testFailureReturns422WithEveryFieldError(): void
    {
        $result = RequestValidator::data(
            ['name' => 'a', 'port' => 70000],
            ['name' => 'required|string|min:2', 'port' => 'required|port', 'email' => 'required|email']
        );

        $this->assertInstanceOf(Response::class, $result);
        $this->assertSame(422, $result->getStatusCode());
        $body = json_decode((string) $result->getContent(), true);

        $this->assertFalse($body['success']);
        $this->assertSame('INVALID_DATA_LENGTH', $body['error_code']);
        $this->assertSame('The name field must be at least 2 characters.', $body['error_message']);
        $this->assertSame(['name', 'port', 'email'], array_keys($body['data']['errors']));
        $this->assertCount(3, $body['errors']);
        $this->assertSame('port', $body['errors'][1]['field']);
        $this->assertSame('INVALID_DATA_TYPE', $body['errors'][1]['code']);
        $this->assertSame('MISSING_REQUIRED_FIELDS', $body['errors'][2]['code']);
    }

    public function testWhitespaceOnlyIsMissing(): void
    {
        $result = RequestValidator::data(['name' => '   '], ['name' => 'required|string']);
        $body = json_decode((string) $result->getContent(), true);
        $this->assertSame('MISSING_REQUIRED_FIELDS', $body['error_code']);
    }

    public function testJsonRejectsMalformedAndNonObjectBodies(): void
    {
        foreach (['{bad json', '[1,2,3]', '"text"', '42'] as $raw) {
            $request = Request::create('/test', 'POST', [], [], [], [], $raw);
            $result = RequestValidator::json($request, ['name' => 'sometimes|string']);
            $this->assertInstanceOf(Response::class, $result, $raw);
            $this->assertSame(400, $result->getStatusCode(), $raw);
            $this->assertSame('INVALID_JSON', json_decode((string) $result->getContent(), true)['error_code'], $raw);
        }
    }

    public function testJsonRejectsTooDeepBodies(): void
    {
        $raw = str_repeat('{"a":', 100) . '1' . str_repeat('}', 100);
        $result = RequestValidator::json(Request::create('/test', 'POST', [], [], [], [], $raw), []);
        $this->assertInstanceOf(Response::class, $result);
        $this->assertSame(400, $result->getStatusCode());
    }

    public function testJsonEmptyBody(): void
    {
        $request = Request::create('/test', 'PATCH', [], [], [], [], '');
        $this->assertInstanceOf(Response::class, RequestValidator::json($request, []));
        $this->assertSame([], RequestValidator::json($request, ['name' => 'sometimes|string'], allowEmpty: true));
    }

    public function testQueryValidation(): void
    {
        $request = Request::create('/test?page=0&limit=10', 'GET');
        $result = RequestValidator::query($request, ['page' => 'integer|min:1', 'limit' => 'integer|max:100']);
        $this->assertInstanceOf(Response::class, $result);
        $this->assertSame('page', json_decode((string) $result->getContent(), true)['errors'][0]['field']);
    }

    public function testCustomRules(): void
    {
        $rules = ['host' => 'host', 'hostname' => 'hostname', 'port' => 'port', 'text' => 'no_control_chars', 'line' => 'single_line'];

        $valid = RequestValidator::data([
            'host' => '10.0.0.1',
            'hostname' => 'node-1.example.com',
            'port' => '8080',
            'text' => "line one\nline two\ttabbed",
            'line' => 'one line',
        ], $rules);
        $this->assertIsArray($valid);

        foreach ([
            ['host' => 'not a host'],
            ['hostname' => '-bad-.example.com'],
            ['hostname' => str_repeat('a', 64) . '.com'],
            ['port' => 0],
            ['port' => '65536'],
            ['port' => '80a'],
            ['text' => "nul\x00byte"],
            ['line' => "two\nlines"],
        ] as $input) {
            $this->assertInstanceOf(Response::class, RequestValidator::data($input, $rules), json_encode($input));
        }
    }

    public function testMaxBytesCountsBytesNotCharacters(): void
    {
        $this->assertIsArray(RequestValidator::data(['text' => str_repeat('a', 10)], ['text' => 'string|max_bytes:10']));
        $result = RequestValidator::data(['text' => str_repeat('é', 6)], ['text' => 'string|max_bytes:10']);
        $this->assertInstanceOf(Response::class, $result);
        $body = json_decode((string) $result->getContent(), true);
        $this->assertSame('INVALID_DATA_LENGTH', $body['error_code']);
        $this->assertSame('The text field is too long (at most 10 bytes).', $body['error_message']);
    }

    public function testInvalidRulesAreAProgrammingError(): void
    {
        $this->expectException(LogicException::class);
        RequestValidator::data(['id' => 1], ['id' => 'exists:users,id']);
    }

    public function testFactoryIsShared(): void
    {
        $this->assertSame(RequestValidator::factory(), RequestValidator::factory());
    }
}
