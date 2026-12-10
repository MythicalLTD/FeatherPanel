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

namespace App\CloudFlare;

class CloudFlareRealIP
{
    /**
     * List of Cloudflare IPv4 and IPv6 ranges.
     */
    private static $cloudflareRanges = [
        // TODO : We could use the cloudflare pai to scrape the data from there and update them liveley rather than keeping them in the code!
        // IPv4
        '173.245.48.0/20',
        '103.21.244.0/22',
        '103.22.200.0/22',
        '103.31.4.0/22',
        '141.101.64.0/18',
        '108.162.192.0/18',
        '190.93.240.0/20',
        '188.114.96.0/20',
        '197.234.240.0/22',
        '198.41.128.0/17',
        '162.158.0.0/15',
        '104.16.0.0/13',
        '104.24.0.0/14',
        '172.64.0.0/13',
        '131.0.72.0/22',
        // IPv6
        '2400:cb00::/32',
        '2606:4700::/32',
        '2803:f800::/32',
        '2405:b500::/32',
        '2405:8100::/32',
        '2a06:98c0::/29',
        '2c0f:f248::/32',
    ];

    /**
     * Parsed Cloudflare ranges: [binary network, prefix length], built once per process.
     *
     * @var list<array{0: string, 1: int}>|null
     */
    private static ?array $parsedRanges = null;

    /**
     * isFromCloudflare() results per address (bounded; depends on the address only).
     *
     * @var array<string, bool>
     */
    private static array $cloudflareMemo = [];

    /**
     * Get the real client IP address, considering Cloudflare and various proxy headers.
     *
     * Order of precedence:
     * 1. HTTP_CF_CONNECTING_IP (only when the request provably came through Cloudflare)
     * 2. HTTP_X_FORWARDED_FOR (from a trusted proxy, read right-to-left)
     * 3. HTTP_X_REAL_IP (only with TRUST_PROXY_HEADERS=true)
     * 4. HTTP_X_CLIENT_IP (only with TRUST_PROXY_HEADERS=true)
     * 5. HTTP_CLIENT_IP (only with TRUST_PROXY_HEADERS=true)
     * 6. REMOTE_ADDR (fallback)
     *
     * @return string Real client IP address
     */
    public static function getRealIP()
    {
        $remoteAddr = $_SERVER['REMOTE_ADDR'] ?? '';

        // Cloudflare - highest priority
        if (!empty($_SERVER['HTTP_CF_CONNECTING_IP'])) {
            $cfIP = $_SERVER['HTTP_CF_CONNECTING_IP'];
            // The header is only trusted when the request provably came through
            // Cloudflare: the direct peer is Cloudflare, or a trusted local proxy
            // reports a Cloudflare address as the hop it received the request from.
            // A local proxy (nginx, Caddy) passes a client-supplied CF-Connecting-IP
            // straight through, so "the peer is local" alone is not enough: that let
            // any client pick their own address for the API-key IP allowlist, the
            // login/reset rate limits, the security center and the audit logs.
            // Setups where Cloudflare reaches the panel without X-Forwarded-For
            // (for example a cloudflared tunnel straight to PHP) can opt in with
            // TRUST_CF_CONNECTING_IP=true once the origin is only reachable via Cloudflare.
            if (self::isFromCloudflare($remoteAddr)) {
                return $cfIP;
            }
            if (self::isValidIP($cfIP) && self::shouldTrustProxyHeaders()) {
                $previousHop = self::closestUntrustedForwardedHop($_SERVER['HTTP_X_FORWARDED_FOR'] ?? '');
                if (($previousHop !== '' && self::isFromCloudflare($previousHop)) || self::envFlag('TRUST_CF_CONNECTING_IP')) {
                    return $cfIP;
                }
            }
        }

        // Special case: If we're behind Cloudflare but don't have CF header,
        // and remote_addr is 127.0.0.1, try to trust X-Forwarded-For anyway
        if ($remoteAddr === '127.0.0.1' || $remoteAddr === '::1' || self::isFromCloudflare($remoteAddr)) {
            if (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
                $realIP = self::extractFirstPublicIpFromForwardedFor($_SERVER['HTTP_X_FORWARDED_FOR']);
                if (self::isValidIP($realIP)) {
                    return $realIP;
                }
            }
        }

        // Only check proxy headers if we should trust them
        if (self::shouldTrustProxyHeaders()) {
            // X-Forwarded-For (most common proxy header)
            if (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
                $realIP = self::extractFirstPublicIpFromForwardedFor($_SERVER['HTTP_X_FORWARDED_FOR']);
                if (self::isValidIP($realIP)) {
                    return $realIP;
                }
            }

            // The headers below are passed through unchanged by most proxies
            // (Caddy, Traefik, and nginx for X-Client-IP / Client-IP), so a client
            // could set them itself. They are only read when the operator explicitly
            // trusts the proxy in front of the panel to set them (TRUST_PROXY_HEADERS=true).
            if (!self::envFlag('TRUST_PROXY_HEADERS')) {
                return $remoteAddr;
            }

            // X-Real-IP (Nginx, other proxies)
            if (!empty($_SERVER['HTTP_X_REAL_IP'])) {
                $realIP = $_SERVER['HTTP_X_REAL_IP'];
                if (self::isValidIP($realIP)) {
                    return $realIP;
                }
            }

            // X-Client-IP (some proxies)
            if (!empty($_SERVER['HTTP_X_CLIENT_IP'])) {
                $clientIP = $_SERVER['HTTP_X_CLIENT_IP'];
                if (self::isValidIP($clientIP)) {
                    return $clientIP;
                }
            }

            // Client-IP (some proxies)
            if (!empty($_SERVER['HTTP_CLIENT_IP'])) {
                $clientIP = $_SERVER['HTTP_CLIENT_IP'];
                if (self::isValidIP($clientIP)) {
                    return $clientIP;
                }
            }
        }

        return $remoteAddr;
    }

