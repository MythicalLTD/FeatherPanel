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

use App\App;
use GuzzleHttp\Client;
use App\Config\ConfigInterface;
use App\CloudFlare\CloudFlareTurnstile;

class CaptchaHelper
{
    public const HCAPTCHA_SITEVERIFY_URL = 'https://hcaptcha.com/siteverify';
    public const RECAPTCHA_SITEVERIFY_URL = 'https://www.google.com/recaptcha/api/siteverify';
    public const FRIENDLY_CAPTCHA_SITEVERIFY_URL = 'https://api.friendlycaptcha.com/api/v1/siteverify';

    /**
     * Siteverify endpoint for providers that post form params (not Turnstile).
     */
    public static function siteverifyUrl(string $provider): ?string
    {
        return match (strtolower(trim($provider))) {
            'hcaptcha' => self::HCAPTCHA_SITEVERIFY_URL,
            'recaptcha' => self::RECAPTCHA_SITEVERIFY_URL,
            'friendlycaptcha' => self::FRIENDLY_CAPTCHA_SITEVERIFY_URL,
            default => null,
        };
    }

    /**
     * Only v3 is special-cased; everything else is treated as v2 checkbox.
     */
    public static function normalizeRecaptchaVersion(string $version): string
    {
        $version = strtolower(trim($version));

        return $version === 'v3' ? 'v3' : 'v2';
    }

    /**
     * Clamp configured reCAPTCHA v3 minimum score to [0, 1]; invalid → 0.5.
     */
    public static function parseV3MinScore(mixed $raw): float
    {
        $parsed = filter_var($raw, FILTER_VALIDATE_FLOAT);

        return $parsed !== false ? max(0.0, min(1.0, (float) $parsed)) : 0.5;
    }

    /**
     * Validate a captcha response based on the configured provider.
     *
     * @param string $token The user response token
     * @param string $ip The user's IP address
     *
     * @return bool True if validation is successful or captcha is disabled
     */
    public static function validate(string $token, string $ip): bool
    {
        $config = App::getInstance(true)->getConfig();
        if ($config->getSetting(ConfigInterface::TURNSTILE_ENABLED, 'false') !== 'true') {
            return true;
        }

        $provider = $config->getSetting(ConfigInterface::CAPTCHA_PROVIDER, 'turnstile');

        switch ($provider) {
            case 'hcaptcha':
                return self::validateHCaptcha($token, $ip, $config->getSetting(ConfigInterface::HCAPTCHA_SECRET_KEY, ''));
            case 'recaptcha':
                $recaptchaVersion = self::normalizeRecaptchaVersion(
                    (string) $config->getSetting(ConfigInterface::RECAPTCHA_VERSION, 'v2')
                );
                $v3MinScore = self::parseV3MinScore(
                    $config->getSetting(ConfigInterface::RECAPTCHA_V3_MIN_SCORE, '0.5')
                );
                $v3Action = trim($config->getSetting(ConfigInterface::RECAPTCHA_V3_ACTION, 'submit'));

                return self::validateReCaptcha(
                    $token,
                    $ip,
                    $config->getSetting(ConfigInterface::RECAPTCHA_SECRET_KEY, ''),
                    $recaptchaVersion,
                    $v3MinScore,
                    $v3Action,
                );
            case 'friendlycaptcha':
                return self::validateFriendlyCaptcha($token, $config->getSetting(ConfigInterface::FRIENDLY_CAPTCHA_SECRET_KEY, ''), $config->getSetting(ConfigInterface::FRIENDLY_CAPTCHA_SITE_KEY, ''));
            case 'turnstile':
            default:
                return CloudFlareTurnstile::validate($token, $ip, $config->getSetting(ConfigInterface::TURNSTILE_KEY_PRIV, ''));
        }
    }

    /**
     * Validate hCaptcha.
     */
    private static function validateHCaptcha(string $token, string $ip, string $secret): bool
    {
        if (empty($secret)) {
            return false;
        }

        $client = new Client(['timeout' => 5.0]);
        try {
            $response = $client->post(self::HCAPTCHA_SITEVERIFY_URL, [
                'form_params' => [
                    'secret' => $secret,
                    'response' => $token,
                    'remoteip' => $ip,
                ],
            ]);
            $data = json_decode($response->getBody()->getContents(), true);

            return $data['success'] ?? false;
        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * Validate Google reCAPTCHA (v2 checkbox or v3 score).
     */
    private static function validateReCaptcha(
        string $token,
        string $ip,
        string $secret,
        string $version,
        float $v3MinScore,
        string $v3ExpectedAction,
    ): bool {
        if (empty($secret)) {
            return false;
        }

        $client = new Client(['timeout' => 5.0]);
        try {
            $response = $client->post(self::RECAPTCHA_SITEVERIFY_URL, [
                'form_params' => [
                    'secret' => $secret,
                    'response' => $token,
                    'remoteip' => $ip,
                ],
            ]);
            $data = json_decode($response->getBody()->getContents(), true);
            if (!is_array($data) || !($data['success'] ?? false)) {
                return false;
            }

            if ($version === 'v3') {
                if (!isset($data['score']) || !is_numeric($data['score'])) {
                    return false;
                }
                $score = (float) $data['score'];
                if ($score < $v3MinScore) {
                    return false;
                }
                if ($v3ExpectedAction !== '' && (($data['action'] ?? '') !== $v3ExpectedAction)) {
                    return false;
                }
            }

            return true;
        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * Validate Friendly Captcha.
     */
    private static function validateFriendlyCaptcha(string $token, string $secret, string $siteKey): bool
    {
        if (empty($secret) || empty($siteKey)) {
            return false;
        }

        $client = new Client(['timeout' => 5.0]);
        try {
            $response = $client->post(self::FRIENDLY_CAPTCHA_SITEVERIFY_URL, [
                'form_params' => [
                    'secret' => $secret,
                    'solution' => $token,
                    'sitekey' => $siteKey,
                ],
            ]);
            $data = json_decode($response->getBody()->getContents(), true);

            return $data['success'] ?? false;
        } catch (\Exception $e) {
            return false;
        }
    }
}
