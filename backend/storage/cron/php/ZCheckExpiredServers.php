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

namespace App\Cron;

/**
 * CheckExpiredServers - Cron task for automatically suspending expired servers and VMs.
 *
 * This cron job runs every 5 minutes and handles:
 * - Suspending game servers that have reached their expiry date
 * - Suspending VM instances that have reached their expiry date
 */

use App\App;
use App\Chat\Server;
use App\Chat\VmNode;
use App\Chat\Database;
use App\Chat\VmInstance;
use App\Config\ConfigInterface;
use App\Services\Vm\VmInstanceUtil;
use App\Helpers\ModerationReasonHelper;
use App\Services\Webhooks\WebhookPayloads;
use App\Cli\Utils\MinecraftColorCodeSupport;
use App\Services\Server\WingsSuspensionSync;
use App\Services\Webhooks\WebhookDispatcher;
use App\Services\Notifications\InboxNotifier;

class ZCheckExpiredServers implements TimeTask
{
    /**
     * Entry point for the cron CheckExpiredServers.
     */
    public function run()
    {
        $cron = new Cron('check-expired-servers', '5M');
        $force = true;
        try {
            $cron->runIfDue(function () {
                $this->processTask();
            }, $force);
        } catch (\Exception $e) {
            $app = App::getInstance(false, true);
            $app->getLogger()->error('Failed to process CheckExpiredServers: ' . $e->getMessage());
        }
    }

    /**
     * Process the main task logic.
     */
    private function processTask()
    {
        $app = App::getInstance(false, true);
        $logger = $app->getLogger();
        MinecraftColorCodeSupport::sendOutputWithNewLine('&aProcessing CheckExpiredServers...');

        $suspendedServers = 0;
        $suspendedVms = 0;

        // Check and suspend expired game servers
        try {
            $suspendedServers = $this->checkExpiredGameServers();
            if ($suspendedServers > 0) {
                $logger->info('Suspended ' . $suspendedServers . ' expired game server(s)');
                MinecraftColorCodeSupport::sendOutputWithNewLine('&aSuspended ' . $suspendedServers . ' expired game server(s)');
            }
        } catch (\Exception $e) {
            $logger->error('Failed to check expired game servers: ' . $e->getMessage());
            MinecraftColorCodeSupport::sendOutputWithNewLine('&cFailed to check expired game servers: ' . $e->getMessage());
        }

        // Check and suspend expired VM instances
        try {
            $suspendedVms = $this->checkExpiredVmInstances();
            if ($suspendedVms > 0) {
                $logger->info('Suspended ' . $suspendedVms . ' expired VM instance(s)');
                MinecraftColorCodeSupport::sendOutputWithNewLine('&aSuspended ' . $suspendedVms . ' expired VM instance(s)');
            }
        } catch (\Exception $e) {
            $logger->error('Failed to check expired VM instances: ' . $e->getMessage());
            MinecraftColorCodeSupport::sendOutputWithNewLine('&cFailed to check expired VM instances: ' . $e->getMessage());
        }

        try {
            $warned = $this->warnExpiringVmInstances();
            if ($warned > 0) {
                MinecraftColorCodeSupport::sendOutputWithNewLine('&aWarned ' . $warned . ' VDS owner(s) about upcoming expiry');
            }
        } catch (\Throwable $e) {
            $logger->error('Failed to send VDS expiry warnings: ' . $e->getMessage());
        }

        if ($suspendedServers === 0 && $suspendedVms === 0) {
            MinecraftColorCodeSupport::sendOutputWithNewLine('&7No expired servers or VMs found');
        }

        MinecraftColorCodeSupport::sendOutputWithNewLine('&aCheckExpiredServers completed successfully');
    }

