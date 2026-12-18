/*
This file is part of FeatherPanel.

Copyright (C) 2025 MythicalSystems Studios
Copyright (C) 2025 FeatherPanel Contributors
Copyright (C) 2025 Cassian Gherman (aka NaysKutzu)

This program is free software: you can redistribute it and/or modify
it under the terms of the GNU Affero General Public License as published
by the Free Software Foundation, either version 3 of the License, or
(at your option) any later version.

See the LICENSE file or <https://www.gnu.org/licenses/>.
*/

import type { NextConfig } from 'next';
import path from 'path';
import type { Configuration as WebpackConfiguration } from 'webpack';

const nextConfig: NextConfig = {
    reactCompiler: true,

    turbopack: {
        root: path.resolve(__dirname),
    },

    experimental: {
        // Prefer webpack for next/dev + next/build (see package.json --webpack flags).
        // Turbopack in Next 16.3 fails next/font/google when many families load at once.
        turbopackFileSystemCacheForDev: false,
        ...(process.env.NODE_ENV === 'development'
            ? { serverComponentsHmrCache: false, staleTimes: { dynamic: 0, static: 30 } }
            : {}),
        // TypeScript 7 has no programmatic compiler API; Next must shell out to `tsc`.
        useTypeScriptCli: true,
    },

    webpack: (config: WebpackConfiguration, { dev }) => {
        // Keep a single physical CodeMirror copy if webpack resolves nested deps differently.
        config.resolve = config.resolve ?? {};
        config.resolve.alias = {
            ...(typeof config.resolve.alias === 'object' && !Array.isArray(config.resolve.alias)
                ? config.resolve.alias
                : {}),
            '@codemirror/state': path.resolve(__dirname, 'node_modules/@codemirror/state'),
            '@codemirror/view': path.resolve(__dirname, 'node_modules/@codemirror/view'),
            '@codemirror/language': path.resolve(__dirname, 'node_modules/@codemirror/language'),
        };

        if (dev) {
            // Keep dev compilation single-threaded to avoid spawning many hungry workers.
            config.parallelism = 1;
            config.cache = false;
        }
        return config;
    },

    // Enable standalone output for optimized Docker builds
    output: 'standalone',

    allowedDevOrigins: ['testingpanel.mythical.systems'],

    // Prevent caching of HTML so users always get fresh chunk references after deploys
    async headers() {
        // Baseline response headers for panel pages. No script-src: plugins, custom JS and captcha
        // providers load scripts from other hosts. The status page sets its own frame-ancestors (src/proxy.ts).
        const pageHeaders = [
            {
                key: 'Content-Security-Policy',
                value: "frame-ancestors 'self'; object-src 'none'; base-uri 'self'",
            },
            { key: 'X-Content-Type-Options', value: 'nosniff' },
            { key: 'Referrer-Policy', value: 'strict-origin-when-cross-origin' },
        ];
        const pageSource =
            '/((?!_next/static)(?!_next/image)(?!api)(?!mcp)(?!attachments)(?!addons)(?!components)(?!pma)(?!status$)(?!status/).*)';

        if (process.env.NODE_ENV === 'development') {
            return [
                {
                    source: '/:path*',
                    headers: [{ key: 'Cache-Control', value: 'no-store, no-cache, max-age=0, must-revalidate' }],
                },
                { source: pageSource, headers: pageHeaders },
            ];
        }
        return [
            {
                // Skip API/MCP/static assets
                source: '/((?!_next/static)(?!_next/image)(?!api)(?!mcp)(?!attachments)(?!addons)(?!components)(?!pma).*)',
                headers: [
                    {
                        key: 'Cache-Control',
                        value: 'no-store, must-revalidate',
                    },
                ],
            },
            { source: pageSource, headers: pageHeaders },
        ];
    },

    images: {
        unoptimized: process.env.FEATHERPANEL_UNOPTIMIZED_IMAGES === '1',
        remotePatterns: [
            {
                protocol: 'https',
                hostname: '**',
            },
            {
                protocol: 'http',
                hostname: '**',
            },
        ],
    },

    // Proxy API + MCP like production Caddy (api → PHP, /mcp → MCP service)
    async rewrites() {
        const mcpOrigin = process.env.MCP_DEV_URL?.replace(/\/+$/, '') || 'http://127.0.0.1:3001';

        // Prefer nginx/Caddy in front for /vnc-proxy (WebSocket upgrades).
        // Rewrite helps plain HTTP probes; WS should hit async-runner :9100 via the edge proxy.
        const vncProxyOrigin = process.env.VNC_PROXY_DEV_URL?.replace(/\/+$/, '') || 'http://127.0.0.1:9100';

        return [
            {
                source: '/vnc-proxy/:path*',
                destination: `${vncProxyOrigin}/vnc-proxy/:path*`,
            },
            {
                source: '/api/:path*',
                destination: 'http://localhost:8721/api/:path*',
            },
            {
                source: '/attachments/:path*',
                destination: 'http://localhost:8721/attachments/:path*',
            },
            {
                source: '/addons/:path*',
                destination: 'http://localhost:8721/addons/:path*',
            },
            {
                source: '/components/:path*',
                destination: 'http://localhost:8721/components/:path*',
            },
            {
                source: '/pma/:path*',
                destination: 'http://localhost:8721/pma/:path*',
            },
            {
                source: '/mcp',
                destination: `${mcpOrigin}/mcp`,
            },
            {
                source: '/mcp/:path*',
                destination: `${mcpOrigin}/mcp/:path*`,
            },
            {
                source: '/.well-known/oauth-protected-resource',
                destination: `${mcpOrigin}/.well-known/oauth-protected-resource`,
            },
            {
                source: '/.well-known/oauth-protected-resource/:path*',
                destination: `${mcpOrigin}/.well-known/oauth-protected-resource/:path*`,
            },
            {
                source: '/.well-known/oauth-authorization-server',
                destination: `${mcpOrigin}/.well-known/oauth-authorization-server`,
            },
            {
                source: '/authorize',
                destination: `${mcpOrigin}/authorize`,
            },
            {
                source: '/token',
                destination: `${mcpOrigin}/token`,
            },
            {
                source: '/register',
                destination: `${mcpOrigin}/register`,
            },
            {
                source: '/revoke',
                destination: `${mcpOrigin}/revoke`,
            },
            {
                source: '/oauth/:path*',
                destination: `${mcpOrigin}/oauth/:path*`,
            },
        ];
    },
};

export default nextConfig;