    /**
     * Get debug information about IP detection.
     * This method can be used for troubleshooting IP detection issues.
     *
     * @return array Debug information
     */
    public static function getDebugInfo()
    {
        return [
            'remote_addr' => $_SERVER['REMOTE_ADDR'] ?? '',
            'http_cf_connecting_ip' => $_SERVER['HTTP_CF_CONNECTING_IP'] ?? '',
            'http_x_forwarded_for' => $_SERVER['HTTP_X_FORWARDED_FOR'] ?? '',
            'http_x_real_ip' => $_SERVER['HTTP_X_REAL_IP'] ?? '',
            'http_x_client_ip' => $_SERVER['HTTP_X_CLIENT_IP'] ?? '',
            'http_client_ip' => $_SERVER['HTTP_CLIENT_IP'] ?? '',
            'detected_ip' => self::getRealIP(),
            'is_from_cloudflare' => self::isFromCloudflare($_SERVER['REMOTE_ADDR'] ?? ''),
            'trust_proxy_headers' => self::shouldTrustProxyHeaders(),
        ];
    }

    /**
     * Compare the first $prefix bits of two packed addresses of the same family.
     */
    private static function binaryInRange(string $ipBin, string $subnetBin, int $prefix): bool
    {
        $length = strlen($ipBin);
        if ($length !== strlen($subnetBin) || $prefix < 0 || $prefix > $length * 8) {
            return false;
        }
        $bytes = intdiv($prefix, 8);
        if ($bytes > 0 && strncmp($ipBin, $subnetBin, $bytes) !== 0) {
            return false;
        }
        $bits = $prefix % 8;
        if ($bits === 0) {
            return true;
        }
        $mask = (0xFF << (8 - $bits)) & 0xFF;

        return (ord($ipBin[$bytes]) & $mask) === (ord($subnetBin[$bytes]) & $mask);
    }

    /**
     * Check if an IP is from Cloudflare.
     */
    private static function isFromCloudflare($ip): bool
    {
        if (!is_string($ip) || $ip === '') {
            return false;
        }
        if (isset(self::$cloudflareMemo[$ip])) {
            return self::$cloudflareMemo[$ip];
        }

        $result = false;
        $ipBin = @inet_pton($ip);
        if ($ipBin !== false) {
            if (self::$parsedRanges === null) {
                self::$parsedRanges = [];
                foreach (self::$cloudflareRanges as $range) {
                    [$subnet, $mask] = explode('/', $range, 2);
                    $subnetBin = @inet_pton($subnet);
                    if ($subnetBin !== false) {
                        self::$parsedRanges[] = [$subnetBin, (int) $mask];
                    }
                }
            }
            foreach (self::$parsedRanges as [$subnetBin, $prefix]) {
                if (self::binaryInRange($ipBin, $subnetBin, $prefix)) {
                    $result = true;
                    break;
                }
            }
        }

        if (count(self::$cloudflareMemo) >= 4096) {
            self::$cloudflareMemo = [];
        }

        return self::$cloudflareMemo[$ip] = $result;
    }

