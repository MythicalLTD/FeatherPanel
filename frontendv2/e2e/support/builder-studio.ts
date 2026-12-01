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

import type { Page } from '@playwright/test';
import type { Request } from '@playwright/test';
import { expect } from './fixtures';
import type { MockApi } from './mock-api';
import { ok } from './mock-api';

export const BUILDER_PROJECT_ID = 'p_test';

const PROJECT_TIMESTAMP = '2026-01-01T00:00:00.000Z';

export type BuilderProjectSpec = Record<string, unknown>;

export function blankStudioSpec(overrides: BuilderProjectSpec = {}): BuilderProjectSpec {
    return {
        meta: {
            identifier: 'myplugin',
            name: 'My Plugin',
            version: '1.0.0',
            description: '',
            authors: [],
            website: '',
            icon: 'https://github.com/featherpanel-com.png',
            min_panel_version: '',
            max_panel_version: '',
            flags: [],
            dependencies: [{ type: 'php', value: '8.3' }],
        },
        settings: [],
        permissions: [],
        subuser_permissions: [],
        pages: [],
        widgets: [],
        routes: [],
        events: [],
        crons: [],
        tables: [],
        graphs: [],
        hooks: [],
        mail_templates: [],
        assets: { css: '', js: '' },
        ...overrides,
    };
}

type ProjectCreateBody = {
    preset?: string;
    spec?: BuilderProjectSpec;
    name?: string;
    demo?: boolean;
    tip_step?: number;
};

export interface MockBuilderStudioProjectsOptions {
    initialSpec?: BuilderProjectSpec;
    resolveSpec?: (body: ProjectCreateBody) => BuilderProjectSpec;
}

function buildProject(
    spec: BuilderProjectSpec,
    meta: { name: string; demo: boolean; tip_step: number },
) {
    return {
        id: BUILDER_PROJECT_ID,
        name: meta.name,
        description: '',
        demo: meta.demo,
        tip_step: meta.tip_step,
        created_at: PROJECT_TIMESTAMP,
        updated_at: PROJECT_TIMESTAMP,
        spec,
    };
}

/** Studio hub + editor project CRUD mocks shared by plugin-builder e2e specs. */
export function mockBuilderStudioProjects(api: MockApi, opts: MockBuilderStudioProjectsOptions = {}): void {
    let project = buildProject(opts.initialSpec ?? blankStudioSpec(), {
        demo: false,
        tip_step: 0,
        name: 'Untitled plugin',
    });

    api.get('/api/admin/plugin-builder/projects', ok({ projects: [] }));

    api.post('/api/admin/plugin-builder/projects', (request: Request) => {
        const body = (request.postDataJSON() ?? {}) as ProjectCreateBody;
        const spec =
            body.spec ??
            (opts.resolveSpec ? opts.resolveSpec(body) : blankStudioSpec());
        project = buildProject(spec, {
            demo: Boolean(body.demo),
            tip_step: body.tip_step ?? (body.demo ? 1 : 0),
            name: body.name ?? 'Untitled plugin',
        });
        return ok({ project });
    });

    api.get('/api/admin/plugin-builder/projects/:id', () => ok({ project }));

    api.put('/api/admin/plugin-builder/projects/:id', (request: Request) => {
        const body = (request.postDataJSON() ?? {}) as {
            spec?: BuilderProjectSpec;
            name?: string;
            tip_step?: number;
            demo?: boolean;
        };
        project = {
            ...project,
            name: body.name ?? project.name,
            demo: body.demo ?? project.demo,
            tip_step: body.tip_step ?? project.tip_step,
            spec: body.spec ?? project.spec,
            updated_at: PROJECT_TIMESTAMP,
        };
        return ok({ project });
    });
}

export async function openBlankBuilderEditor(page: Page): Promise<void> {
    await page.goto('/admin/builder');
    await expect(page.getByTestId('builder-studio-hub')).toBeVisible();
    await page.getByTestId('builder-studio-new').click();
    await expect(page.getByTestId('builder-studio-editor')).toBeVisible();
    await expect(page.getByTestId('builder-studio-workspace')).toBeVisible();
}

export async function openBuilderEditorFromPreset(page: Page, preset: string): Promise<void> {
    await page.goto(`/admin/builder?preset=${encodeURIComponent(preset)}`);
    await expect(page.getByTestId('builder-studio-editor')).toBeVisible();
    await expect(page.getByTestId('builder-studio-workspace')).toBeVisible();
}