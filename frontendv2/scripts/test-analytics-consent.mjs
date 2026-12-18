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

import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';
import ts from '@typescript/typescript6';

function compile(path) {
    return ts.transpileModule(readFileSync(new URL(path, import.meta.url), 'utf8'), {
        compilerOptions: { module: ts.ModuleKind.CommonJS, jsx: ts.JsxEmit.ReactJSX },
    }).outputText;
}

function privacyEnvironment({ cookie = '', hostname = 'panel.example.com', nodeEnv = 'production', gpc = false } = {}) {
    const events = [];
    const cookies = [];
    let jar = cookie;
    const document = {
        get cookie() { return jar; },
        set cookie(value) {
            cookies.push(value);
            const [pair] = value.split(';');
            const name = pair.split('=')[0];
            const kept = jar.split(';').map(part => part.trim()).filter(part => part && !part.startsWith(name + '='));
            if (!value.includes('max-age=0')) kept.push(pair);
            jar = kept.join('; ');
        },
    };
    const storage = new Map();
    const localStorage = { getItem: key => storage.get(key) ?? null, setItem: (key, value) => storage.set(key, String(value)), removeItem: key => storage.delete(key) };
    const window = { location: { hostname, protocol: 'https:' }, localStorage, dispatchEvent: event => events.push(event) };
    const navigator = { globalPrivacyControl: gpc };
    const context = { exports: {}, document, window, navigator, Event, process: { env: { NODE_ENV: nodeEnv } } };
    vm.runInNewContext(compile('../src/lib/analytics-cookie.ts'), context);
    return { cookies, events, document, window, localStorage, storage, consent: context.exports, context };
}

test('nothing is tracked until the visitor answers, and the answer is stored', () => {
    const env = privacyEnvironment();
    assert.equal(env.consent.getAnalyticsConsent(), null);
    env.consent.setAnalyticsCookie(true);
    assert.equal(env.consent.getAnalyticsConsent(), true);
    assert.equal(env.consent.getAnalyticsCookie(), true);
    assert.ok(env.cookies[0].startsWith('featherpanel_analytics_consent_v2=granted'));
    assert.ok(env.cookies[0].includes('Secure'));
    env.consent.setAnalyticsCookie(false);
    assert.equal(env.consent.getAnalyticsConsent(), false);
    assert.equal(env.events.length, 2);
});

test('old answers, Global Privacy Control, development and localhost never enable the tracker', () => {
    assert.equal(privacyEnvironment({ cookie: 'featherpanel_analytics=1; featherpanel_analytics_consent_v1=1' }).consent.getAnalyticsConsent(), null);
    const granted = 'featherpanel_analytics_consent_v2=granted';
    assert.equal(privacyEnvironment({ cookie: granted, gpc: true }).consent.getAnalyticsConsent(), false);
    const development = privacyEnvironment({ cookie: granted, nodeEnv: 'development' }).consent;
    assert.equal(development.getAnalyticsConsent(), false);
    // The banner and switch still see the answer in development; only the tracker stays off.
    assert.equal(development.getAnalyticsChoice(), true);
    assert.equal(privacyEnvironment({ nodeEnv: 'development' }).consent.getAnalyticsChoice(), null);
    assert.equal(privacyEnvironment({ cookie: granted, gpc: true }).consent.getAnalyticsChoice(), false);
    assert.equal(privacyEnvironment({ cookie: granted, hostname: 'localhost' }).consent.getAnalyticsConsent(), false);
    assert.equal(privacyEnvironment({ cookie: granted, hostname: '127.0.0.1' }).consent.isClientTelemetryEnvironment(), false);
});

test('logout keeps the consent cookies, including the legacy one it expires itself', () => {
    const { consent } = privacyEnvironment();
    for (const name of ['featherpanel_analytics', 'featherpanel_analytics_consent_v1', 'featherpanel_analytics_consent_v2'])
        assert.equal(consent.isAnalyticsPreferenceCookie(name), true);
    assert.equal(consent.isAnalyticsPreferenceCookie('_fp_ui_sid'), false);
});