    /**
     * Validate if an IP address is valid and not a private/local IP.
     *
     * @param string $ip IP address to validate
     *
     * @return bool True if valid and not private/local
     */
    private static function isValidIP($ip)
    {
        if (empty($ip)) {
            return false;
        }

        // Check if it's a valid IP address
        if (!filter_var($ip, FILTER_VALIDATE_IP)) {
            return false;
        }

        // Reject private/local IPs
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return true;
        }

        return false;
    }

    /**
     * Check if we should trust proxy headers.
     * This can be configured via environment variable TRUST_PROXY_HEADERS.
     *
     * @return bool True if we should trust proxy headers
     */
    private static function shouldTrustProxyHeaders()
    {
        // Check environment variable first
        if (self::envFlag('TRUST_PROXY_HEADERS')) {
            return true;
        }

        // Auto-detect: only when the direct peer is a local/private address we
        // can rely on (nginx/Caddy/Traefik on the same host, Docker network).
        // Previously the mere presence of a proxy header was enough to trust it,
        // so any client could spoof X-Forwarded-For by sending the header itself.
        // Installations whose proxy runs on another host set TRUST_PROXY_HEADERS=true.
        return self::isTrustedProxyPeer($_SERVER['REMOTE_ADDR'] ?? '');
    }

    /**
     * Whether the direct peer address belongs to an infrastructure network we
     * treat as a trusted proxy (loopback, private, link-local, unique-local).
     */
    private static function isTrustedProxyPeer(string $remoteAddr): bool
    {
        if ($remoteAddr === '') {
            return false;
        }

        if ($remoteAddr === '127.0.0.1' || $remoteAddr === '::1') {
            return true;
        }

        if (!filter_var($remoteAddr, FILTER_VALIDATE_IP)) {
            return false;
        }

        // Returns false for private and reserved ranges - exactly what we want here.
        return filter_var($remoteAddr, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
    }

    /**
     * Whether an environment flag is explicitly enabled ("true" or "1").
     */
    private static function envFlag(string $name): bool
    {
        $value = $_ENV[$name] ?? getenv($name) ?: '';

        return $value === 'true' || $value === '1';
    }

    /**
     * The address the closest trusted proxy received the request from: scans
     * X-Forwarded-For right-to-left and skips only local/private proxy hops.
     * Entries left of the first untrusted hop may be client-supplied and are ignored.
     */
    private static function closestUntrustedForwardedHop($xff): string
    {
        if (!is_string($xff) || trim($xff) === '') {
            return '';
        }

        $forwardedIPs = array_values(array_filter(array_map('trim', explode(',', $xff)), static fn ($ip) => $ip !== ''));
        for ($i = count($forwardedIPs) - 1; $i >= 0; --$i) {
            $ip = $forwardedIPs[$i];
            if (!filter_var($ip, FILTER_VALIDATE_IP)) {
                return '';
            }
            if (self::isTrustedProxyPeer($ip)) {
                continue;
            }

            return $ip;
        }

        return '';
    }

    /**
     * Extract the client IP from an X-Forwarded-For header.
     *
     * Scans right-to-left (closest proxy first), skipping trusted proxy peers
     * and Cloudflare addresses. Returns the first untrusted address, or an
     * empty string when none qualifies.
     */
    private static function extractFirstPublicIpFromForwardedFor($xff)
    {
        if (!is_string($xff) || trim($xff) === '') {
            return '';
        }

        $forwardedIPs = array_map('trim', explode(',', $xff));
        $forwardedIPs = array_values(array_filter($forwardedIPs, static fn ($ip) => $ip !== ''));

        for ($i = count($forwardedIPs) - 1; $i >= 0; --$i) {
            $ip = $forwardedIPs[$i];
            if (!filter_var($ip, FILTER_VALIDATE_IP)) {
                continue;
            }
            if (self::isTrustedProxyPeer($ip) || self::isFromCloudflare($ip)) {
                continue;
            }

            return $ip;
        }

        return '';
    }
}
