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
assert.equal(
    pluginListStatus({ enabled: true, loaded: true, missingConfigs: ['curseforge_api_key'] }),
    'not_configured',
);
assert.equal(pluginListStatus({ enabled: true, loaded: false }), 'unavailable');
assert.equal(pluginListStatus({ enabled: true, loaded: false, quarantined: true }), 'unavailable');
assert.equal(pluginListStatus({ enabled: false, loaded: false, autoDisabled: true }), 'auto_disabled');
assert.equal(pluginListStatus({ enabled: false, loaded: true }), 'disabled');
assert.equal(pluginListStatus({ enabled: true, loaded: true }, true), 'update');
assert.equal(pluginListStatus({ enabled: true, loaded: true, quarantined: true }), 'unavailable');
console.log('plugin-list-status tests ok');
