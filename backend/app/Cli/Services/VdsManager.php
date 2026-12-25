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

namespace App\Cli\Services;

use App\App;
use App\Chat\User;
use App\Chat\VmNode;
use App\Chat\VmTask;
use App\Chat\Activity;
use App\Chat\VmInstance;
use App\Config\ConfigInterface;
use App\Chat\VmInstanceActivity;
use App\Cli\Support\CliException;
use App\Services\Proxmox\Proxmox;
use App\Mail\templates\VmSuspended;
use App\Services\Vm\VmInstanceUtil;
use App\Mail\templates\VmUnsuspended;
use App\Helpers\ModerationReasonHelper;
use App\Plugins\Events\Events\VdsEvent;
use App\Services\Webhooks\WebhookPayloads;
use App\Services\Webhooks\WebhookDispatcher;

/**
 * VDS moderation and power actions from the command line. Power actions go
 * through the same task queue as the admin area.
 */
class VdsManager
{
    public const POWER_ACTIONS = ['start', 'stop', 'reboot'];

    /** @return array<string, mixed> */
    public static function find(string $identifier): array
    {
        $identifier = trim($identifier);
        $instance = ctype_digit($identifier) ? VmInstance::getById((int) $identifier) : null;
        if ($instance !== null) {
            return $instance;
        }
        $matches = array_values(array_filter(
            VmInstance::getAll(1, 50, $identifier),
            static fn (array $row): bool => strcasecmp((string) $row['hostname'], $identifier) === 0
        ));
        if (count($matches) > 1) {
            throw new CliException("\"$identifier\" matches several VDS, use one of the ids: " . implode(', ', array_column($matches, 'id')));
        }
        $instance = $matches === [] ? null : VmInstance::getById((int) $matches[0]['id']);

        return $instance ?? throw new CliException("No VDS found for \"$identifier\" (use an id or hostname)");
    }

    /**
     * @return array{rows: list<array<string, mixed>>, total: int}
     */
    public static function search(int $page, int $limit, string $search, ?int $nodeId = null): array
    {
        $nodes = $nodeId === null ? null : [$nodeId];

        return [
            'rows' => array_map(self::describe(...), array_values(VmInstance::getAll($page, $limit, $search, $nodes))),
            'total' => VmInstance::countAll($search, $nodes),
        ];
    }

    /**
     * @param array<string, mixed> $instance
     *
     * @return array<string, mixed>
     */
    public static function describe(array $instance): array
    {
        return [
            'id' => (int) $instance['id'],
            'vmid' => (int) $instance['vmid'],
            'hostname' => $instance['hostname'],
            'owner' => $instance['user_username'] ?? ((int) $instance['is_system'] === 1 ? 'System' : null),
            'node' => $instance['node_name'] ?? null,
            'proxmox_node' => $instance['pve_node'],
            'type' => $instance['vm_type'],
            'status' => $instance['status'],
            'suspended' => (int) $instance['suspended'] === 1,
            'suspension_reason' => $instance['suspension_reason'],
            'ip_address' => $instance['ip_address'],
            'memory_mb' => (int) $instance['memory'],
            'cores' => (int) $instance['cpus'] * (int) $instance['cores'],
            'disk_gb' => (int) $instance['disk_gb'],
            'expires_at' => $instance['expires_at'],
            'created_at' => $instance['created_at'],
        ];
    }

    /**
     * Live state, asked from Proxmox.
     *
     * @param array<string, mixed> $instance
     *
     * @return array<string, mixed>
     */
    public static function status(array $instance): array
    {
        $client = self::client($instance, 10);
        $result = $client->getVmStatusCurrent(self::proxmoxNode($instance, $client), (int) $instance['vmid'], (string) $instance['vm_type']);
        if (!$result['ok']) {
            throw new CliException('Proxmox did not answer: ' . $result['error']);
        }
        $status = $result['status'];

        return [
            'hostname' => $instance['hostname'],
            'state' => $status['status'] ?? 'unknown',
            'suspended' => (int) $instance['suspended'] === 1,
            'cpu_percent' => round(100 * (float) ($status['cpu'] ?? 0), 1),
            'memory_mb' => intdiv((int) ($status['mem'] ?? 0), 1048576),
            'memory_limit_mb' => intdiv((int) ($status['maxmem'] ?? 0), 1048576),
            'uptime_seconds' => (int) ($status['uptime'] ?? 0),
        ];
    }

