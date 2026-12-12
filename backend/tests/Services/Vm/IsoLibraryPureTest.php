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

namespace App\Tests\Services\Vm;

use App\Services\Vm\IsoLibrary;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Pure IsoLibrary helpers (Proxmox HTTP and App config fallbacks skipped where possible).
 */
class IsoLibraryPureTest extends TestCase
{
    public function testModeHonoursPerInstanceOverride(): void
    {
        $this->assertSame('disabled', IsoLibrary::mode(['iso_mode' => 'disabled']));
        $this->assertSame('provider_user', IsoLibrary::mode(['iso_mode' => 'provider_user']));
        $this->assertSame('provider', IsoLibrary::mode(['iso_mode' => 'provider']));
    }

    public function testUserStoragePrefersNodeColumn(): void
    {
        $this->assertSame('iso-user', IsoLibrary::userStorage(['storage_iso_user' => '  iso-user  ']));
    }

    public function testAllowedStoragesAndRescueIsoFromNode(): void
    {
        $this->assertSame(
            ['local', 'nfs-iso'],
            IsoLibrary::allowedStorages(['storage_iso_allowed' => "local,\nnfs-iso ,,"])
        );
        $this->assertSame('local:iso/rescue.iso', IsoLibrary::rescueIso(['rescue_iso' => ' local:iso/rescue.iso ']));
    }

    public function testCsvSplitsCommasAndNewlines(): void
    {
        $this->assertSame(['a', 'b', 'c'], IsoLibrary::csv("a, b\nc,,"));
        $this->assertSame([], IsoLibrary::csv(' , '));
    }

    public function testFileNameFromVolid(): void
    {
        $this->assertSame('ubuntu.iso', IsoLibrary::fileName('local:iso/ubuntu.iso'));
        $this->assertSame('plain.iso', IsoLibrary::fileName('plain.iso'));
        $this->assertSame('', IsoLibrary::fileName(''));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function categoryCases(): iterable
    {
        yield 'windows' => ['Win11.iso', 'windows'];
        yield 'virtio tools' => ['virtio-win.iso', 'tools'];
        yield 'rescue' => ['gparted-live.iso', 'rescue'];
        yield 'bsd' => ['opnsense.iso', 'bsd'];
        yield 'linux' => ['ubuntu-24.04.iso', 'linux'];
        yield 'other' => ['mystery.iso', 'other'];
    }

    #[DataProvider('categoryCases')]
    public function testGuessCategory(string $name, string $expected): void
    {
        $this->assertSame($expected, IsoLibrary::guessCategory($name));
    }

    public function testIsMountableAndSerializeUserIso(): void
    {
        $ready = [
            'id' => '12',
            'volid' => 'local:iso/fpu-1-abc-image.iso',
            'name' => 'My ISO',
            'size_bytes' => '1024',
            'source' => 'upload',
            'status' => 'ready',
            'approval' => 'approved',
            'error' => null,
            'created_at' => '2025-01-01 00:00:00',
        ];
        $this->assertTrue(IsoLibrary::isMountable($ready));
        $this->assertFalse(IsoLibrary::isMountable(['status' => 'ready', 'approval' => 'pending']));
        $this->assertFalse(IsoLibrary::isMountable(['status' => 'pending', 'approval' => 'approved']));

        $this->assertSame(
            [
                'id' => 12,
                'volid' => 'local:iso/fpu-1-abc-image.iso',
                'name' => 'My ISO',
                'file' => 'fpu-1-abc-image.iso',
                'size' => 1024,
                'source' => 'upload',
                'status' => 'ready',
                'approval' => 'approved',
                'error' => null,
                'mountable' => true,
                'created_at' => '2025-01-01 00:00:00',
            ],
            IsoLibrary::serializeUserIso($ready)
        );
    }

    public function testUserFileNameUsesPrefixAndSanitizes(): void
    {
        $name = IsoLibrary::userFileName(42, '/tmp/My Cool ISO!!.ISO');
        $this->assertStringStartsWith(IsoLibrary::USER_FILE_PREFIX . '42-', $name);
        $this->assertStringEndsWith('.iso', $name);
        $this->assertStringContainsString('-my-cool-iso.iso', $name);
    }

    public function testValidateUrlRejectsBadInputsWithoutDns(): void
    {
        $this->assertSame('The URL is invalid', IsoLibrary::validateUrl('', []));
        $this->assertSame('The URL is invalid', IsoLibrary::validateUrl('not a url', []));
        $this->assertSame('Only http and https URLs are allowed', IsoLibrary::validateUrl('ftp://example.com/a.iso', []));
        $this->assertSame('URLs with credentials are not allowed', IsoLibrary::validateUrl('https://user:pass@example.com/a.iso', []));
        $this->assertSame(
            'Downloads from this domain are not allowed',
            IsoLibrary::validateUrl('https://evil.example/a.iso', ['cdn.example.com'])
        );
        $this->assertSame(
            'Private or reserved addresses are not allowed',
            IsoLibrary::validateUrl('https://127.0.0.1/a.iso', [])
        );
        $this->assertSame(
            'Private or reserved addresses are not allowed',
            IsoLibrary::validateUrl('https://10.0.0.5/a.iso', [])
        );
    }

    public function testValidateUrlAllowsPublicIpLiteralOnAllowlist(): void
    {
        // Public IP literal avoids DNS (hostname allowlist matching still applies).
        $this->assertNull(IsoLibrary::validateUrl('https://1.1.1.1/image.iso', ['1.1.1.1']));
    }
}