test('Sentry cannot initialize even when an old caller requests enabling it', async () => {
    const context = { exports: {}, require: name => { throw new Error(`Unexpected SDK import: ${name}`); } };
    vm.runInNewContext(compile('../src/lib/client-error-reporting.ts'), context);
    assert.equal(await context.exports.setClientMonitoringEnabled(true, 'v1.4.0'), null);
    assert.equal(context.exports.captureClientException(new Error('private details')), undefined);
});

test('interaction and observation hooks stay inert without consent', () => {
    const env = privacyEnvironment();
    const routeContext = { exports: {} };
    vm.runInNewContext(compile('../src/lib/analytics-routes.ts'), routeContext);
    const context = { exports: {}, window: env.window, URL, require(name) {
        if (name.endsWith('analytics-cookie')) return env.consent;
        if (name.endsWith('analytics-routes')) return routeContext.exports;
        throw new Error(name);
    } };
    vm.runInNewContext(compile('../src/lib/panel-analytics.ts'), context);
    context.exports.reportPanelInteraction('panel.button.click', 'backups');
    context.exports.reportPanelObservation('panel.navigation', { page: '/dashboard' });
    assert.equal(env.events.length, 0);
});

test('after consent, events carry route templates instead of server identifiers', () => {
    const env = privacyEnvironment({ cookie: 'featherpanel_analytics_consent_v2=granted' });
    env.window.location.pathname = '/server/a1b2c3d4/files';
    const routeContext = { exports: {} };
    vm.runInNewContext(compile('../src/lib/analytics-routes.ts'), routeContext);
    const context = { exports: {}, window: env.window, URL, CustomEvent: class { constructor(type, init) { this.type = type; this.detail = init?.detail; } }, require(name) {
        if (name.endsWith('analytics-cookie')) return env.consent;
        if (name.endsWith('analytics-routes')) return routeContext.exports;
        throw new Error(name);
    } };
    vm.runInNewContext(compile('../src/lib/panel-analytics.ts'), context);
    context.exports.reportPanelInteraction('panel.tab.select', 'files');
    const serialized = JSON.stringify(env.events.map(event => event.detail));
    assert.ok(env.events.length > 0);
    assert.ok(!serialized.includes('a1b2c3d4'));
    assert.ok(serialized.includes('"/server/[uuidShort]/files"'));
});

function deviceIdentity(env) {
    const context = { exports: {}, window: env.window, document: env.document, localStorage: env.localStorage, crypto: globalThis.crypto, navigator: { language: 'en' }, require(name) {
        if (name.endsWith('analytics-cookie')) return env.consent;
        throw new Error(name);
    } };
    vm.runInNewContext(compile('../src/lib/clientIdentity.ts'), context);
    return context.exports;
}

test('no device ID is created or sent before the visitor accepts', () => {
    for (const cookie of ['', 'featherpanel_analytics_consent_v2=denied']) {
        const env = privacyEnvironment({ cookie });
        assert.equal(deviceIdentity(env).getClientSyncHeaders(), null);
        assert.equal(env.storage.size, 0);
        assert.ok(!env.document.cookie.includes('_fp_ui_sid'));
    }
});

test('accepting allows the device ID in development too, and declining deletes it', () => {
    const env = privacyEnvironment({ nodeEnv: 'development' });
    env.consent.setAnalyticsCookie(true);
    const headers = deviceIdentity(env).getClientSyncHeaders();
    assert.match(headers['X-FP-UI-Sync'], /^[a-f0-9]{32}$/);
    assert.ok(env.document.cookie.includes('_fp_ui_sid='));
    env.consent.setAnalyticsCookie(false);
    assert.ok(!env.document.cookie.includes('_fp_ui_sid='));
    assert.equal(env.storage.size, 0);
    assert.equal(deviceIdentity(env).getClientSyncHeaders(), null);
});
