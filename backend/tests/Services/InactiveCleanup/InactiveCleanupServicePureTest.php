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

namespace App\Tests\Services\InactiveCleanup;

use PHPUnit\Framework\TestCase;
use App\Services\InactiveCleanup\InactiveCleanupService;

/**
 * Pure InactiveCleanupService: token, plan branching via seam overrides, execute deferral
 * (no DB, Wings, mail, or Activity writes).
 */
class InactiveCleanupServicePureTest extends TestCase
{
    public function testTokenFingerprintsServerSteps(): void
    {
        $a = [
            ['server_id' => 1, 'step' => 'warn'],
            ['server_id' => 2, 'step' => 'delete'],
        ];
        $b = [
            ['server_id' => 1, 'step' => 'warn'],
            ['server_id' => 2, 'step' => 'suspend'],
        ];

        $this->assertSame(
            hash('sha256', '1:warn|2:delete'),
            InactiveCleanupService::token($a)
        );
        $this->assertNotSame(InactiveCleanupService::token($a), InactiveCleanupService::token($b));
        $this->assertSame(hash('sha256', ''), InactiveCleanupService::token([]));
    }

    public function testStageAndDestructiveConstants(): void
    {
        $this->assertSame('warned', InactiveCleanupService::STAGE_WARNED);
        $this->assertSame('suspended', InactiveCleanupService::STAGE_SUSPENDED);
        $this->assertSame('archiving', InactiveCleanupService::STAGE_ARCHIVING);
        $this->assertSame('archive_failed', InactiveCleanupService::STAGE_ARCHIVE_FAILED);
        $this->assertSame(['suspend', 'archive', 'delete'], InactiveCleanupService::DESTRUCTIVE_STEPS);
        $this->assertSame(24, InactiveCleanupService::ARCHIVE_TIMEOUT_HOURS);
    }

    public function testPlanBranchesForExemptWarnClearWaitAndSkip(): void
    {
        $now = 1_700_000_000;
        $inactiveAt = gmdate('Y-m-d H:i:s', $now - 40 * 86400);
        $recentAt = gmdate('Y-m-d H:i:s', $now - 2 * 86400);
        $warnedAt = gmdate('Y-m-d H:i:s', $now - 2 * 86400);

        $svc = $this->stubService([
            'inactive_days' => 30,
            'grace_days' => 7,
            'action' => 'delete',
            'warn_owner' => true,
            'max_actions_per_run' => 10,
        ], $now, true);

        $svc->rows = [
            $this->server(1, 'exempt', $inactiveAt, inactivity_exempt: 1),
            $this->server(2, 'fresh-warn', $inactiveAt, stage: null),
            $this->server(3, 'active-clear', $recentAt, stage: InactiveCleanupService::STAGE_WARNED),
            $this->server(4, 'staff-susp', $inactiveAt, suspended: 1, stage: null),
            $this->server(5, 'waiting', $inactiveAt, stage: InactiveCleanupService::STAGE_WARNED, stageAt: $warnedAt),
            $this->server(6, 'archiving', $inactiveAt, stage: InactiveCleanupService::STAGE_ARCHIVING),
            $this->server(7, 'failed', $inactiveAt, stage: InactiveCleanupService::STAGE_ARCHIVE_FAILED),
            $this->server(8, 'notify-done', $inactiveAt, stage: InactiveCleanupService::STAGE_WARNED, stageAt: gmdate('Y-m-d H:i:s', $now - 10 * 86400)),
        ];

        // notify-done uses action=delete with grace elapsed → step delete; swap policy for notify later.
        $plan = $svc->plan();
        $byId = [];
        foreach ($plan['items'] as $item) {
            $byId[$item['server_id']] = $item;
        }

        $this->assertSame('skip', $byId[1]['step']);
        $this->assertSame('exempt', $byId[1]['reason']);
        $this->assertSame('warn', $byId[2]['step']);
        $this->assertSame(gmdate('Y-m-d H:i:s', $now + 7 * 86400), $byId[2]['due_at']);
        $this->assertSame('clear', $byId[3]['step']);
        $this->assertSame('skip', $byId[4]['step']);
        $this->assertSame('suspended_by_staff', $byId[4]['reason']);
        $this->assertSame('wait', $byId[5]['step']);
        $this->assertSame('archive_check', $byId[6]['step']);
        $this->assertSame('skip', $byId[7]['step']);
        $this->assertSame('archive_failed', $byId[7]['reason']);
        $this->assertSame('delete', $byId[8]['step']);
        $this->assertSame(InactiveCleanupService::token($plan['items']), $plan['token']);
        $this->assertTrue($plan['archive_available']);
        $this->assertSame(1, $plan['counts']['warn']);
    }

