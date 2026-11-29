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

namespace App\Controllers\System;

use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

class PluginSdkController
{
    public const JS_FILENAME = 'featherpanel-plugin.js';
    public const DTS_FILENAME = 'featherpanel-plugin.d.ts';

    #[OA\Get(
        path: '/components/_sdk/featherpanel-plugin.js',
        summary: 'FeatherPanel plugin client SDK',
        description: 'JavaScript client used by plugin iframes for theme sync, auto-resize, toast, navigation, context and confirm dialogs.',
        tags: ['System'],
        responses: [
            new OA\Response(response: 200, description: 'JavaScript SDK'),
            new OA\Response(response: 404, description: 'SDK file missing'),
        ]
    )]
    public function javascript(Request $request): Response
    {
        return $this->fileResponse($request, self::JS_FILENAME, 'application/javascript; charset=utf-8');
    }

    #[OA\Get(
        path: '/components/_sdk/featherpanel-plugin.d.ts',
        summary: 'FeatherPanel plugin client SDK typings',
        tags: ['System'],
        responses: [
            new OA\Response(response: 200, description: 'TypeScript declarations'),
            new OA\Response(response: 404, description: 'SDK typings missing'),
        ]
    )]
    public function typings(Request $request): Response
    {
        return $this->fileResponse($request, self::DTS_FILENAME, 'text/plain; charset=utf-8');
    }

    private function fileResponse(Request $request, string $filename, string $contentType): Response
    {
        $path = dirname(__DIR__, 2) . '/Plugins/Sdk/' . $filename;
        if (!is_file($path) || !is_readable($path)) {
            return new Response('SDK file not found', 404, ['Content-Type' => 'text/plain; charset=utf-8']);
        }

        $body = (string) file_get_contents($path);
        $etag = '"' . sha1($body) . '"';
        $response = new Response($body, 200, [
            'Content-Type' => $contentType,
            'Cache-Control' => 'public, max-age=3600',
            'ETag' => $etag,
            'X-Content-Type-Options' => 'nosniff',
        ]);
        $response->setEtag(trim($etag, '"'));
        $response->isNotModified($request);

        return $response;
    }
}
