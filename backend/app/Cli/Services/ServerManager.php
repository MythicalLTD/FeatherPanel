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
use App\Chat\Node;
use App\Chat\User;
use App\Chat\Server;
use App\Chat\Activity;
use App\Cli\Support\Output;
use App\Services\Wings\Wings;
use App\Config\ConfigInterface;
use App\Cli\Support\CliException;
use App\Mail\MailTemplateSupport;
use App\Mail\templates\ServerBanned;
use App\Services\Wings\WingsResponse;
use App\Mail\templates\ServerUnbanned;
use App\Helpers\ModerationReasonHelper;
use App\Plugins\Events\Events\ServerEvent;
use App\Services\Webhooks\WebhookPayloads;
use App\Services\Server\WingsSuspensionSync;
use App\Services\Webhooks\WebhookDispatcher;
use App\Services\Wings\Services\ServerService;
use App\Services\Server\LifecycleHookPowerGate;
use App\Services\Server\ServerAutoStartService;
use App\Services\Server\LifecycleHookExecutorService;

/**
 * Server moderation and power actions from the command line, with the same
 * daemon sync, lifecycle hooks, webhooks and e-mails as the admin API.
 */
class ServerManager
{
    public const POWER_ACTIONS = ['start', 'stop', 'restart', 'kill'];

    private const ACTOR = ['uuid' => 'system', 'username' => 'CLI'];

    /** @return array<string, mixed> */
    public static function find(string $identifier): array
    {
        $identifier = trim($identifier);
        // A short uuid can be all digits, so an exact match on it wins over the id.
        $server = Server::getServerByUuidShort($identifier) ?? Server::getServerByUuid($identifier);
        if ($server === null && ctype_digit($identifier)) {
            $server = Server::getServerById((int) $identifier);
        }

        return $server ?? throw new CliException("No server found for \"$identifier\" (use an id, uuid or short uuid)");
    }

    /**
     * @return array{rows: list<array<string, mixed>>, total: int}
     */
    public static function search(int $page, int $limit, string $search, ?int $ownerId = null, ?int $nodeId = null): array
    {
        $servers = Server::searchServers(page: $page, limit: $limit, search: $search, ownerId: $ownerId, nodeId: $nodeId);
        $owners = User::getUsersByIds(array_column($servers, 'owner_id'));
        $nodes = array_column(Node::getNodesByIds(array_column($servers, 'node_id')), 'name', 'id');

        return [
            'rows' => array_map(static fn (array $server): array => self::describe(
                $server,
                $owners[(int) $server['owner_id']]['username'] ?? null,
                $nodes[(int) $server['node_id']] ?? null
            ), array_values($servers)),
            'total' => Server::getCount(search: $search, ownerId: $ownerId, nodeId: $nodeId),
        ];
    }

    /**
     * @param array<string, mixed> $server
     *
     * @return array<string, mixed>
     */
    public static function details(array $server): array
    {
        return self::describe(
            $server,
            User::getUserById($server['owner_id'] === null ? null : (int) $server['owner_id'])['username'] ?? null,
            Node::getNodeById((int) $server['node_id'])['name'] ?? null
        );
    }

    /** @param array<string, mixed> $server */
    public static function suspend(array $server, string $reason): void
    {
        if ((int) $server['suspended'] === 1) {
            throw new CliException('Server is already suspended');
        }
        $reason = ModerationReasonHelper::normalizeDetails($reason);
        $error = ModerationReasonHelper::validateReason($reason);
        if ($error !== null) {
            throw new CliException($error);
        }
        if (!Server::updateServerById((int) $server['id'], ModerationReasonHelper::suspensionAppliedFields($reason, self::ACTOR))) {
            throw new CliException('Failed to suspend the server, see the panel log');
        }

        $synced = WingsSuspensionSync::afterSuspend($server);
        self::announce($server, 'suspend_server', 'Suspended server ' . $server['name'] . ' from the command line: ' . $reason);
        Events::emit(ServerEvent::onServerSuspended(), ['server' => $server, 'suspended_by' => self::ACTOR]);
        WebhookDispatcher::dispatch('server.suspended', static fn (): array => [
            'server' => WebhookPayloads::server(Server::getServerById((int) $server['id']) ?? $server),
            'source' => 'cli',
            'reason' => $reason,
            'actor' => null,
        ]);
        self::mail(ServerBanned::class, $server, 'Server suspended on %s', ['suspension_reason' => $reason]);

        if (!$synced) {
            throw new CliException('The server is marked as suspended, but its node could not be updated. Check the node, then unsuspend and suspend again');
        }
    }