    /** @param array<string, mixed> $instance */
    public static function power(array $instance, string $action): void
    {
        if ((int) $instance['suspended'] === 1 && $action !== 'stop') {
            throw new CliException('VDS is suspended');
        }
        $id = (int) $instance['id'];
        $taskId = bin2hex(random_bytes(16));
        $saved = VmTask::create([
            'task_id' => $taskId,
            'instance_id' => $id,
            'vm_node_id' => (int) $instance['vm_node_id'],
            'task_type' => 'power',
            'status' => 'pending',
            'target_node' => self::proxmoxNode($instance, self::client($instance, 10)),
            'vmid' => (int) $instance['vmid'],
            'data' => ['action' => $action, 'instance_id' => $id, 'vm_type' => $instance['vm_type']],
            'user_uuid' => null,
        ]);
        if (!$saved) {
            throw new CliException('Failed to queue the power action');
        }
        self::history($instance, "vm:power.$action.scheduled", ['task_id' => $taskId]);
        Events::emit(VdsEvent::onVdsPowerAction(), self::payload($instance) + ['action' => $action, 'task_id' => $taskId]);
    }

    /** @param array<string, mixed> $instance */
    public static function suspend(array $instance, string $reason): void
    {
        if ((int) $instance['suspended'] === 1) {
            throw new CliException('VDS is already suspended');
        }
        $reason = ModerationReasonHelper::normalizeDetails($reason);
        $error = ModerationReasonHelper::validateReason($reason);
        if ($error !== null) {
            throw new CliException($error);
        }
        if (!VmInstance::update((int) $instance['id'], ModerationReasonHelper::suspensionAppliedFields($reason, null))) {
            throw new CliException('Failed to suspend the VDS, see the panel log');
        }

        $stopError = null;
        try {
            $client = self::client($instance, 30);
            $result = $client->stopVm(self::proxmoxNode($instance, $client), (int) $instance['vmid'], (string) $instance['vm_type']);
            $stopError = $result['ok'] ? null : (string) $result['error'];
        } catch (CliException $e) {
            $stopError = $e->getMessage();
        }

        self::announce($instance, 'vm_instance_suspend', 'Suspended VDS ' . $instance['hostname'] . ' from the command line: ' . $reason);
        self::history($instance, 'vm:suspended');
        Events::emit(VdsEvent::onVdsSuspended(), self::payload($instance));
        self::webhook('vds.suspended', $instance);
        self::mail(VmSuspended::class, $instance, 'VM suspended on %s', ['suspension_reason' => $reason]);

        if ($stopError !== null) {
            throw new CliException('The VDS is marked as suspended, but it could not be stopped: ' . $stopError);
        }
    }

    /** @param array<string, mixed> $instance */
    public static function unsuspend(array $instance): void
    {
        if ((int) $instance['suspended'] !== 1) {
            throw new CliException('VDS is not suspended');
        }
        if (!VmInstance::update((int) $instance['id'], ModerationReasonHelper::suspensionClearedFields())) {
            throw new CliException('Failed to unsuspend the VDS, see the panel log');
        }
        self::announce($instance, 'vm_instance_unsuspend', 'Unsuspended VDS ' . $instance['hostname'] . ' from the command line');
        self::history($instance, 'vm:unsuspended');
        Events::emit(VdsEvent::onVdsUnsuspended(), self::payload($instance));
        self::webhook('vds.unsuspended', $instance);
        self::mail(VmUnsuspended::class, $instance, 'VM unsuspended on %s', []);
    }

