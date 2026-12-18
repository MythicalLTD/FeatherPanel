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
use App\Helpers\DaemonCapabilities;
use App\Helpers\DaemonFeatureProbe;

/**
 * The panel prefers the features a daemon reports on /api/system and falls back to the static matrix.
 */
class DaemonCapabilitiesLiveFeaturesTest extends TestCase
{
    protected function setUp(): void
    {
        DaemonCapabilities::setLiveFeatureResolver(static fn (array $node): mixed => null);
    }

    protected function tearDown(): void
    {
        DaemonCapabilities::setLiveFeatureResolver(null);
        DaemonFeatureProbe::resetMemo();
    }

    public function testStaticMatrixMarksFileOpProgressForBothDaemons(): void
    {
        $this->assertTrue(DaemonCapabilities::forType('featherwings')->supports(DaemonCapabilities::FEATURE_FILE_OP_PROGRESS));
        $this->assertTrue(DaemonCapabilities::forType('wings_rs')->supports(DaemonCapabilities::FEATURE_FILE_OP_PROGRESS));
    }

    public function testWingsRsSupportsTrashAndAborts(): void
    {
        $caps = DaemonCapabilities::forType('wings_rs');
        foreach ([
            DaemonCapabilities::FEATURE_TRASH,
            DaemonCapabilities::FEATURE_INSTALL_ABORT,
            DaemonCapabilities::FEATURE_BACKUP_ABORT,
            DaemonCapabilities::FEATURE_DIRECTORY_DOWNLOAD,
            DaemonCapabilities::FEATURE_SYSTEM_LOGS,
            DaemonCapabilities::FEATURE_BACKUP_BROWSE,
            DaemonCapabilities::FEATURE_FILE_HISTORY,
            DaemonCapabilities::FEATURE_FILE_COLLABORATION,
        ] as $feature) {
            $this->assertTrue($caps->supports($feature), $feature);
        }
    }

    public function testFeatherWingsStaticDefaultsStayConservative(): void
    {
        $caps = DaemonCapabilities::forType('featherwings');
        $this->assertTrue($caps->supports(DaemonCapabilities::FEATURE_TRASH));
        $this->assertTrue($caps->supports(DaemonCapabilities::FEATURE_FILE_HISTORY));
        $this->assertTrue($caps->supports(DaemonCapabilities::FEATURE_FILE_COLLABORATION));
        $this->assertFalse($caps->supports(DaemonCapabilities::FEATURE_DIRECTORY_DOWNLOAD));
        $this->assertFalse($caps->supports(DaemonCapabilities::FEATURE_BACKUP_BROWSE));
        $this->assertFalse($caps->supports(DaemonCapabilities::FEATURE_INSTALL_ABORT));
    }

    public function testLiveFeaturesOverrideTheMatrixBothWays(): void
    {
        $caps = DaemonCapabilities::forType('featherwings')->withLiveFeatures([
            'directory_download' => true,
            'install_abort' => true,
            'file_collaboration' => false,
            'resumable_backup_upload' => true,
        ]);

        $this->assertTrue($caps->supports(DaemonCapabilities::FEATURE_DIRECTORY_DOWNLOAD));
        $this->assertTrue($caps->supports(DaemonCapabilities::FEATURE_INSTALL_ABORT));
        $this->assertFalse($caps->supports(DaemonCapabilities::FEATURE_FILE_COLLABORATION));
        // Not reported: static matrix still decides.
        $this->assertTrue($caps->supports(DaemonCapabilities::FEATURE_TRASH));
        $this->assertTrue($caps->supportsStatically(DaemonCapabilities::FEATURE_FILE_COLLABORATION));
        $this->assertSame(['directory_download' => true, 'install_abort' => true, 'file_collaboration' => false], $caps->liveFeatures());
        $this->assertArrayNotHasKey('resumable_backup_upload', $caps->toArray());
        $this->assertTrue($caps->toArray()['directory_download']);
    }

    public function testNormalizeAcceptsListsAndBooleanStrings(): void
    {
        $this->assertSame(
            ['trash' => true, 'backup_browse' => true],
            DaemonCapabilities::normalizeLiveFeatures(['trash', 'unknown_feature', 'backup_browse', 7])
        );
        $this->assertSame(
            ['trash' => false, 'system_logs' => true, 'install_abort' => true],
            DaemonCapabilities::normalizeLiveFeatures(['trash' => 'false', 'system_logs' => 1, 'install_abort' => 'true', 'core' => ['x']])
        );
        $this->assertSame([], DaemonCapabilities::normalizeLiveFeatures('nope'));
        $this->assertSame([], DaemonCapabilities::normalizeLiveFeatures(null));
    }

    public function testFromNodePrefersInlineAndResolvedLiveFeatures(): void
    {
        $inline = DaemonCapabilities::fromNode([
            'id' => 1,
            'daemon_type' => 'featherwings',
            'live_features' => ['backup_browse' => true],
        ]);
        $this->assertTrue($inline->supports(DaemonCapabilities::FEATURE_BACKUP_BROWSE));

        DaemonCapabilities::setLiveFeatureResolver(static fn (array $node): mixed => (int) ($node['id'] ?? 0) === 9 ? ['system_logs' => true] : null);
        $this->assertTrue(DaemonCapabilities::fromNode(['id' => 9, 'daemon_type' => 'featherwings'])->supports(DaemonCapabilities::FEATURE_SYSTEM_LOGS));
        $this->assertFalse(DaemonCapabilities::fromNode(['id' => 10, 'daemon_type' => 'featherwings'])->supports(DaemonCapabilities::FEATURE_SYSTEM_LOGS));
    }

    public function testResolverFailureFallsBackToMatrix(): void
    {
        DaemonCapabilities::setLiveFeatureResolver(static function (array $node): mixed {
            throw new RuntimeException('cache down');
        });

        $caps = DaemonCapabilities::fromNode(['id' => 3, 'daemon_type' => 'wings_rs']);
        $this->assertTrue($caps->supports(DaemonCapabilities::FEATURE_TRASH));
        $this->assertFalse($caps->hasLiveFeatures());
    }

    public function testProbeMemoFeedsFromNode(): void
    {
        DaemonCapabilities::setLiveFeatureResolver(null);
        $nodeId = random_int(900000, 999999);

        $stored = DaemonFeatureProbe::remember($nodeId, ['install_abort' => true, 'allocation_firewall' => true, 'cpu_burst' => true]);
        $this->assertSame(['install_abort' => true, 'allocation_firewall' => true], $stored);

        $caps = DaemonCapabilities::fromNode(['id' => $nodeId, 'daemon_type' => 'featherwings']);
        $this->assertTrue($caps->supports(DaemonCapabilities::FEATURE_INSTALL_ABORT));

        $this->assertNull(DaemonFeatureProbe::remember($nodeId, ['cpu_burst' => true]));
        $this->assertFalse(DaemonCapabilities::fromNode(['id' => $nodeId, 'daemon_type' => 'featherwings'])->supports(DaemonCapabilities::FEATURE_INSTALL_ABORT));
        DaemonFeatureProbe::forget($nodeId);
    }

    public function testEveryFeatureHasAFrontendKey(): void
    {
        $ts = (string) file_get_contents(dirname(__DIR__, 3) . '/frontendv2/src/lib/daemonCapabilities.ts');
        foreach (DaemonCapabilities::ALL_FEATURES as $feature) {
            $this->assertStringContainsString("'" . $feature . "'", $ts, $feature);
        }
    }
}