    /**
     * Check and suspend expired game servers.
     *
     * @return int Number of servers suspended
     */
    private function checkExpiredGameServers(): int
    {
        $pdo = Database::getPdoConnection();
        $logger = App::getInstance(false, true)->getLogger();

        // Find servers that have expired and are not already suspended
        $stmt = $pdo->prepare('
            SELECT id, uuid, name, owner_id, expires_at
            FROM featherpanel_servers
            WHERE expires_at IS NOT NULL
              AND expires_at <= NOW()
              AND suspended = 0
        ');
        $stmt->execute();
        $expiredServers = $stmt->fetchAll(\PDO::FETCH_ASSOC);

        $suspendedCount = 0;

        foreach ($expiredServers as $server) {
            try {
                // Suspend the server
                $reason = ModerationReasonHelper::formatReason('payment_overdue', 'Service expired on ' . $server['expires_at']);
                $success = Server::updateServerById((int) $server['id'], ModerationReasonHelper::suspensionAppliedFields($reason, [
                    'uuid' => 'system',
                    'username' => 'System',
                ]));

                if ($success) {
                    ++$suspendedCount;
                    $fresh = Server::getServerById((int) $server['id']);
                    if ($fresh && !WingsSuspensionSync::afterSuspend($fresh)) {
                        $logger->warning('Auto-suspended expired server in the panel, but Wings could not be updated: ' . $server['name'] . ' (ID: ' . $server['id'] . ')');
                    }
                    WebhookDispatcher::dispatch('server.suspended', static fn (): array => [
                        'server' => WebhookPayloads::server($fresh ?: $server),
                        'source' => 'expiry',
                        'actor' => null,
                    ]);
                    $logger->info('Auto-suspended expired server: ' . $server['name'] . ' (ID: ' . $server['id'] . ', Expired: ' . $server['expires_at'] . ')');
                } else {
                    $logger->error('Failed to suspend expired server: ' . $server['name'] . ' (ID: ' . $server['id'] . ')');
                }
            } catch (\Exception $e) {
                $logger->error('Error suspending server ' . $server['name'] . ' (ID: ' . $server['id'] . '): ' . $e->getMessage());
            }
        }

        return $suspendedCount;
    }

    /**
     * Check and suspend expired VM instances.
     *
     * @return int Number of VMs suspended
     */
    private function checkExpiredVmInstances(): int
    {
        $pdo = Database::getPdoConnection();
        $logger = App::getInstance(false, true)->getLogger();

        // Find VM instances that have expired and are not already suspended
        $stmt = $pdo->prepare('
            SELECT id, vmid, vm_node_id, vm_type, hostname, user_uuid, expires_at
            FROM featherpanel_vm_instances
            WHERE expires_at IS NOT NULL
              AND expires_at <= NOW()
              AND suspended = 0
        ');
        $stmt->execute();
        $expiredVms = $stmt->fetchAll(\PDO::FETCH_ASSOC);

        $suspendedCount = 0;

        foreach ($expiredVms as $vm) {
            try {
                // Suspend the VM instance
                $reason = ModerationReasonHelper::formatReason('payment_overdue', 'Service expired on ' . ($vm['expires_at'] ?? ''));
                $success = VmInstance::update((int) $vm['id'], ModerationReasonHelper::suspensionAppliedFields($reason, [
                    'uuid' => 'system',
                    'username' => 'System',
                ]));

                if ($success) {
                    ++$suspendedCount;
                    $this->stopExpiredVm($vm);
                    WebhookDispatcher::dispatch('vds.suspended', static fn (): array => [
                        'vds' => WebhookPayloads::vds(VmInstance::getById((int) $vm['id']) ?? $vm),
                        'source' => 'expiry',
                        'actor' => null,
                    ]);
                    $logger->info('Auto-suspended expired VM: ' . ($vm['hostname'] ?? 'VM-' . $vm['vmid']) . ' (ID: ' . $vm['id'] . ', Expired: ' . $vm['expires_at'] . ')');
                } else {
                    $logger->error('Failed to suspend expired VM: ' . ($vm['hostname'] ?? 'VM-' . $vm['vmid']) . ' (ID: ' . $vm['id'] . ')');
                }
            } catch (\Exception $e) {
                $logger->error('Error suspending VM ' . ($vm['hostname'] ?? 'VM-' . $vm['vmid']) . ' (ID: ' . $vm['id'] . '): ' . $e->getMessage());
            }
        }

        return $suspendedCount;
    }

    /** Power off an expired VDS (setting vds_expiry_stop_vm). Best effort: the suspension already applies. */
    private function stopExpiredVm(array $vm): void
    {
        $config = App::getInstance(false, true)->getConfig();
        if ($config->getSetting(ConfigInterface::VDS_EXPIRY_STOP_VM, 'true') !== 'true') {
            return;
        }
        try {
            $full = VmInstance::getById((int) $vm['id']);
            $node = $full ? VmNode::getVmNodeById((int) $full['vm_node_id']) : null;
            if (!$full || !$node || empty($full['pve_node'])) {
                return;
            }
            $client = VmInstanceUtil::buildProxmoxClientForNode($node);
            $client->stopVm((string) $full['pve_node'], (int) $full['vmid'], (string) ($full['vm_type'] ?? 'qemu'));
        } catch (\Throwable $e) {
            App::getInstance(false, true)->getLogger()->warning('Could not stop expired VDS ' . $vm['id'] . ': ' . $e->getMessage());
        }
    }

    /** Notify owners N days (vds_expiry_warn_days) before a VDS expires; once per expiry date. */
    private function warnExpiringVmInstances(): int
    {
        $config = App::getInstance(false, true)->getConfig();
        $days = max(0, min(60, (int) $config->getSetting(ConfigInterface::VDS_EXPIRY_WARN_DAYS, '3')));
        if ($days === 0) {
            return 0;
        }
        $pdo = Database::getPdoConnection();
        $now = gmdate('Y-m-d H:i:s');
        $stmt = $pdo->prepare('SELECT id, vmid, hostname, user_uuid, expires_at FROM featherpanel_vm_instances
            WHERE expires_at IS NOT NULL AND expires_at > :now AND expires_at <= :until AND suspended = 0 AND expiry_warned_at IS NULL');
        $stmt->execute(['now' => $now, 'until' => gmdate('Y-m-d H:i:s', time() + $days * 86400)]);
        $mark = $pdo->prepare('UPDATE featherpanel_vm_instances SET expiry_warned_at = :now WHERE id = :id');
        $count = 0;
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $vm) {
            $left = max(0, (int) ceil((strtotime((string) $vm['expires_at'] . ' UTC') - time()) / 86400));
            InboxNotifier::vdsExpiring($vm, (string) $vm['expires_at'], $left);
            $mark->execute(['now' => $now, 'id' => $vm['id']]);
            ++$count;
        }

        return $count;
    }
}
