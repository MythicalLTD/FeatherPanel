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

namespace App\Services\FeatherProxy;

/**
 * IPv4 address management for private networks: subnets, per-node slices and member addresses.
 *
 * A network subnet (for example 10.64.0.0/20) is cut into slices of the network's slice prefix
 * (for example /24), one per node that has members. Inside a slice the first address is the
 * network address, the second is the gateway (the node's FeatherProxy bridge, which also answers
 * DNS) and the last is the broadcast address; members get the addresses in between.
 */
final class Ipam
{
    /** Overlay used for the node-to-node WireGuard addresses. */
    public const MESH_SUBNET = '100.96.0.0/16';

    /** Range user networks get their subnet from when none is given. */
    public const USER_POOL = '10.64.0.0/10';

    /** Prefix length of an automatically allocated network subnet. */
    public const USER_SUBNET_PREFIX = 20;

    /** Default prefix length of a slice. */
    public const DEFAULT_SLICE_PREFIX = 24;

    /**
     * Parse and normalise an IPv4 prefix. Returns [network as int, prefix length] or null.
     *
     * @return array{0: int, 1: int}|null
     */
    public static function parse(string $cidr): ?array
    {
        if (!preg_match('#^(\d{1,3}(?:\.\d{1,3}){3})/(\d{1,2})$#', trim($cidr), $m)) {
            return null;
        }
        $ip = ip2long($m[1]);
        $bits = (int) $m[2];
        if ($ip === false || $bits < 0 || $bits > 32) {
            return null;
        }

        return [$ip & self::mask($bits), $bits];
    }

    /** Canonical form of a prefix (host bits cleared), or null when it is not valid. */
    public static function normalize(string $cidr): ?string
    {
        $p = self::parse($cidr);

        return $p === null ? null : self::format($p[0], $p[1]);
    }

    public static function format(int $network, int $bits): string
    {
        return long2ip($network) . '/' . $bits;
    }

    public static function mask(int $bits): int
    {
        return $bits === 0 ? 0 : (0xFFFFFFFF << (32 - $bits)) & 0xFFFFFFFF;
    }

    public static function size(int $bits): int
    {
        return 1 << (32 - $bits);
    }

    public static function contains(string $cidr, string $ip): bool
    {
        $p = self::parse($cidr);
        $addr = ip2long($ip);

        return $p !== null && $addr !== false && ($addr & self::mask($p[1])) === $p[0];
    }

    public static function overlaps(string $a, string $b): bool
    {
        $pa = self::parse($a);
        $pb = self::parse($b);
        if ($pa === null || $pb === null) {
            return false;
        }
        $bits = min($pa[1], $pb[1]);

        return ($pa[0] & self::mask($bits)) === ($pb[0] & self::mask($bits));
    }

    /** True for an address range that is private (RFC 1918 or the shared CGNAT range). */
    public static function isPrivate(string $cidr): bool
    {
        foreach (['10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16', '100.64.0.0/10'] as $range) {
            $p = self::parse($cidr);
            $r = self::parse($range);
            if ($p !== null && $r !== null && $p[1] >= $r[1] && ($p[0] & self::mask($r[1])) === $r[0]) {
                return true;
            }
        }

        return false;
    }

    /**
     * Validate a network subnet and slice prefix. Returns an error message or null.
     */
    public static function validateNetwork(string $subnet, int $slicePrefix): ?string
    {
        $p = self::parse($subnet);
        if ($p === null) {
            return 'Subnet must be an IPv4 prefix such as 10.64.0.0/20';
        }
        if (!self::isPrivate($subnet)) {
            return 'Subnet must be inside a private range (10.0.0.0/8, 172.16.0.0/12, 192.168.0.0/16)';
        }
        if (self::overlaps($subnet, self::MESH_SUBNET)) {
            return 'Subnet overlaps the node mesh (' . self::MESH_SUBNET . ')';
        }
        if ($p[1] < 8 || $p[1] > 29) {
            return 'Subnet prefix must be between /8 and /29';
        }
        if ($slicePrefix < $p[1] || $slicePrefix > 29) {
            return 'Slice prefix must be between /' . $p[1] . ' and /29';
        }
        if ($slicePrefix - $p[1] > 16) {
            return 'A subnet may hold at most 65536 slices';
        }

        return null;
    }

    /** Number of slices (nodes) a network can hold. */
    public static function sliceCount(string $subnet, int $slicePrefix): int
    {
        $p = self::parse($subnet);

        return $p === null || $slicePrefix < $p[1] ? 0 : 1 << ($slicePrefix - $p[1]);
    }

