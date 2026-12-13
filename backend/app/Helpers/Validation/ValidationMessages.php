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

/**
 * English messages for the request validator (same wording as Laravel's lang/en/validation.php).
 */
final class ValidationMessages
{
    /**
     * @return array<string, string|array<string, string>>
     */
    public static function en(): array
    {
        return [
            'accepted' => 'The :attribute field must be accepted.',
            'accepted_if' => 'The :attribute field must be accepted when :other is :value.',
            'active_url' => 'The :attribute field must be a valid URL.',
            'after' => 'The :attribute field must be a date after :date.',
            'after_or_equal' => 'The :attribute field must be a date after or equal to :date.',
            'alpha' => 'The :attribute field must only contain letters.',
            'alpha_dash' => 'The :attribute field must only contain letters, numbers, dashes, and underscores.',
            'alpha_num' => 'The :attribute field must only contain letters and numbers.',
            'array' => 'The :attribute field must be an array.',
            'ascii' => 'The :attribute field must only contain single-byte alphanumeric characters and symbols.',
            'before' => 'The :attribute field must be a date before :date.',
            'before_or_equal' => 'The :attribute field must be a date before or equal to :date.',
            'between' => [
                'array' => 'The :attribute field must have between :min and :max items.',
                'numeric' => 'The :attribute field must be between :min and :max.',
                'string' => 'The :attribute field must be between :min and :max characters.',
            ],
            'boolean' => 'The :attribute field must be true or false.',
            'confirmed' => 'The :attribute field confirmation does not match.',
            'date' => 'The :attribute field must be a valid date.',
            'date_format' => 'The :attribute field must match the format :format.',
            'decimal' => 'The :attribute field must have :decimal decimal places.',
            'declined' => 'The :attribute field must be declined.',
            'different' => 'The :attribute field and :other must be different.',
            'digits' => 'The :attribute field must be :digits digits.',
            'digits_between' => 'The :attribute field must be between :min and :max digits.',
            'distinct' => 'The :attribute field has a duplicate value.',
            'doesnt_end_with' => 'The :attribute field must not end with one of the following: :values.',
            'doesnt_start_with' => 'The :attribute field must not start with one of the following: :values.',
            'email' => 'The :attribute field must be a valid email address.',
            'ends_with' => 'The :attribute field must end with one of the following: :values.',
            'enum' => 'The selected :attribute is invalid.',
            'filled' => 'The :attribute field must have a value.',
            'gt' => [
                'array' => 'The :attribute field must have more than :value items.',
                'numeric' => 'The :attribute field must be greater than :value.',
                'string' => 'The :attribute field must be greater than :value characters.',
            ],
            'gte' => [
                'array' => 'The :attribute field must have :value items or more.',
                'numeric' => 'The :attribute field must be greater than or equal to :value.',
                'string' => 'The :attribute field must be greater than or equal to :value characters.',
            ],
            'hex_color' => 'The :attribute field must be a valid hexadecimal color.',
            'in' => 'The selected :attribute is invalid.',
            'in_array' => 'The :attribute field must exist in :other.',
            'integer' => 'The :attribute field must be an integer.',
            'ip' => 'The :attribute field must be a valid IP address.',
            'ipv4' => 'The :attribute field must be a valid IPv4 address.',
            'ipv6' => 'The :attribute field must be a valid IPv6 address.',
            'json' => 'The :attribute field must be a valid JSON string.',
            'list' => 'The :attribute field must be a list.',
            'lowercase' => 'The :attribute field must be lowercase.',
            'lt' => [
                'array' => 'The :attribute field must have less than :value items.',
                'numeric' => 'The :attribute field must be less than :value.',
                'string' => 'The :attribute field must be less than :value characters.',
            ],
            'lte' => [
                'array' => 'The :attribute field must not have more than :value items.',
                'numeric' => 'The :attribute field must be less than or equal to :value.',
                'string' => 'The :attribute field must be less than or equal to :value characters.',
            ],
            'mac_address' => 'The :attribute field must be a valid MAC address.',
            'max' => [
                'array' => 'The :attribute field must not have more than :max items.',
                'numeric' => 'The :attribute field must not be greater than :max.',
                'string' => 'The :attribute field must not be greater than :max characters.',
            ],
            'max_digits' => 'The :attribute field must not have more than :max digits.',
            'min' => [
                'array' => 'The :attribute field must have at least :min items.',
                'numeric' => 'The :attribute field must be at least :min.',
                'string' => 'The :attribute field must be at least :min characters.',
            ],
            'min_digits' => 'The :attribute field must have at least :min digits.',
            'missing' => 'The :attribute field must be missing.',
            'multiple_of' => 'The :attribute field must be a multiple of :value.',
            'not_in' => 'The selected :attribute is invalid.',
            'not_regex' => 'The :attribute field format is invalid.',
            'numeric' => 'The :attribute field must be a number.',
            'present' => 'The :attribute field must be present.',
            'prohibited' => 'The :attribute field is prohibited.',
            'prohibited_if' => 'The :attribute field is prohibited when :other is :value.',
            'prohibits' => 'The :attribute field prohibits :other from being present.',
            'regex' => 'The :attribute field format is invalid.',
            'required' => 'The :attribute field is required.',
            'required_array_keys' => 'The :attribute field must contain entries for: :values.',
            'required_if' => 'The :attribute field is required when :other is :value.',
            'required_unless' => 'The :attribute field is required unless :other is in :values.',
            'required_with' => 'The :attribute field is required when :values is present.',
            'required_with_all' => 'The :attribute field is required when :values are present.',
            'required_without' => 'The :attribute field is required when :values is not present.',
            'required_without_all' => 'The :attribute field is required when none of :values are present.',
            'same' => 'The :attribute field must match :other.',
            'size' => [
                'array' => 'The :attribute field must contain :size items.',
                'numeric' => 'The :attribute field must be :size.',
                'string' => 'The :attribute field must be :size characters.',
            ],
            'starts_with' => 'The :attribute field must start with one of the following: :values.',
            'string' => 'The :attribute field must be a string.',
            'timezone' => 'The :attribute field must be a valid timezone.',
            'uppercase' => 'The :attribute field must be uppercase.',
            'url' => 'The :attribute field must be a valid URL.',
            'ulid' => 'The :attribute field must be a valid ULID.',
            'uuid' => 'The :attribute field must be a valid UUID.',

            // FeatherPanel rules (see RequestValidator::registerCustomRules()).
            'hostname' => 'The :attribute field must be a valid hostname.',
            'host' => 'The :attribute field must be a valid hostname or IP address.',
            'port' => 'The :attribute field must be a port between 1 and 65535.',
            'no_control_chars' => 'The :attribute field contains characters that are not allowed.',
            'single_line' => 'The :attribute field must be a single line of text.',
            'max_bytes' => 'The :attribute field is too long (at most :max bytes).',
        ];
    }
}
