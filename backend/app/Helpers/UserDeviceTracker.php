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
use App\Chat\UserDevice;
use App\CloudFlare\CloudFlareRealIP;
use Symfony\Component\HttpFoundation\Request;

class UserDeviceTracker
{
    public const CLIENT_COOKIE_NAME = '_fp_ui_sid';

    public const CLIENT_HEADER_SYNC = 'X-FP-UI-Sync';

    public const CLIENT_HEADER_META = 'X-FP-UI-Meta';

    /** Set by the panel's cookie banner; device recognition is optional and needs 'granted'. */
    public const CONSENT_COOKIE_NAME = 'featherpanel_analytics_consent_v2';

    /**
     * Device recognition runs only after the visitor accepted optional cookies, and never with Global Privacy Control.
     */
    public static function hasConsent(?string $consentCookie, ?string $globalPrivacyControl): bool
    {
        return $consentCookie === 'granted' && trim((string) $globalPrivacyControl) !== '1';
    }

    public static function trackFromRequest(Request $request, array $user): void
    {
        $clientToken = self::extractClientToken($request);
        if ($clientToken === null) {
            return;
        }

        self::track(
            $user['uuid'],
            $clientToken,
            self::extractSignals($request),
            CloudFlareRealIP::getRealIP(),
            $request->headers->get('User-Agent'),
        );
    }

    public static function extractClientToken(Request $request): ?string
    {
        if (!self::hasConsent($request->cookies->get(self::CONSENT_COOKIE_NAME), $request->headers->get('Sec-GPC'))) {
            return null;
        }

        $header = trim((string) $request->headers->get(self::CLIENT_HEADER_SYNC, ''));
        if ($header !== '' && preg_match('/^[a-f0-9\-]{16,64}$/i', $header)) {
            return $header;
        }

        $cookie = trim((string) ($request->cookies->get(self::CLIENT_COOKIE_NAME) ?? ''));
        if ($cookie !== '' && preg_match('/^[a-f0-9\-]{16,64}$/i', $cookie)) {
            return $cookie;
        }

        return null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function extractSignals(Request $request): ?array
    {
        $metaHeader = trim((string) $request->headers->get(self::CLIENT_HEADER_META, ''));
        if ($metaHeader === '') {
            return null;
        }

        $decoded = base64_decode(strtr($metaHeader, '-_', '+/'), true);
        if ($decoded === false) {
            return null;
        }

        $signals = json_decode($decoded, true);
        if (!is_array($signals) || empty($signals)) {
            return null;
        }

        $allowed = ['tz', 'lang', 'sw', 'sh', 'cd', 'dm', 'hc'];
        $filtered = [];
        foreach ($allowed as $key) {
            if (!array_key_exists($key, $signals)) {
                continue;
            }
            $value = $signals[$key];
            if (is_string($value) || is_int($value) || is_float($value) || is_bool($value)) {
                $filtered[$key] = $value;
            }
        }

        return empty($filtered) ? null : $filtered;
    }

    public static function trackFromGlobals(array $user): void
    {
        if (!self::hasConsent($_COOKIE[self::CONSENT_COOKIE_NAME] ?? null, $_SERVER['HTTP_SEC_GPC'] ?? null)) {
            return;
        }

        $clientToken = null;
        $header = trim((string) ($_SERVER['HTTP_X_FP_UI_SYNC'] ?? ''));
        if ($header !== '' && preg_match('/^[a-f0-9\-]{16,64}$/i', $header)) {
            $clientToken = $header;
        } else {
            $cookie = trim((string) ($_COOKIE[self::CLIENT_COOKIE_NAME] ?? ''));
            if ($cookie !== '' && preg_match('/^[a-f0-9\-]{16,64}$/i', $cookie)) {
                $clientToken = $cookie;
            }
        }

        if ($clientToken === null) {
            return;
        }

        $signals = null;
        $metaHeader = trim((string) ($_SERVER['HTTP_X_FP_UI_META'] ?? ''));
        if ($metaHeader !== '') {
            $decoded = base64_decode(strtr($metaHeader, '-_', '+/'), true);
            if ($decoded !== false) {
                $parsed = json_decode($decoded, true);
                if (is_array($parsed) && !empty($parsed)) {
                    $signals = $parsed;
                }
            }
        }

        self::track(
            $user['uuid'],
            $clientToken,
            is_array($signals) ? $signals : null,
            CloudFlareRealIP::getRealIP(),
            $_SERVER['HTTP_USER_AGENT'] ?? null,
        );
    }

    /**
     * Device tracking is best effort: a database hiccup here must never fail the request it rides on.
     */
    private static function track(string $userUuid, string $clientToken, ?array $signals, string $ip, ?string $userAgent): void
    {
        try {
            UserDevice::trackVisit($userUuid, $clientToken, $signals, $ip, $userAgent);
        } catch (\Throwable $e) {
            App::getInstance(true)->getLogger()->warning('Device tracking failed: ' . $e->getMessage());
        }
    }
}
