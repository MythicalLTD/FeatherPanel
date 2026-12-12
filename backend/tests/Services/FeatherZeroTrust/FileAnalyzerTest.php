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

namespace App\Tests\Services\FeatherZeroTrust;

use PHPUnit\Framework\TestCase;
use App\Services\FeatherZeroTrust\Configuration;
use App\Services\FeatherZeroTrust\FileAnalyzer;

class FileAnalyzerTest extends TestCase
{
    public function testAnalyzeFileNameDetectsSuspiciousExtension(): void
    {
        $analyzer = $this->analyzer([
            'suspicious_extensions' => ['.exe', '.sh'],
            'suspicious_names' => [],
            'max_jar_size' => 5_000_000,
        ]);

        $result = $analyzer->analyzeFileName('payload.EXE', 100);
        $this->assertTrue($result['isSuspicious']);
        $this->assertSame('suspicious_extension', $result['detectionType']);
        $this->assertStringContainsString('exe', $result['reason']);
    }

    public function testAnalyzeFileNameDetectsSuspiciousNamePattern(): void
    {
        $analyzer = $this->analyzer([
            'suspicious_extensions' => [],
            'suspicious_names' => ['miner', 'xmrig'],
            'max_jar_size' => 5_000_000,
        ]);

        $result = $analyzer->analyzeFileName('plugins/MyMinerHelper.jar', 9_000_000);
        $this->assertTrue($result['isSuspicious']);
        $this->assertSame('suspicious_name', $result['detectionType']);
        $this->assertStringContainsString('miner', $result['reason']);
    }

    public function testAnalyzeFileNameDetectsSmallJarWhenExtensionNotFlagged(): void
    {
        $analyzer = $this->analyzer([
            'suspicious_extensions' => ['.exe'],
            'suspicious_names' => [],
            'max_jar_size' => 1_000_000,
        ]);

        $small = $analyzer->analyzeFileName('plugin.jar', 500);
        $this->assertTrue($small['isSuspicious']);
        $this->assertSame('small_jar', $small['detectionType']);

        $large = $analyzer->analyzeFileName('plugin.jar', 2_000_000);
        $this->assertFalse($large['isSuspicious']);

        $empty = $analyzer->analyzeFileName('plugin.jar', 0);
        $this->assertFalse($empty['isSuspicious']);
    }

    public function testAnalyzeFileNameCleanFile(): void
    {
        $analyzer = $this->analyzer([
            'suspicious_extensions' => ['.exe'],
            'suspicious_names' => ['miner'],
            'max_jar_size' => 100,
        ]);
        $result = $analyzer->analyzeFileName('server.properties', 2048);
        $this->assertSame([
            'isSuspicious' => false,
            'reason' => '',
            'detectionType' => '',
        ], $result);
    }

    public function testAnalyzeFileContentEmptyIsClean(): void
    {
        $analyzer = $this->analyzer($this->contentConfig());
        $this->assertFalse($analyzer->analyzeFileContent('', 'x.js')['isSuspicious']);
    }

    public function testAnalyzeFileContentMatchesLiteralPatterns(): void
    {
        $analyzer = $this->analyzer($this->contentConfig([
            'suspicious_patterns' => ['stratum+tcp://', 'eval('],
        ]));

        $mining = $analyzer->analyzeFileContent('pool = stratum+tcp://x', 'config.yml');
        $this->assertTrue($mining['isSuspicious']);
        $this->assertSame('mining_pool', $mining['detectionType']);

        $obfuscated = $analyzer->analyzeFileContent('<?php eval(base64_decode("x"));', 'shell.php');
        $this->assertTrue($obfuscated['isSuspicious']);
        $this->assertSame('obfuscated_code', $obfuscated['detectionType']);
    }

    public function testAnalyzeFileContentAcceptsRegexPatterns(): void
    {
        $analyzer = $this->analyzer($this->contentConfig([
            'suspicious_patterns' => ['/socks\\d+/i'],
        ]));
        $result = $analyzer->analyzeFileContent('socks5=1', 'proxies.txt');
        $this->assertTrue($result['isSuspicious']);
        $this->assertSame('proxy_config', $result['detectionType']);
    }

    public function testAnalyzeFileContentWhatsappIndicatorsInPackageJson(): void
    {
        $analyzer = $this->analyzer($this->contentConfig([
            'suspicious_patterns' => [],
            'whatsapp_indicators' => ['baileys', 'whatsapp-web.js'],
        ]));

        $hit = $analyzer->analyzeFileContent(
            '{"dependencies":{"baileys":"1.0.0"}}',
            'package.json'
        );
        $this->assertTrue($hit['isSuspicious']);
        $this->assertSame('whatsapp_bot', $hit['detectionType']);

        $miss = $analyzer->analyzeFileContent(
            '{"dependencies":{"baileys":"1.0.0"}}',
            'other.json'
        );
        $this->assertFalse($miss['isSuspicious']);
    }

    public function testAnalyzeFileContentSuspiciousContentStrings(): void
    {
        $analyzer = $this->analyzer($this->contentConfig([
            'suspicious_patterns' => [],
            'suspicious_content' => ['xmrig', 'hashvault'],
        ]));
        $result = $analyzer->analyzeFileContent("launch XmRig now", 'start.sh');
        $this->assertTrue($result['isSuspicious']);
        $this->assertSame('suspicious_content', $result['detectionType']);
        $this->assertStringContainsString('xmrig', strtolower($result['reason']));
    }

    public function testDetectionTypeFallbackForUnclassifiedPattern(): void
    {
        $analyzer = $this->analyzer($this->contentConfig([
            'suspicious_patterns' => ['totally-unique-marker'],
        ]));
        $result = $analyzer->analyzeFileContent('totally-unique-marker here', 'a.txt');
        $this->assertSame('suspicious_content', $result['detectionType']);
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function analyzer(array $overrides): FileAnalyzer
    {
        $config = $this->createStub(Configuration::class);
        $config->method('getAll')->willReturn($overrides);

        return new FileAnalyzer($config);
    }

    /**
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    private function contentConfig(array $overrides = []): array
    {
        return array_merge([
            'suspicious_patterns' => [],
            'whatsapp_indicators' => [],
            'suspicious_content' => [],
        ], $overrides);
    }
}
