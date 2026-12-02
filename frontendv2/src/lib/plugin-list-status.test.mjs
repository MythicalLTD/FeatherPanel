import { pluginListStatus } from './plugin-list-status.ts';
import assert from 'node:assert/strict';

assert.equal(
    pluginListStatus({
        enabled: true,
        loaded: true,
        lastError: { message: 'PHP syntax check failed' },
    }),
    'active',
    'a loaded plugin must stay Active when only a past health-log error remains',
);
assert.equal(pluginListStatus({ enabled: true, loaded: true, missingConfigs: ['curseforge_api_key'] }), 'not_configured');
assert.equal(pluginListStatus({ enabled: true, loaded: false }), 'unavailable');
assert.equal(pluginListStatus({ enabled: true, loaded: false, quarantined: true }), 'unavailable');
assert.equal(pluginListStatus({ enabled: false, loaded: false, autoDisabled: true }), 'auto_disabled');
assert.equal(pluginListStatus({ enabled: false, loaded: true }), 'disabled');
assert.equal(pluginListStatus({ enabled: true, loaded: true }, true), 'update');
assert.equal(pluginListStatus({ enabled: true, loaded: true, quarantined: true }), 'unavailable');
console.log('plugin-list-status tests ok');
