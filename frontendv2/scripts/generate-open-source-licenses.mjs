#!/usr/bin/env node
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

/**
 * Builds the third-party license notices the panel interface has to carry.
 *
 *   pnpm licenses:generate
 *
 * The interface's JavaScript is sent to every visitor's browser, so it is distributed, and most
 * licenses of the code bundled in it (MIT, BSD, ISC, Apache...) require their copyright and license
 * text to go with every copy. This lists the frontend's production dependencies whose license asks
 * for that, with the full license text read from each package.
 *
 * Not listed: licenses that ask for no notice (Unlicense, 0BSD, CC0...), and the PHP backend, Rust
 * runner and MCP server, which never reach the visitor: their notices ship with their own releases.
 *
 * Writes public/open-source.json (list), public/open-source-texts.json (license texts, loaded on
 * demand) and public/third-party-notices.txt (everything as one plain file).
 */

import { execFileSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import { existsSync, readFileSync, readdirSync, writeFileSync } from 'node:fs';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const frontendDir = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const publicDir = join(frontendDir, 'public');

/** SPDX ids whose terms do not require keeping a notice. */
const NO_NOTICE = new Set(['Unlicense', '0BSD', 'CC0-1.0', 'MIT-0', 'WTFPL']);

const LICENSE_URLS = {
    'Apache-2.0': 'https://www.apache.org/licenses/LICENSE-2.0.txt',
    'LGPL-3.0-or-later': 'https://www.gnu.org/licenses/lgpl-3.0.txt',
    'MPL-2.0': 'https://www.mozilla.org/MPL/2.0/',
};

const MIT_TEXT = `Permission is hereby granted, free of charge, to any person obtaining a copy
of this software and associated documentation files (the "Software"), to deal
in the Software without restriction, including without limitation the rights
to use, copy, modify, merge, publish, distribute, sublicense, and/or sell
copies of the Software, and to permit persons to whom the Software is
furnished to do so, subject to the following conditions:

The above copyright notice and this permission notice shall be included in all
copies or substantial portions of the Software.

THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR
IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY,
FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE
AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER
LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING FROM,
OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN THE
SOFTWARE.`;

/** False when the license lets the recipient keep no notice at all. */
function needsNotice(license) {
    const ids = license
        .replace(/[()]/g, ' ')
        .split(/\s+(?:OR|AND)\s+|\s+/)
        .filter(Boolean);
    // "MIT OR Unlicense": the recipient may pick the no-notice option, so nothing is owed.
    if (/\bOR\b/.test(license) && !/\bAND\b/.test(license)) return !ids.some((id) => NO_NOTICE.has(id));
    return !ids.every((id) => NO_NOTICE.has(id));
}

function cleanUrl(url) {
    if (!url || typeof url !== 'string') return null;
    let u = url
        .trim()
        .replace(/^git\+/, '')
        .replace(/^git:\/\//, 'https://');
    u = u.replace(/^git@([^:]+):/, 'https://$1/').replace(/\.git(#.*)?$/, '');
    return /^https?:\/\//.test(u) ? u : null;
}

function readFiles(dir, prefixes) {
    let names = [];
    try {
        names = readdirSync(dir)
            .filter((f) => prefixes.some((p) => f.toUpperCase().startsWith(p)))
            .sort();
    } catch {
        return [];
    }
    return names.map((f) => readFileSync(join(dir, f), 'utf8').trim()).filter(Boolean);
}

function authorOf(manifest) {
    const a = manifest.author;
    if (typeof a === 'string') return a.replace(/\s*[<(].*$/, '').trim() || null;
    return a?.name ?? null;
}

/** The license text a package ships, or the standard text when it ships none. */
function licenseText(dir, license) {
    const own = readFiles(dir, ['LICENSE', 'LICENCE', 'COPYING']);
    // Apache-2.0 section 4(d): a NOTICE file has to travel with the code too.
    const notices = readFiles(dir, ['NOTICE']);
    if (own.length) return [...own, ...notices].join('\n\n');
    const manifestPath = join(dir, 'package.json');
    const manifest = existsSync(manifestPath) ? JSON.parse(readFileSync(manifestPath, 'utf8')) : {};
    if (license === 'MIT') {
        const author = authorOf(manifest);
        return `Copyright (c) ${author ?? 'the package authors'}\n\n${MIT_TEXT}\n\n(No license file ships with this package; standard MIT text, author from its package.json.)`;
    }
    const url = LICENSE_URLS[license];
    return `Licensed under ${license}.${url ? ` Full text: ${url}` : ''}\n\n(No license file ships with this package.)`;
}

const byLicense = JSON.parse(
    execFileSync('pnpm', ['licenses', 'list', '--prod', '--json'], {
        cwd: frontendDir,
        encoding: 'utf8',
        maxBuffer: 256 * 1024 * 1024,
        stdio: ['ignore', 'pipe', 'pipe'],
    }),
);

const texts = [];
const textIndex = new Map();
const packages = [];
let skipped = 0;

for (const [license, entries] of Object.entries(byLicense)) {
    for (const entry of entries) {
        if (!needsNotice(license)) {
            skipped += entry.versions.length;
            continue;
        }
        entry.versions.forEach((version, i) => {
            const text = licenseText(entry.paths[i] ?? entry.paths[0], license);
            const key = createHash('sha1').update(text).digest('hex');
            if (!textIndex.has(key)) {
                textIndex.set(key, texts.length);
                texts.push(text);
            }
            packages.push({
                name: entry.name,
                version,
                license,
                url: cleanUrl(entry.homepage) ?? `https://www.npmjs.com/package/${entry.name}`,
                text: textIndex.get(key),
            });
        });
    }
}

packages.sort((a, b) => a.name.localeCompare(b.name) || a.version.localeCompare(b.version));
const generatedAt = new Date().toISOString().slice(0, 10);

writeFileSync(join(publicDir, 'open-source.json'), JSON.stringify({ generatedAt, packages }) + '\n');
writeFileSync(join(publicDir, 'open-source-texts.json'), JSON.stringify(texts) + '\n');

const rule = '-'.repeat(78);
const notices = [
    'Third-party notices for the FeatherPanel web interface',
    `Generated ${generatedAt}. FeatherPanel itself is licensed under AGPL-3.0-or-later.`,
    '',
    ...packages.flatMap((pkg) => [
        rule,
        `${pkg.name} ${pkg.version} (${pkg.license})`,
        pkg.url,
        '',
        texts[pkg.text],
        '',
    ]),
].join('\n');
writeFileSync(join(publicDir, 'third-party-notices.txt'), notices);

console.log(
    `${packages.length} packages need a notice (${texts.length} distinct license texts); ${skipped} need none.`,
);
