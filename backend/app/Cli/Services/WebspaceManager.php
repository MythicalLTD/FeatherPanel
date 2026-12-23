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
use App\Chat\WebNode;
use App\Chat\Activity;
use App\Chat\WebSpace;
use App\Cli\Support\CliException;
use App\Helpers\FeatherQuilldClient;
use App\Helpers\WebSpacePluginEvents;
use App\Services\Webhooks\WebhookPayloads;
use App\Plugins\Events\Events\WebSpaceEvent;
use App\Services\Webhooks\WebhookDispatcher;

/**
 * Webspace moderation, power actions and logs from the command line.
 */
class WebspaceManager
{
    public const POWER_ACTIONS = ['start', 'stop', 'restart', 'kill'];

    /** @return array<string, mixed> */
    public static function find(string $identifier): array
    {
        $identifier = trim($identifier);
        // A short uuid can be all digits, so an exact match on it wins over the id.
        $space = WebSpace::getByUuidShort($identifier) ?? WebSpace::getByUuid($identifier);
        if ($space === null && ctype_digit($identifier)) {
            $space = WebSpace::getById((int) $identifier);
        }

        return $space ?? throw new CliException("No webspace found for \"$identifier\" (use an id, uuid or short uuid)");
    }

    /**
     * @return array{rows: list<array<string, mixed>>, total: int}
     */
    public static function search(int $page, int $limit, string $search, ?int $ownerId = null, ?int $nodeId = null): array
    {
        return [
            'rows' => array_map(self::describe(...), WebSpace::listAll($page, $limit, $search, $nodeId, $ownerId)),
            'total' => WebSpace::countAll($search, $nodeId, $ownerId),
        ];
    }

    /**
     * @param array<string, mixed> $space
     *
     * @return array<string, mixed>
     */
    public static function describe(array $space): array
    {
        return [
            'id' => (int) $space['id'],
            'uuid' => $space['uuid'],
            'uuid_short' => $space['uuidShort'],
            'name' => $space['name'],
            'owner' => $space['owner_username'] ?? User::getUserById($space['owner_id'] === null ? null : (int) $space['owner_id'])['username'] ?? null,
            'node' => $space['web_node_name'] ?? WebNode::getWebNodeById((int) $space['web_node_id'])['name'] ?? null,
            'status' => $space['status'],
            'state' => $space['state'],
            'domains' => $space['domains'],
            'disk_mb' => (int) $space['disk'],
            'memory_mb' => (int) $space['memory_limit'],
            'created_at' => $space['created_at'],
        ];
    }

    /** @param array<string, mixed> $space */
    public static function power(array $space, string $action): void
    {
        if ($space['status'] === 'suspended' && in_array($action, ['start', 'restart'], true)) {
            throw new CliException('Webspace is suspended');
        }
        $body = self::daemon(FeatherQuilldClient::powerWebSpace(self::node($space), (string) $space['uuid'], $action));
        if (is_array($body) && isset($body['state'])) {
            WebSpace::updateRuntimeState(
                (string) $space['uuid'],
                (string) $body['state'],
                isset($body['backend_port']) ? (int) $body['backend_port'] : null
            );
        }
    }

    /** @param array<string, mixed> $space */
    public static function suspend(array $space): void
    {
        if ($space['status'] !== 'installed') {
            throw new CliException('Only an installed webspace can be suspended, this one is ' . $space['status']);
        }
        $node = self::node($space);
        $uuid = (string) $space['uuid'];
        $stopped = FeatherQuilldClient::powerWebSpace($node, $uuid, 'stop');
        if (!WebSpace::updateStatus($uuid, 'suspended')) {
            throw new CliException('Failed to suspend the webspace, see the panel log');
        }
        $synced = FeatherQuilldClient::syncWebSpace($node, $uuid);
        self::announce($space, 'webspace_suspend', 'webspace.suspended', WebSpaceEvent::onWebSpaceSuspended(), 'Suspended');
        if (!$stopped['ok'] || !$synced['ok']) {
            throw new CliException('The webspace is marked as suspended, but its node could not be updated: ' . ($synced['error'] ?? $stopped['error']));
        }
    }

    /** @param array<string, mixed> $space */
    public static function unsuspend(array $space): void
    {
        if ($space['status'] !== 'suspended') {
            throw new CliException('Webspace is not suspended');
        }
        $uuid = (string) $space['uuid'];
        if (!WebSpace::updateStatus($uuid, 'installed')) {
            throw new CliException('Failed to unsuspend the webspace, see the panel log');
        }
        $synced = FeatherQuilldClient::syncWebSpace(self::node($space), $uuid);
        self::announce($space, 'webspace_unsuspend', 'webspace.unsuspended', WebSpaceEvent::onWebSpaceUnsuspended(), 'Unsuspended');
        if (!$synced['ok']) {
            throw new CliException('The webspace is not suspended in the panel, but its node could not be updated: ' . $synced['error']);
        }
    }

    /**
     * @param array<string, mixed> $space
     *
     * @return list<string>
     */
    public static function logs(array $space, int $lines, bool $install): array
    {
        $node = self::node($space);
        $body = self::daemon($install
            ? FeatherQuilldClient::getWebSpaceInstallLogs($node, (string) $space['uuid'])
            : FeatherQuilldClient::getWebSpaceLogs($node, (string) $space['uuid'], $lines));
        $log = is_array($body) ? ($body['lines'] ?? $body['logs'] ?? $body['content'] ?? $body['data'] ?? []) : $body;

        return array_slice(is_array($log)
            ? array_values(array_map(static fn (mixed $line): string => is_array($line) ? (string) ($line['line'] ?? $line['message'] ?? json_encode($line)) : (string) $line, $log))
            : explode("\n", rtrim((string) $log)), -$lines);
    }

    /**
     * @param array<string, mixed> $space
     *
     * @return array<string, mixed>
     */
    private static function node(array $space): array
    {
        return WebNode::getWebNodeById((int) $space['web_node_id']) ?? throw new CliException('Web node not found');
    }

    /** @param array{ok: bool, status: int, body: mixed, error: ?string} $result */
    private static function daemon(array $result): mixed
    {
        if (!$result['ok']) {
            $detail = is_array($result['body']) && is_string($result['body']['error'] ?? null) ? ': ' . $result['body']['error'] : '';
            throw new CliException('The node did not accept the request: ' . $result['error'] . $detail);
        }

        return $result['body'];
    }

    /** @param array<string, mixed> $space */
    private static function announce(array $space, string $activity, string $webhook, string $event, string $verb): void
    {
        $context = "$verb webspace {$space['name']} from the command line";
        $owner = User::getUserById($space['owner_id'] === null ? null : (int) $space['owner_id']);
        if ($owner !== null) {
            Activity::createActivity([
                'user_uuid' => $owner['uuid'],
                'name' => $activity,
                'context' => $context,
                'ip_address' => '127.0.0.1',
            ]);
        }
        $fresh = WebSpace::getByUuid((string) $space['uuid']) ?? $space;
        Events::emit($event, WebSpacePluginEvents::basePayload(null, $fresh, ['context' => ['source' => 'cli']]));
        WebhookDispatcher::dispatch($webhook, static fn (): array => ['webspace' => WebhookPayloads::webspace($fresh), 'actor' => null]);
        App::getInstance(true)->getLogger()->info('CLI: ' . $context . ' (' . $space['uuid'] . ')');
    }
}