    /**
     * Also accepted for a server that is not suspended: repeating it is how a failed
     * node sync is retried.
     *
     * @param array<string, mixed> $server
     */
    public static function unsuspend(array $server): void
    {
        $wasSuspended = (int) $server['suspended'] === 1;
        if ($wasSuspended && !Server::updateServerById((int) $server['id'], ModerationReasonHelper::suspensionClearedFields())) {
            throw new CliException('Failed to unsuspend the server, see the panel log');
        }

        $synced = WingsSuspensionSync::afterUnsuspend($server);
        if ($wasSuspended) {
            $restoredAt = date('Y-m-d H:i');
            self::announce($server, 'unsuspend_server', 'Unsuspended server ' . $server['name'] . ' from the command line');
            Events::emit(ServerEvent::onServerUnsuspended(), ['server' => $server, 'unsuspended_by' => self::ACTOR]);
            WebhookDispatcher::dispatch('server.unsuspended', static fn (): array => [
                'server' => WebhookPayloads::server(Server::getServerById((int) $server['id']) ?? $server),
                'source' => 'cli',
                'actor' => null,
            ]);
            self::mail(ServerUnbanned::class, $server, 'Server unsuspended on %s', [
                'unsuspend_time' => $restoredAt,
                'unsuspension_time' => $restoredAt,
            ]);
        }

        if (!$synced) {
            throw new CliException('The server is not suspended in the panel, but its node could not be updated. Run unsuspend again once the node is reachable');
        }
    }

    /** @param array<string, mixed> $server */
    public static function power(array $server, string $action): void
    {
        if (!in_array($action, self::POWER_ACTIONS, true)) {
            throw new CliException('Power action must be one of: ' . implode(', ', self::POWER_ACTIONS));
        }
        if ((int) $server['suspended'] === 1 && in_array($action, ['start', 'restart'], true)) {
            throw new CliException('Server is suspended');
        }
        $node = Node::getNodeById((int) $server['node_id']) ?? throw new CliException('Node not found');

        $hooks = (new LifecycleHookExecutorService())->executeForPowerAction($server, $node, $action);
        if (LifecycleHookPowerGate::isBlocked($hooks)) {
            throw new CliException(LifecycleHookPowerGate::apiErrorMessage($hooks));
        }

        self::daemon($server, static fn (ServerService $wings, string $uuid): WingsResponse => match ($action) {
            'start' => $wings->startServer($uuid),
            'stop' => $wings->stopServer($uuid),
            'restart' => $wings->restartServer($uuid),
            'kill' => $wings->killServer($uuid),
        }, $action === 'kill' ? 60 : 30);

        ServerAutoStartService::markPowerIntent((int) $server['id'], $action);
        Events::emit(ServerEvent::onServerPowerAction(), [
            'user_uuid' => null,
            'server_uuid' => $server['uuid'],
            'action' => $action,
        ]);
    }

    /** @param array<string, mixed> $server */
    public static function reinstall(array $server): void
    {
        if ((int) $server['suspended'] === 1) {
            throw new CliException('Server is suspended');
        }
        $requestedAt = new \DateTimeImmutable();
        self::daemon($server, static fn (ServerService $wings, string $uuid): WingsResponse => $wings->reinstallServer($uuid));
        // Tracked so a daemon restart during the install ends up as install_failed.
        Server::markInstalling((int) $server['id'], $requestedAt);

        self::announce($server, 'server_reinstalled', 'Reinstalled server ' . $server['name'] . ' from the command line');
        Events::emit(ServerEvent::onServerReinstalled(), ['user_uuid' => null, 'server_uuid' => $server['uuid']]);
        WebhookDispatcher::dispatch('server.reinstalled', static fn (): array => [
            'server' => WebhookPayloads::server(Server::getServerById((int) $server['id']) ?? $server),
            'actor' => null,
        ]);
    }

    /** @param array<string, mixed> $server */
    public static function sendCommand(array $server, string $command): void
    {
        if (trim($command) === '') {
            throw new CliException('Missing <command>');
        }
        self::daemon($server, static fn (ServerService $wings, string $uuid): WingsResponse => $wings->sendCommand($uuid, $command));
    }

    /**
     * Live state, asked from the node.
     *
     * @param array<string, mixed> $server
     *
     * @return array<string, mixed>
     */
    public static function status(array $server): array
    {
        $data = self::daemon($server, static fn (ServerService $wings, string $uuid): WingsResponse => $wings->getServer($uuid), 10)->getData();
        $data = is_array($data) ? $data : [];
        $usage = is_array($data['utilization'] ?? null) ? $data['utilization'] : [];

        return [
            'name' => $server['name'],
            'node' => Node::getNodeById((int) $server['node_id'])['name'] ?? null,
            'state' => $data['state'] ?? $usage['state'] ?? 'unknown',
            'suspended' => (int) $server['suspended'] === 1,
            'cpu_percent' => round((float) ($usage['cpu_absolute'] ?? 0), 1),
            'memory' => Output::bytes((float) ($usage['memory_bytes'] ?? 0)),
            'disk' => Output::bytes((float) ($usage['disk_bytes'] ?? 0)),
            'uptime_seconds' => intdiv((int) ($usage['uptime'] ?? 0), 1000),
        ];
    }

