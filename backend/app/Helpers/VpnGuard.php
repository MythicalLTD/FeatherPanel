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
use App\Cache\Cache;
use App\Permissions;
use App\Config\ConfigInterface;
use App\CloudFlare\CloudFlareRealIP;
use App\Plugins\Events\Events\AuthEvent;
use App\Services\AbuseIPDB\AbuseIPDBService;
use Symfony\Component\HttpFoundation\Response;
use App\Services\VpnDetection\ProxyCheckService;
use App\Services\VpnDetection\Ip2LocationService;
use App\Services\VpnDetection\Ip2ProxyDatabaseService;
use App\Services\VpnDetection\VpnDetectionIoService;

/**
 * Blocks registration and sign-in from VPN, proxy and Tor addresses.
 */
class VpnGuard
{
    public const ERROR_CODE = 'VPN_NOT_ALLOWED';

    public const PROVIDER_PROXYCHECK = 'proxycheck';
    public const PROVIDER_VPNDETECTION = 'vpndetection';
    public const PROVIDER_IP2LOCATION = 'ip2location';
    public const PROVIDER_IP2PROXY = 'ip2proxy';

    public const SCOPE_REGISTER = 'register';
    public const SCOPE_REGISTER_AND_LOGIN = 'register_and_login';

    private const CLEAN_CACHE_MINUTES = 60;
    private const DETECTED_CACHE_MINUTES = 15;
    private const OUTAGE_CACHE_MINUTES = 1;
    private const OUTAGE_CACHE_KEY = 'vpn_check_unavailable';

    /**
     * Whether an account may not be created from this address.
     */
    public static function blocksRegistration(?string $ip = null): bool
    {
        return self::isEnabled() && self::isBlockedAddress($ip ?? CloudFlareRealIP::getRealIP());
    }

    /**
     * Response that refuses the sign-in, or null to continue. Call it once the credentials are
     * verified, so guessing passwords does not use up the lookup quota.
     */
    public static function denyLogin(array $userInfo): ?Response
    {
        if (!self::isEnabled() || self::setting(ConfigInterface::VPN_DETECTION_SCOPE, self::SCOPE_REGISTER_AND_LOGIN) === self::SCOPE_REGISTER) {
            return null;
        }

        // Full administrators stay exempt: a false positive must not lock everyone out of the setting.
        if (PermissionHelper::hasPermission((string) $userInfo['uuid'], Permissions::ADMIN_ROOT)) {
            return null;
        }

        $ip = CloudFlareRealIP::getRealIP();
        if (!self::isBlockedAddress($ip)) {
            return null;
        }

        global $eventManager;
        if (isset($eventManager)) {
            $eventManager->emit(
                AuthEvent::onAuthLoginFailed(),
                [
                    'user' => $userInfo,
                    'reason' => self::ERROR_CODE,
                    'ip_address' => $ip,
                ]
            );
        }

        return self::response();
    }

    public static function response(): Response
    {
        return ApiResponse::error('VPN and proxy connections are not allowed. Turn yours off and try again.', self::ERROR_CODE, 403);
    }

    private static function isEnabled(): bool
    {
        return self::setting(ConfigInterface::VPN_DETECTION_ENABLED, 'false') === 'true';
    }

    private static function isBlockedAddress(string $ip): bool
    {
        $ip = trim($ip);
        if (!AbuseIPDBService::isPublicIp($ip)) {
            return false;
        }

        // An empty list means "everything matches" to the matcher, but "no exceptions" here.
        $allowed = trim(self::setting(ConfigInterface::VPN_DETECTION_ALLOWED_IPS, ''));
        if ($allowed !== '' && IpAddressMatcher::clientMatchesAllowedList($ip, $allowed)) {
            return false;
        }

        $detection = self::lookup($ip);
        if ($detection === '') {
            return false;
        }
        App::getInstance(true)->getLogger()->warning('VPN detection blocked ' . $ip . ' (' . $detection . ')');

        return true;
    }

    /**
     * Detected type, or an empty string for a clean address. Also empty when the lookup service
     * is unavailable, so an outage or a used up quota does not lock users out.
     */
    private static function lookup(string $ip): string
    {
        // Results are kept per provider, so switching takes effect at once.
        $provider = self::setting(ConfigInterface::VPN_DETECTION_PROVIDER, self::PROVIDER_PROXYCHECK);
        $cacheKey = 'vpn_check_' . $provider . '_' . $ip;
        $cached = Cache::get($cacheKey);
        if (is_string($cached)) {
            return $cached;
        }
        $outageKey = self::OUTAGE_CACHE_KEY . '_' . $provider;
        if (Cache::get($outageKey) === true) {
            return '';
        }

        // Each service has a key setting of its own, so a key is never sent to another one.
        $result = match ($provider) {
            self::PROVIDER_VPNDETECTION => (new VpnDetectionIoService())->check($ip, trim(self::setting(ConfigInterface::VPN_DETECTION_VPNDETECTION_API_KEY, ''))),
            self::PROVIDER_IP2LOCATION => (new Ip2LocationService())->check($ip, trim(self::setting(ConfigInterface::VPN_DETECTION_IP2LOCATION_API_KEY, ''))),
            self::PROVIDER_IP2PROXY => (new Ip2ProxyDatabaseService())->check($ip),
            default => (new ProxyCheckService())->check($ip, trim(self::setting(ConfigInterface::VPN_DETECTION_API_KEY, ''))),
        };
        if (!$result['success']) {
            App::getInstance(true)->getLogger()->warning('VPN detection skipped, lookup failed: ' . $result['error']);
            // A local database fails fast, and one address it does not know must not pause the check for all.
            // The same goes for an answer without a VPN result.
            if ($provider !== self::PROVIDER_IP2PROXY && !($result['incomplete'] ?? false)) {
                Cache::put($outageKey, true, self::OUTAGE_CACHE_MINUTES);
            }

            return '';
        }

        $detection = $result['detection'] ?? '';
        Cache::put($cacheKey, $detection, $detection === '' ? self::CLEAN_CACHE_MINUTES : self::DETECTED_CACHE_MINUTES);

        return $detection;
    }

    private static function setting(string $name, string $default): string
    {
        return (string) App::getInstance(true)->getConfig()->getSetting($name, $default);
    }
}