    public function testPlanSkipsArchiveWhenS3UnavailableAndNotifyAlreadyDone(): void
    {
        $now = 1_700_000_000;
        $inactiveAt = gmdate('Y-m-d H:i:s', $now - 40 * 86400);
        $oldWarn = gmdate('Y-m-d H:i:s', $now - 20 * 86400);

        $archiveSvc = $this->stubService([
            'inactive_days' => 30,
            'grace_days' => 7,
            'action' => 'archive',
            'warn_owner' => true,
            'max_actions_per_run' => 5,
        ], $now, false);
        $archiveSvc->rows = [
            $this->server(1, 'need-s3', $inactiveAt, stage: InactiveCleanupService::STAGE_WARNED, stageAt: $oldWarn),
        ];
        $plan = $archiveSvc->plan();
        $this->assertSame('skip', $plan['items'][0]['step']);
        $this->assertSame('archive_needs_s3', $plan['items'][0]['reason']);
        $this->assertFalse($plan['archive_available']);

        $notifySvc = $this->stubService([
            'inactive_days' => 30,
            'grace_days' => 7,
            'action' => 'notify',
            'warn_owner' => true,
            'max_actions_per_run' => 5,
        ], $now, true);
        $notifySvc->rows = [
            $this->server(2, 'already', $inactiveAt, stage: InactiveCleanupService::STAGE_WARNED, stageAt: $oldWarn),
        ];
        $this->assertSame([], $notifySvc->plan()['items']);
    }

    public function testExecuteDefersDestructiveAndIgnoresSkipWait(): void
    {
        $svc = $this->stubService([
            'inactive_days' => 30,
            'grace_days' => 7,
            'action' => 'delete',
            'warn_owner' => true,
            'max_actions_per_run' => 1,
        ], 1_700_000_000, true);

        $out = $svc->execute([
            'items' => [
                ['server_id' => 1, 'name' => 'a', 'step' => 'skip'],
                ['server_id' => 2, 'name' => 'b', 'step' => 'wait'],
                ['server_id' => 3, 'name' => 'c', 'step' => 'delete'],
                ['server_id' => 4, 'name' => 'd', 'step' => 'suspend'],
            ],
        ], false);

        $this->assertSame(2, $out['deferred']);
        $this->assertSame([], $out['applied']);
        $this->assertSame(0, $out['failed']);
        $this->assertSame([], $out['results']);
    }

    /**
     * @param array<string, mixed> $policy
     */
    private function stubService(array $policy, int $now, bool $archiveAvailable): InactiveCleanupService
    {
        return new class ($policy, $now, $archiveAvailable) extends InactiveCleanupService {
            /** @var list<array<string, mixed>> */
            public array $rows = [];

            public function __construct(
                array $policy,
                private int $fixedNow,
                private bool $archiveOk,
            ) {
                parent::__construct($policy);
            }

            protected function servers(): array
            {
                return $this->rows;
            }

            protected function now(): int
            {
                return $this->fixedNow;
            }

            public function archiveAvailable(): bool
            {
                return $this->archiveOk;
            }
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function server(
        int $id,
        string $name,
        string $lastActivityAt,
        int $suspended = 0,
        int $inactivity_exempt = 0,
        ?string $stage = null,
        ?string $stageAt = null,
    ): array {
        return [
            'id' => $id,
            'uuidShort' => sprintf('%08x', $id),
            'name' => $name,
            'owner_id' => 10 + $id,
            'node_id' => 1,
            'disk' => 1024,
            'suspended' => $suspended,
            'inactivity_exempt' => $inactivity_exempt,
            'inactivity_stage' => $stage,
            'inactivity_stage_at' => $stageAt,
            'username' => 'owner' . $id,
            'last_activity_at' => $lastActivityAt,
        ];
    }
}