    /**
     * @param array<string, mixed> $server
     *
     * @return list<string> the latest console lines
     */
    public static function logs(array $server, int $lines): array
    {
        $data = self::daemon($server, static fn (ServerService $wings, string $uuid): WingsResponse => $wings->getServerLogs($uuid, $lines))->getData();
        $log = is_array($data) ? ($data['data'] ?? []) : $data;

        return array_values(array_map(strval(...), is_array($log) ? $log : explode("\n", (string) $log)));
    }

    /**
     * Call the daemon of the server's node.
     *
     * @param array<string, mixed> $server
     * @param \Closure(ServerService, string): WingsResponse $call
     */
    private static function daemon(array $server, \Closure $call, int $timeout = 30): WingsResponse
    {
        $node = Node::getNodeById((int) $server['node_id']) ?? throw new CliException('Node not found');
        try {
            $response = $call(Wings::fromNode($node, $timeout)->getServer(), (string) $server['uuid']);
        } catch (\Exception $e) {
            throw new CliException('The node did not accept the request: ' . $e->getMessage(), 0, $e);
        }
        if (!$response->isSuccessful()) {
            throw new CliException('The node did not accept the request: ' . $response->getError());
        }

        return $response;
    }

    /**
     * @param array<string, mixed> $server
     *
     * @return array<string, mixed>
     */
    private static function describe(array $server, ?string $owner, ?string $node): array
    {
        return [
            'id' => (int) $server['id'],
            'uuid' => $server['uuid'],
            'uuid_short' => $server['uuidShort'],
            'name' => $server['name'],
            'owner' => $owner ?? ((int) ($server['is_system'] ?? 0) === 1 ? 'System' : null),
            'node' => $node,
            'status' => $server['status'],
            'suspended' => (int) $server['suspended'] === 1,
            'suspension_reason' => $server['suspension_reason'] ?? null,
            'memory_mb' => (int) $server['memory'],
            'disk_mb' => (int) $server['disk'],
            'cpu_percent' => (int) $server['cpu'],
            'image' => $server['image'],
            'created_at' => $server['created_at'],
        ];
    }

    /** @param array<string, mixed> $server */
    private static function announce(array $server, string $name, string $context): void
    {
        $owner = User::getUserById($server['owner_id'] === null ? null : (int) $server['owner_id']);
        if ($owner !== null) {
            Activity::createActivity([
                'user_uuid' => $owner['uuid'],
                'name' => $name,
                'context' => $context,
                'ip_address' => '127.0.0.1',
            ]);
        }
        App::getInstance(true)->getLogger()->info('CLI: ' . $context . ' (' . $server['uuid'] . ')');
    }

    /**
     * @param class-string $template
     * @param array<string, mixed> $server
     * @param array<string, string> $extra
     */
    private static function mail(string $template, array $server, string $subject, array $extra): void
    {
        $user = User::getUserById($server['owner_id'] === null ? null : (int) $server['owner_id']);
        if ($user === null) {
            return;
        }
        try {
            $config = App::getInstance(true)->getConfig();
            $appName = (string) $config->getSetting(ConfigInterface::APP_NAME, 'FeatherPanel');
            $appUrl = (string) $config->getSetting(ConfigInterface::APP_URL, 'https://featherpanel.mythical.systems');
            $template::send([
                'email' => $user['email'],
                'subject' => sprintf($subject, $appName),
                'app_name' => $appName,
                'app_url' => $appUrl,
                'first_name' => $user['first_name'],
                'last_name' => $user['last_name'],
                'username' => $user['username'],
                'app_support_url' => $config->getSetting(ConfigInterface::APP_SUPPORT_URL, 'https://discord.mythical.systems'),
                'uuid' => $user['uuid'],
                'enabled' => $config->getSetting(ConfigInterface::SMTP_ENABLED, 'false'),
                'server_name' => $server['name'],
                'server_url' => MailTemplateSupport::serverUrl($appUrl, (string) ($server['uuidShort'] ?? '')),
                'panel_url' => MailTemplateSupport::joinUrl($appUrl, 'dashboard'),
            ] + $extra);
        } catch (\Throwable $e) {
            App::getInstance(true)->getLogger()->error('CLI: server e-mail could not be queued: ' . $e->getMessage());
        }
    }
}
