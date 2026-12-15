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

// Runs before `pnpm dev`: stops Next.js and MCP dev servers left over from an earlier run of this checkout
// (a closed terminal, a crashed run-p) so the new ones can bind their ports. A port held by anything that
// does not belong to this checkout is reported and left alone.

import { execFileSync } from 'child_process';
import fs from 'fs';
import path from 'path';
import { fileURLToPath } from 'url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const REPO_ROOT = path.resolve(__dirname, '../..');
const PORTS = [Number(process.env.MCP_PORT || 3001), 3002];
// Ancestors of a stale server that are part of the dev launch and go down with it. Shells, editors and any
// other node process never match, so walking up stops there.
const LAUNCHER = /\b(tsx|pnpm|pnpm-native|run-p|npm-run-all)\b|\bnext(-server|\s+dev)\b/;

if (process.platform === 'win32') process.exit(0);

function run(cmd, args) {
    try {
        return execFileSync(cmd, args, { encoding: 'utf8', stdio: ['ignore', 'pipe', 'ignore'] });
    } catch (error) {
        return typeof error.stdout === 'string' ? error.stdout : '';
    }
}

function listeners(port) {
    const fromLsof = run('lsof', ['-nP', `-iTCP:${port}`, '-sTCP:LISTEN', '-t']);
    const pids = fromLsof.split(/\s+/).filter(Boolean).map(Number);
    if (pids.length > 0) return pids;
    const fromSs = run('ss', ['-ltnpH', `sport = :${port}`]);
    return [...fromSs.matchAll(/pid=(\d+)/g)].map((match) => Number(match[1]));
}

function processTable() {
    const table = new Map();
    for (const line of run('ps', ['-axo', 'pid=,ppid=,args=']).split('\n')) {
        const match = line.match(/^\s*(\d+)\s+(\d+)\s+(.*)$/);
        if (match) table.set(Number(match[1]), { ppid: Number(match[2]), args: match[3] });
    }
    return table;
}

function cwdOf(pid) {
    try {
        return fs.readlinkSync(`/proc/${pid}/cwd`);
    } catch {
        const line = run('lsof', ['-a', '-p', String(pid), '-d', 'cwd', '-Fn'])
            .split('\n')
            .find((entry) => entry.startsWith('n'));
        return line ? line.slice(1) : null;
    }
}

function inRepo(pid) {
    const cwd = cwdOf(pid);
    return cwd !== null && (cwd === REPO_ROOT || cwd.startsWith(REPO_ROOT + path.sep));
}

function isAlive(pid) {
    try {
        process.kill(pid, 0);
        return true;
    } catch {
        return false;
    }
}

const table = processTable();

// Never touch the `pnpm dev` that is starting right now.
const protectedPids = new Set();
for (let pid = process.pid; pid > 1 && !protectedPids.has(pid); pid = table.get(pid)?.ppid ?? 0) {
    protectedPids.add(pid);
}

const toKill = new Set();
for (const port of PORTS) {
    for (const pid of listeners(port)) {
        if (protectedPids.has(pid)) continue;
        if (!inRepo(pid)) {
            console.warn(
                `[dev] Port ${port} is in use by PID ${pid}, which is not part of this checkout. Leaving it running.`,
            );
            continue;
        }
        // Climb to the launcher (tsx watch, pnpm, run-p) so a watcher can't restart the server.
        let top = pid;
        for (;;) {
            const parent = table.get(top)?.ppid ?? 0;
            const entry = table.get(parent);
            if (parent <= 1 || !entry || protectedPids.has(parent)) break;
            if (!LAUNCHER.test(entry.args) || !inRepo(parent)) break;
            top = parent;
        }
        console.log(`[dev] Port ${port} is held by an old dev server (PID ${pid}). Stopping it.`);
        const queue = [top];
        while (queue.length > 0) {
            const current = queue.pop();
            if (toKill.has(current) || protectedPids.has(current)) continue;
            toKill.add(current);
            for (const [child, entry] of table) if (entry.ppid === current) queue.push(child);
        }
    }
}

if (toKill.size > 0) {
    for (const pid of toKill) {
        try {
            process.kill(pid, 'SIGTERM');
        } catch {
            // Already gone.
        }
    }
    const deadline = Date.now() + 5000;
    while ([...toKill].some(isAlive) && Date.now() < deadline) {
        Atomics.wait(new Int32Array(new SharedArrayBuffer(4)), 0, 0, 100);
    }
    for (const pid of toKill) {
        if (!isAlive(pid)) continue;
        try {
            process.kill(pid, 'SIGKILL');
        } catch {
            // Already gone.
        }
    }
}
