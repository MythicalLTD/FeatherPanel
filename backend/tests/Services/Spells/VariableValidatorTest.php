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

namespace App\Tests\Services\Spells;

use PHPUnit\Framework\TestCase;
use App\Services\Spells\VariableValidator;
use PHPUnit\Framework\Attributes\DataProvider;

class VariableValidatorTest extends TestCase
{
    public function testRulesEmptyString(): void
    {
        $this->assertSame([], VariableValidator::rules(''));
        $this->assertSame([], VariableValidator::rules('|'));
        $this->assertSame([], VariableValidator::rules(' | | '));
    }

    public function testRulesSplitsOnPipe(): void
    {
        $this->assertSame(
            ['required', 'string', 'max:32'],
            VariableValidator::rules('required|string|max:32')
        );
    }

    public function testRulesPreservesPipesInsideRegex(): void
    {
        $this->assertSame(
            ['required', 'regex:/^(foo|bar)$/', 'max:3'],
            VariableValidator::rules('required|regex:/^(foo|bar)$/|max:3')
        );
    }

    public function testRulesPreservesPipesInsideNotRegex(): void
    {
        $this->assertSame(
            ['not_regex:/^(a|b)$/', 'string'],
            VariableValidator::rules('not_regex:/^(a|b)$/|string')
        );
    }

    public function testRulesTrimsSegments(): void
    {
        $this->assertSame(
            ['required', 'integer'],
            VariableValidator::rules(' required | integer ')
        );
    }

    public function testValidateEmptyRulesAlwaysPass(): void
    {
        $this->assertNull(VariableValidator::validate('anything', ''));
        $this->assertNull(VariableValidator::validate('', '   '));
    }

    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function validateCases(): iterable
    {
        yield 'required ok' => ['hello', 'required|string', true];
        yield 'required fail' => ['', 'required|string', false];
        yield 'nullable empty' => ['', 'nullable|string', true];
        yield 'in list ok' => ['https', 'required|string|in:http,https', true];
        yield 'in list fail' => ['ftp', 'in:http,https', false];
        yield 'integer ok' => ['3', 'integer', true];
        yield 'integer fail' => ['1.5', 'integer', false];
        yield 'numeric range ok' => ['-1.5', 'required|numeric|min:-2|max:3', true];
        yield 'regex alternative ok' => ['bar', 'required|regex:/^(foo|bar)$/|max:3', true];
        yield 'regex alternative fail' => ['baz', 'required|regex:/^(foo|bar)$/|max:3', false];
    }

    #[DataProvider('validateCases')]
    public function testValidate(string $value, string $rules, bool $passes): void
    {
        $error = VariableValidator::validate($value, $rules);
        if ($passes) {
            $this->assertNull($error);
        } else {
            $this->assertIsString($error);
            $this->assertStringContainsString('Value does not satisfy validation rule:', $error);
        }
    }

    public function testValidateInvalidRuleDefinition(): void
    {
        $error = VariableValidator::validate('x', 'not_a_real_rule_xyz');
        $this->assertNotNull($error);
        // Laravel may treat unknown rules as BadMethodCallException or as a failed rule.
        $this->assertTrue(
            $error === 'Invalid variable validation rules'
            || str_starts_with($error, 'Value does not satisfy validation rule:')
        );
    }

    public function testValidatePayloadSuccess(): void
    {
        $variables = [
            [
                'id' => 1,
                'env_variable' => 'PROTOCOL',
                'user_viewable' => 1,
                'user_editable' => 1,
                'rules' => 'required|in:http,https',
            ],
        ];
        $this->assertNull(VariableValidator::validatePayload(
            [['variable_id' => 1, 'variable_value' => 'http']],
            $variables
        ));
    }

    public function testValidatePayloadInvalidValue(): void
    {
        $variables = [
            [
                'id' => 1,
                'env_variable' => 'PROTOCOL',
                'user_viewable' => 1,
                'user_editable' => 1,
                'rules' => 'required|in:http,https',
            ],
        ];
        $err = VariableValidator::validatePayload(
            [['variable_id' => 1, 'variable_value' => 'ftp']],
            $variables
        );
        $this->assertSame('INVALID_VARIABLE_VALUE', $err['code']);
        $this->assertSame(422, $err['status']);
        $this->assertStringContainsString('PROTOCOL', $err['message']);
    }

    public function testValidatePayloadUnknownVariable(): void
    {
        $err = VariableValidator::validatePayload(
            [['variable_id' => 99, 'variable_value' => 'x']],
            [['id' => 1, 'env_variable' => 'A', 'user_viewable' => 1, 'user_editable' => 1, 'rules' => '']]
        );
        $this->assertSame('INVALID_VARIABLE_SCOPE', $err['code']);
        $this->assertSame(422, $err['status']);
    }

    public function testValidatePayloadNotEditable(): void
    {
        $variables = [
            [
                'id' => 1,
                'env_variable' => 'SECRET',
                'user_viewable' => 0,
                'user_editable' => 1,
                'rules' => '',
            ],
        ];
        $err = VariableValidator::validatePayload(
            [['variable_id' => 1, 'variable_value' => 'x']],
            $variables
        );
        $this->assertSame('VARIABLE_NOT_EDITABLE', $err['code']);
        $this->assertSame(403, $err['status']);
        $this->assertStringContainsString('SECRET', $err['message']);
    }

    public function testValidatePayloadNotEditableWhenNotViewableOrEditable(): void
    {
        $variables = [
            [
                'id' => 2,
                'env_variable' => 'LOCKED',
                'user_viewable' => 1,
                'user_editable' => 0,
                'rules' => '',
            ],
        ];
        $err = VariableValidator::validatePayload(
            [['variable_id' => 2, 'variable_value' => 'y']],
            $variables
        );
        $this->assertSame('VARIABLE_NOT_EDITABLE', $err['code']);
    }

    public function testValidatePayloadEmptyPayloadOk(): void
    {
        $this->assertNull(VariableValidator::validatePayload([], []));
    }
}
