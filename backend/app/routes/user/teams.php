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

use App\App;
use RateLimit\Rate;
use App\Chat\TeamResource;
use Symfony\Component\HttpFoundation\Request;
use App\Controllers\User\Teams\TeamController;
use Symfony\Component\Routing\RouteCollection;

return function (RouteCollection $routes): void {
    App::getInstance(true)->registerAuthRoute(
        $routes,
        'user-teams',
        '/api/user/teams',
        function (Request $request) {
            return (new TeamController())->index($request);
        },
        ['GET'],
        Rate::perMinute(60), // Default: Admin can override in ratelimit.json
        'user-teams'
    );

    App::getInstance(true)->registerAuthRoute(
        $routes,
        'user-teams-invites',
        '/api/user/teams/invites',
        function (Request $request) {
            return (new TeamController())->invites($request);
        },
        ['GET'],
        Rate::perMinute(60), // Default: Admin can override in ratelimit.json
        'user-teams'
    );

    App::getInstance(true)->registerAuthRoute(
        $routes,
        'user-teams-create',
        '/api/user/teams',
        function (Request $request) {
            return (new TeamController())->store($request);
        },
        ['POST'],
        Rate::perMinute(20), // Default: Admin can override in ratelimit.json
        'user-teams-write'
    );

    App::getInstance(true)->registerAuthRoute(
        $routes,
        'user-team-show',
        '/api/user/teams/{uuid}',
        function (Request $request, array $args) {
            $uuid = (string) ($args['uuid'] ?? '');

            return (new TeamController())->show($request, $uuid);
        },
        ['GET'],
        Rate::perMinute(60), // Default: Admin can override in ratelimit.json
        'user-teams'
    );

    App::getInstance(true)->registerAuthRoute(
        $routes,
        'user-team-update',
        '/api/user/teams/{uuid}',
        function (Request $request, array $args) {
            $uuid = (string) ($args['uuid'] ?? '');

            return (new TeamController())->update($request, $uuid);
        },
        ['PATCH'],
        Rate::perMinute(20), // Default: Admin can override in ratelimit.json
        'user-teams-write'
    );

    App::getInstance(true)->registerAuthRoute(
        $routes,
        'user-team-delete',
        '/api/user/teams/{uuid}',
        function (Request $request, array $args) {
            $uuid = (string) ($args['uuid'] ?? '');

            return (new TeamController())->destroy($request, $uuid);
        },
        ['DELETE'],
        Rate::perMinute(20), // Default: Admin can override in ratelimit.json
        'user-teams-write'
    );

    App::getInstance(true)->registerAuthRoute(
        $routes,
        'user-team-transfer',
        '/api/user/teams/{uuid}/transfer',
        function (Request $request, array $args) {
            $uuid = (string) ($args['uuid'] ?? '');

            return (new TeamController())->transfer($request, $uuid);
        },
        ['POST'],
        Rate::perMinute(20), // Default: Admin can override in ratelimit.json
        'user-teams-write'
    );

    App::getInstance(true)->registerAuthRoute(
        $routes,
        'user-team-leave',
        '/api/user/teams/{uuid}/leave',
        function (Request $request, array $args) {
            $uuid = (string) ($args['uuid'] ?? '');

            return (new TeamController())->leave($request, $uuid);
        },
        ['POST'],
        Rate::perMinute(20), // Default: Admin can override in ratelimit.json
        'user-teams-write'
    );

    App::getInstance(true)->registerAuthRoute(
        $routes,
        'user-team-invite-accept',
        '/api/user/teams/{uuid}/accept',
        function (Request $request, array $args) {
            $uuid = (string) ($args['uuid'] ?? '');

            return (new TeamController())->respondInvite($request, $uuid, true);
        },
        ['POST'],
        Rate::perMinute(20), // Default: Admin can override in ratelimit.json
        'user-teams-write'
    );

    App::getInstance(true)->registerAuthRoute(
        $routes,
        'user-team-invite-decline',
        '/api/user/teams/{uuid}/decline',
        function (Request $request, array $args) {
            $uuid = (string) ($args['uuid'] ?? '');

            return (new TeamController())->respondInvite($request, $uuid, false);
        },
        ['POST'],
        Rate::perMinute(20), // Default: Admin can override in ratelimit.json
        'user-teams-write'
    );

    App::getInstance(true)->registerAuthRoute(
        $routes,
        'user-team-members-invite',
        '/api/user/teams/{uuid}/members',
        function (Request $request, array $args) {
            $uuid = (string) ($args['uuid'] ?? '');

            return (new TeamController())->inviteMember($request, $uuid);
        },
        ['POST'],
        Rate::perMinute(20), // Default: Admin can override in ratelimit.json
        'user-teams-write'
    );

    App::getInstance(true)->registerAuthRoute(
        $routes,
        'user-team-member-update',
        '/api/user/teams/{uuid}/members/{memberId}',
        function (Request $request, array $args) {
            $uuid = (string) ($args['uuid'] ?? '');
            $memberId = (int) ($args['memberId'] ?? 0);

            return (new TeamController())->updateMember($request, $uuid, $memberId);
        },
        ['PATCH'],
        Rate::perMinute(20), // Default: Admin can override in ratelimit.json
        'user-teams-write'
    );

    App::getInstance(true)->registerAuthRoute(
        $routes,
        'user-team-member-delete',
        '/api/user/teams/{uuid}/members/{memberId}',
        function (Request $request, array $args) {
            $uuid = (string) ($args['uuid'] ?? '');
            $memberId = (int) ($args['memberId'] ?? 0);

            return (new TeamController())->removeMember($request, $uuid, $memberId);
        },
        ['DELETE'],
        Rate::perMinute(20), // Default: Admin can override in ratelimit.json
        'user-teams-write'
    );

    App::getInstance(true)->registerAuthRoute(
        $routes,
        'user-team-member-invite-resend',
        '/api/user/teams/{uuid}/members/{memberId}/resend',
        function (Request $request, array $args) {
            $uuid = (string) ($args['uuid'] ?? '');
            $memberId = (int) ($args['memberId'] ?? 0);

            return (new TeamController())->resendInvite($request, $uuid, $memberId);
        },
        ['POST'],
        Rate::perMinute(20), // Default: Admin can override in ratelimit.json
        'user-teams-write'
    );

    App::getInstance(true)->registerAuthRoute(
        $routes,
        'user-team-roles',
        '/api/user/teams/{uuid}/roles',
        function (Request $request, array $args) {
            $uuid = (string) ($args['uuid'] ?? '');

            return (new TeamController())->roles($request, $uuid);
        },
        ['GET'],
        Rate::perMinute(60), // Default: Admin can override in ratelimit.json
        'user-teams'
    );

    App::getInstance(true)->registerAuthRoute(
        $routes,
        'user-team-roles-create',
        '/api/user/teams/{uuid}/roles',
        function (Request $request, array $args) {
            $uuid = (string) ($args['uuid'] ?? '');

            return (new TeamController())->createRole($request, $uuid);
        },
        ['POST'],
        Rate::perMinute(20), // Default: Admin can override in ratelimit.json
        'user-teams-write'
    );

    App::getInstance(true)->registerAuthRoute(
        $routes,
        'user-team-role-update',
        '/api/user/teams/{uuid}/roles/{roleId}',
        function (Request $request, array $args) {
            $uuid = (string) ($args['uuid'] ?? '');
            $roleId = (int) ($args['roleId'] ?? 0);

            return (new TeamController())->updateRole($request, $uuid, $roleId);
        },
        ['PATCH'],
        Rate::perMinute(20), // Default: Admin can override in ratelimit.json
        'user-teams-write'
    );

    App::getInstance(true)->registerAuthRoute(
        $routes,
        'user-team-role-delete',
        '/api/user/teams/{uuid}/roles/{roleId}',
        function (Request $request, array $args) {
            $uuid = (string) ($args['uuid'] ?? '');
            $roleId = (int) ($args['roleId'] ?? 0);

            return (new TeamController())->deleteRole($request, $uuid, $roleId);
        },
        ['DELETE'],
        Rate::perMinute(20), // Default: Admin can override in ratelimit.json
        'user-teams-write'
    );

    App::getInstance(true)->registerAuthRoute(
        $routes,
        'user-team-servers',
        '/api/user/teams/{uuid}/servers',
        function (Request $request, array $args) {
            $uuid = (string) ($args['uuid'] ?? '');

            return (new TeamController())->servers($request, $uuid);
        },
        ['GET'],
        Rate::perMinute(60), // Default: Admin can override in ratelimit.json
        'user-teams'
    );

    App::getInstance(true)->registerAuthRoute(
        $routes,
        'user-team-servers-available',
        '/api/user/teams/{uuid}/servers/available',
        function (Request $request, array $args) {
            $uuid = (string) ($args['uuid'] ?? '');

            return (new TeamController())->availableServers($request, $uuid);
        },
        ['GET'],
        Rate::perMinute(60), // Default: Admin can override in ratelimit.json
        'user-teams'
    );

    App::getInstance(true)->registerAuthRoute(
        $routes,
        'user-team-servers-attach',
        '/api/user/teams/{uuid}/servers',
        function (Request $request, array $args) {
            $uuid = (string) ($args['uuid'] ?? '');

            return (new TeamController())->attachServer($request, $uuid);
        },
        ['POST'],
        Rate::perMinute(20), // Default: Admin can override in ratelimit.json
        'user-teams-write'
    );

    App::getInstance(true)->registerAuthRoute(
        $routes,
        'user-team-server-detach',
        '/api/user/teams/{uuid}/servers/{server}',
        function (Request $request, array $args) {
            $uuid = (string) ($args['uuid'] ?? '');
            $server = (string) ($args['server'] ?? '');

            return (new TeamController())->detachServer($request, $uuid, $server);
        },
        ['DELETE'],
        Rate::perMinute(20), // Default: Admin can override in ratelimit.json
        'user-teams-write'
    );

    App::getInstance(true)->registerAuthRoute(
        $routes,
        'user-team-vds-attach',
        '/api/user/teams/{uuid}/vds',
        function (Request $request, array $args) {
            $uuid = (string) ($args['uuid'] ?? '');

            return (new TeamController())->attachResources($request, $uuid, TeamResource::VDS);
        },
        ['POST'],
        Rate::perMinute(20), // Default: Admin can override in ratelimit.json
        'user-teams-write'
    );

    App::getInstance(true)->registerAuthRoute(
        $routes,
        'user-team-vds-detach',
        '/api/user/teams/{uuid}/vds/{id}',
        function (Request $request, array $args) {
            $uuid = (string) ($args['uuid'] ?? '');
            $ref = (string) ($args['id'] ?? '');

            return (new TeamController())->detachResource($request, $uuid, TeamResource::VDS, $ref);
        },
        ['DELETE'],
        Rate::perMinute(20), // Default: Admin can override in ratelimit.json
        'user-teams-write'
    );

    App::getInstance(true)->registerAuthRoute(
        $routes,
        'user-team-webspaces-attach',
        '/api/user/teams/{uuid}/webspaces',
        function (Request $request, array $args) {
            $uuid = (string) ($args['uuid'] ?? '');

            return (new TeamController())->attachResources($request, $uuid, TeamResource::WEBSPACE);
        },
        ['POST'],
        Rate::perMinute(20), // Default: Admin can override in ratelimit.json
        'user-teams-write'
    );

    App::getInstance(true)->registerAuthRoute(
        $routes,
        'user-team-webspaces-detach',
        '/api/user/teams/{uuid}/webspaces/{webspace}',
        function (Request $request, array $args) {
            $uuid = (string) ($args['uuid'] ?? '');
            $ref = (string) ($args['webspace'] ?? '');

            return (new TeamController())->detachResource($request, $uuid, TeamResource::WEBSPACE, $ref);
        },
        ['DELETE'],
        Rate::perMinute(20), // Default: Admin can override in ratelimit.json
        'user-teams-write'
    );

    App::getInstance(true)->registerAuthRoute(
        $routes,
        'user-team-activity',
        '/api/user/teams/{uuid}/activity',
        function (Request $request, array $args) {
            $uuid = (string) ($args['uuid'] ?? '');

            return (new TeamController())->activity($request, $uuid);
        },
        ['GET'],
        Rate::perMinute(60), // Default: Admin can override in ratelimit.json
        'user-teams'
    );
};