    /**
     * The first slice of the subnet that is not taken.
     *
     * @param list<string> $taken
     */
    public static function nextSlice(string $subnet, int $slicePrefix, array $taken): ?string
    {
        $p = self::parse($subnet);
        if ($p === null || $slicePrefix < $p[1] || $slicePrefix > 29) {
            return null;
        }
        $used = [];
        foreach ($taken as $s) {
            $sp = self::parse($s);
            if ($sp !== null) {
                $used[$sp[0]] = true;
            }
        }
        $step = self::size($slicePrefix);
        $count = self::sliceCount($subnet, $slicePrefix);
        for ($i = 0; $i < $count; ++$i) {
            $net = $p[0] + $i * $step;
            if (!isset($used[$net])) {
                return self::format($net, $slicePrefix);
            }
        }

        return null;
    }

    /** The gateway of a slice: its first usable address. */
    public static function gateway(string $slice): ?string
    {
        $p = self::parse($slice);

        return $p === null ? null : long2ip($p[0] + 1);
    }

    /** True when an address of the slice is reserved (network, gateway or broadcast). */
    public static function isReserved(string $slice, string $ip): bool
    {
        $p = self::parse($slice);
        $addr = ip2long($ip);
        if ($p === null || $addr === false) {
            return true;
        }

        return $addr === $p[0] || $addr === $p[0] + 1 || $addr === $p[0] + self::size($p[1]) - 1;
    }

    /**
     * The first free member address of a slice.
     *
     * @param list<string> $taken
     */
    public static function nextAddress(string $slice, array $taken): ?string
    {
        $p = self::parse($slice);
        if ($p === null) {
            return null;
        }
        $used = array_fill_keys(array_map(static fn ($ip) => (int) ip2long($ip), $taken), true);
        $last = $p[0] + self::size($p[1]) - 2;
        for ($addr = $p[0] + 2; $addr <= $last; ++$addr) {
            if (!isset($used[$addr])) {
                return long2ip($addr);
            }
        }

        return null;
    }

    /**
     * A free subnet for a new network from the user pool.
     *
     * @param list<string> $taken subnets already used by other networks
     */
    public static function nextSubnet(array $taken, string $pool = self::USER_POOL, int $prefix = self::USER_SUBNET_PREFIX): ?string
    {
        $p = self::parse($pool);
        if ($p === null || $prefix < $p[1]) {
            return null;
        }
        $step = self::size($prefix);
        $count = 1 << ($prefix - $p[1]);
        for ($i = 0; $i < $count; ++$i) {
            $candidate = self::format($p[0] + $i * $step, $prefix);
            $free = true;
            foreach ($taken as $t) {
                if (self::overlaps($candidate, $t)) {
                    $free = false;
                    break;
                }
            }
            if ($free) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * The mesh address of a node, derived from its id so that it stays stable.
     */
    public static function meshIpForNode(int $nodeId): ?string
    {
        $p = self::parse(self::MESH_SUBNET);
        if ($p === null || $nodeId < 1 || $nodeId >= self::size($p[1]) - 1) {
            return null;
        }

        return long2ip($p[0] + $nodeId);
    }

    /** True for a valid DNS label (lowercase letters, digits and dashes, 1 to 63 characters). */
    public static function isLabel(string $label): bool
    {
        return (bool) preg_match('/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$/', $label);
    }

    /** Turn free text into a DNS label, or an empty string when nothing usable is left. */
    public static function toLabel(string $text, int $max = 63): string
    {
        $label = strtolower($text);
        $label = (string) preg_replace('/[^a-z0-9]+/', '-', $label);
        $label = trim(substr(trim($label, '-'), 0, $max), '-');

        return self::isLabel($label) ? $label : '';
    }

    /**
     * True for a WireGuard public key: 32 bytes in standard base64.
     */
    public static function isWireGuardKey(string $key): bool
    {
        if (!preg_match('#^[A-Za-z0-9+/]{43}=$#', $key)) {
            return false;
        }
        $raw = base64_decode($key, true);

        return $raw !== false && strlen($raw) === 32;
    }

    /** True for host:port, where host is an IPv4 address, a bracketed IPv6 address or a hostname. */
    public static function isEndpoint(string $endpoint): bool
    {
        if (!preg_match('/^(\[[0-9a-fA-F:.]+\]|[A-Za-z0-9.\-]+):(\d{1,5})$/', $endpoint, $m)) {
            return false;
        }
        $port = (int) $m[2];

        return $port >= 1 && $port <= 65535;
    }
}