    /** @param array<string, mixed> $instance */
    private static function client(array $instance, int $timeout): Proxmox
    {
        $node = VmNode::getVmNodeById((int) $instance['vm_node_id']) ?? throw new CliException('VDS node not found');
        try {
            return VmInstanceUtil::buildProxmoxClientForNode(['timeout' => $timeout] + $node);
        } catch (\Throwable $e) {
            throw new CliException('Cannot connect to Proxmox: ' . $e->getMessage(), 0, $e);
        }
    }

    /** @param array<string, mixed> $instance */
    private static function proxmoxNode(array $instance, Proxmox $client): string
    {
        if ((string) $instance['pve_node'] !== '') {
            return (string) $instance['pve_node'];
        }
        $found = $client->findNodeByVmid((int) $instance['vmid']);

        return $found['ok'] ? (string) $found['node'] : throw new CliException('Proxmox does not know this VDS (vmid ' . $instance['vmid'] . ')');
    }

    /**
     * @param array<string, mixed> $instance
     *
     * @return array<string, mixed>
     */
    private static function payload(array $instance): array
    {
        return [
            'user_uuid' => null,
            'vds_id' => (int) $instance['id'],
            'vmid' => (int) $instance['vmid'],
            'context' => ['source' => 'cli'],
        ];
    }

    /** @param array<string, mixed> $instance */
    private static function webhook(string $event, array $instance): void
    {
        WebhookDispatcher::dispatch($event, static fn (): array => [
            'vds' => WebhookPayloads::vds(VmInstance::getById((int) $instance['id']) ?? $instance),
            'source' => 'cli',
            'actor' => null,
        ]);
    }

    /**
     * @param array<string, mixed> $instance
     * @param array<string, mixed> $metadata
     */
    private static function history(array $instance, string $event, array $metadata = []): void
    {
        VmInstanceActivity::createActivity([
            'vm_instance_id' => (int) $instance['id'],
            'vm_node_id' => (int) $instance['vm_node_id'],
            'user_id' => null,
            'event' => $event,
            'metadata' => ['hostname' => $instance['hostname'], 'source' => 'cli'] + $metadata,
            'ip' => '127.0.0.1',
        ]);
    }

    /** @param array<string, mixed> $instance */
    private static function announce(array $instance, string $name, string $context): void
    {
        if (!empty($instance['user_uuid'])) {
            Activity::createActivity([
                'user_uuid' => $instance['user_uuid'],
                'name' => $name,
                'context' => $context,
                'ip_address' => '127.0.0.1',
            ]);
        }
        App::getInstance(true)->getLogger()->info('CLI: ' . $context . ' (id ' . $instance['id'] . ')');
    }

    /**
     * @param class-string $template
     * @param array<string, mixed> $instance
     * @param array<string, string> $extra
     */
    private static function mail(string $template, array $instance, string $subject, array $extra): void
    {
        $user = empty($instance['user_uuid']) ? null : User::getUserByUuid((string) $instance['user_uuid']);
        if ($user === null) {
            return;
        }
        try {
            $config = App::getInstance(true)->getConfig();
            $appName = (string) $config->getSetting(ConfigInterface::APP_NAME, 'FeatherPanel');
            $template::send([
                'email' => $user['email'],
                'subject' => sprintf($subject, $appName),
                'app_name' => $appName,
                'app_url' => $config->getSetting(ConfigInterface::APP_URL, 'https://featherpanel.mythical.systems'),
                'first_name' => $user['first_name'],
                'last_name' => $user['last_name'],
                'username' => $user['username'],
                'app_support_url' => $config->getSetting(ConfigInterface::APP_SUPPORT_URL, 'https://discord.mythical.systems'),
                'uuid' => $user['uuid'],
                'enabled' => $config->getSetting(ConfigInterface::SMTP_ENABLED, 'false'),
                'vm_hostname' => $instance['hostname'] ?? 'VM-' . $instance['id'],
            ] + $extra);
        } catch (\Throwable $e) {
            App::getInstance(true)->getLogger()->error('CLI: VDS e-mail could not be queued: ' . $e->getMessage());
        }
    }
}
