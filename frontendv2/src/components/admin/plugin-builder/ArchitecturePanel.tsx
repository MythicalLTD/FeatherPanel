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

'use client';

import { Plus, Trash2 } from 'lucide-react';
import { Button } from '@/components/featherui/Button';
import { Input } from '@/components/featherui/Input';
import { Textarea } from '@/components/featherui/Textarea';
import { Label } from '@/components/ui/label';
import { Select } from '@/components/ui/select-native';
import { Switch } from '@/components/ui/switch';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { useTranslation } from '@/contexts/TranslationContext';
import type { BuilderCatalog, PermissionField, PluginSpec, RouteField, TableField } from '@/lib/plugin-builder';
import { uniqueId } from '@/lib/plugin-builder';

interface ArchitecturePanelProps {
    spec: PluginSpec;
    catalog: BuilderCatalog | null;
    onChange: (spec: PluginSpec) => void;
}

export function ArchitecturePanel({ spec, catalog, onChange }: ArchitecturePanelProps) {
    const { t } = useTranslation();
    const meta = spec.meta;

    return (
        <Tabs defaultValue='meta' data-testid='plugin-builder-architecture'>
            <TabsList className='mb-4 flex flex-wrap'>
                <TabsTrigger value='meta'>{t('admin.dev.plugin_builder.architecture.meta')}</TabsTrigger>
                <TabsTrigger value='settings'>{t('admin.dev.plugin_builder.architecture.settings')}</TabsTrigger>
                <TabsTrigger value='permissions'>{t('admin.dev.plugin_builder.architecture.permissions')}</TabsTrigger>
                <TabsTrigger value='routes'>{t('admin.dev.plugin_builder.architecture.routes')}</TabsTrigger>
                <TabsTrigger value='events'>{t('admin.dev.plugin_builder.architecture.events')}</TabsTrigger>
                <TabsTrigger value='cron'>{t('admin.dev.plugin_builder.architecture.cron')}</TabsTrigger>
                <TabsTrigger value='tables'>{t('admin.dev.plugin_builder.architecture.tables')}</TabsTrigger>
            </TabsList>

            <TabsContent value='meta' className='fp-surface space-y-4 rounded-2xl border p-4'>
                <div className='grid gap-4 md:grid-cols-2'>
                    <Field label={t('admin.dev.plugin_builder.fields.identifier')}>
                        <Input
                            value={meta.identifier}
                            onChange={(e) => onChange({ ...spec, meta: { ...meta, identifier: e.target.value } })}
                            data-testid='plugin-builder-identifier'
                        />
                    </Field>
                    <Field label={t('admin.dev.plugin_builder.fields.name')}>
                        <Input
                            value={meta.name}
                            onChange={(e) => onChange({ ...spec, meta: { ...meta, name: e.target.value } })}
                        />
                    </Field>
                    <Field label={t('admin.dev.plugin_builder.fields.version')}>
                        <Input
                            value={meta.version}
                            onChange={(e) => onChange({ ...spec, meta: { ...meta, version: e.target.value } })}
                        />
                    </Field>
                    <Field label={t('admin.dev.plugin_builder.fields.icon')}>
                        <Select
                            value={meta.icon}
                            onChange={(e) => onChange({ ...spec, meta: { ...meta, icon: e.target.value } })}
                        >
                            {(catalog?.icons ?? ['puzzle']).map((icon) => (
                                <option key={icon} value={icon}>
                                    {icon}
                                </option>
                            ))}
                        </Select>
                    </Field>
                    <Field label={t('admin.dev.plugin_builder.fields.website')}>
                        <Input
                            value={meta.website}
                            onChange={(e) => onChange({ ...spec, meta: { ...meta, website: e.target.value } })}
                        />
                    </Field>
                    <Field label={t('admin.dev.plugin_builder.fields.authors')}>
                        <Input
                            value={meta.authors.join(', ')}
                            onChange={(e) =>
                                onChange({
                                    ...spec,
                                    meta: {
                                        ...meta,
                                        authors: e.target.value
                                            .split(',')
                                            .map((item) => item.trim())
                                            .filter(Boolean),
                                    },
                                })
                            }
                        />
                    </Field>
                    <Field label={t('admin.dev.plugin_builder.fields.min_panel_version')}>
                        <Input
                            value={meta.min_panel_version}
                            onChange={(e) =>
                                onChange({ ...spec, meta: { ...meta, min_panel_version: e.target.value } })
                            }
                        />
                    </Field>
                    <Field label={t('admin.dev.plugin_builder.fields.max_panel_version')}>
                        <Input
                            value={meta.max_panel_version}
                            onChange={(e) =>
                                onChange({ ...spec, meta: { ...meta, max_panel_version: e.target.value } })
                            }
                        />
                    </Field>
                </div>
                <Field label={t('admin.dev.plugin_builder.fields.description')}>
                    <Textarea
                        value={meta.description}
                        onChange={(e) => onChange({ ...spec, meta: { ...meta, description: e.target.value } })}
                    />
                </Field>
                <div>
                    <Label className='mb-2 block text-xs font-semibold'>
                        {t('admin.dev.plugin_builder.fields.flags')}
                    </Label>
                    <div className='flex flex-wrap gap-2'>
                        {(catalog?.flags ?? []).map((flag) => {
                            const checked = meta.flags.includes(flag.id);
                            return (
                                <label
                                    key={flag.id}
                                    className='bg-muted/40 flex items-center gap-2 rounded-xl border px-3 py-1.5 text-sm'
                                >
                                    <input
                                        type='checkbox'
                                        checked={checked}
                                        onChange={(e) => {
                                            const flags = e.target.checked
                                                ? [...meta.flags, flag.id]
                                                : meta.flags.filter((item) => item !== flag.id);
                                            onChange({ ...spec, meta: { ...meta, flags } });
                                        }}
                                    />
                                    {flag.name}
                                </label>
                            );
                        })}
                    </div>
                </div>
            </TabsContent>

            <TabsContent value='settings'>
                <ListEditor
                    title={t('admin.dev.plugin_builder.architecture.settings')}
                    onAdd={() =>
                        onChange({
                            ...spec,
                            settings: [
                                ...spec.settings,
                                {
                                    name: uniqueId(
                                        'setting',
                                        spec.settings.map((item) => item.name),
                                    ),
                                    display_name: 'Setting',
                                    type: 'text',
                                    description: '',
                                    required: false,
                                    default: '',
                                    scope: 'global',
                                    options: [],
                                },
                            ],
                        })
                    }
                >
                    {spec.settings.map((setting, index) => (
                        <div
                            key={`${setting.name}-${index}`}
                            className='fp-surface grid gap-3 rounded-2xl border p-3 md:grid-cols-2'
                        >
                            <Field label={t('admin.dev.plugin_builder.fields.name')}>
                                <Input
                                    value={setting.name}
                                    onChange={(e) =>
                                        updateList(spec, onChange, 'settings', index, {
                                            ...setting,
                                            name: e.target.value,
                                        })
                                    }
                                />
                            </Field>
                            <Field label={t('admin.dev.plugin_builder.fields.display_name')}>
                                <Input
                                    value={setting.display_name}
                                    onChange={(e) =>
                                        updateList(spec, onChange, 'settings', index, {
                                            ...setting,
                                            display_name: e.target.value,
                                        })
                                    }
                                />
                            </Field>
                            <Field label={t('admin.dev.plugin_builder.fields.type')}>
                                <Select
                                    value={setting.type}
                                    onChange={(e) =>
                                        updateList(spec, onChange, 'settings', index, {
                                            ...setting,
                                            type: e.target.value,
                                        })
                                    }
                                >
                                    {(catalog?.setting_types ?? []).map((type) => (
                                        <option key={type} value={type}>
                                            {type}
                                        </option>
                                    ))}
                                </Select>
                            </Field>
                            <Field label={t('admin.dev.plugin_builder.fields.scope')}>
                                <Select
                                    value={setting.scope}
                                    onChange={(e) =>
                                        updateList(spec, onChange, 'settings', index, {
                                            ...setting,
                                            scope: e.target.value === 'server' ? 'server' : 'global',
                                        })
                                    }
                                >
                                    <option value='global'>{t('admin.dev.plugin_builder.fields.scope_global')}</option>
                                    <option value='server'>{t('admin.dev.plugin_builder.fields.scope_server')}</option>
                                </Select>
                            </Field>
                            <Field label={t('admin.dev.plugin_builder.fields.default')}>
                                <Input
                                    value={setting.default}
                                    onChange={(e) =>
                                        updateList(spec, onChange, 'settings', index, {
                                            ...setting,
                                            default: e.target.value,
                                        })
                                    }
                                />
                            </Field>
                            <div className='flex items-center justify-between gap-2'>
                                <Label className='text-xs font-semibold'>
                                    {t('admin.dev.plugin_builder.fields.required')}
                                </Label>
                                <Switch
                                    checked={setting.required}
                                    onCheckedChange={(checked) =>
                                        updateList(spec, onChange, 'settings', index, { ...setting, required: checked })
                                    }
                                />
                            </div>
                            <div className='md:col-span-2'>
                                <Field label={t('admin.dev.plugin_builder.fields.description')}>
                                    <Textarea
                                        value={setting.description}
                                        onChange={(e) =>
                                            updateList(spec, onChange, 'settings', index, {
                                                ...setting,
                                                description: e.target.value,
                                            })
                                        }
                                    />
                                </Field>
                            </div>
                            <div className='flex justify-end md:col-span-2'>
                                <Button
                                    type='button'
                                    variant='ghost'
                                    size='sm'
                                    onClick={() => removeAt(spec, onChange, 'settings', index)}
                                >
                                    <Trash2 className='mr-2 h-3.5 w-3.5' />
                                    {t('admin.dev.plugin_builder.actions.remove')}
                                </Button>
                            </div>
                        </div>
                    ))}
                </ListEditor>
            </TabsContent>

            <TabsContent value='permissions' className='space-y-6'>
                <PermissionList
                    title={t('admin.dev.plugin_builder.architecture.permissions')}
                    items={spec.permissions}
                    onChange={(permissions) => onChange({ ...spec, permissions })}
                />
                <PermissionList
                    title={t('admin.dev.plugin_builder.architecture.subuser_permissions')}
                    items={spec.subuser_permissions}
                    onChange={(subuser_permissions) => onChange({ ...spec, subuser_permissions })}
                />
            </TabsContent>

            <TabsContent value='routes'>
                <ListEditor
                    title={t('admin.dev.plugin_builder.architecture.routes')}
                    onAdd={() =>
                        onChange({
                            ...spec,
                            routes: [
                                ...spec.routes,
                                {
                                    id: uniqueId(
                                        'route',
                                        spec.routes.map((item) => item.id),
                                    ),
                                    area: 'admin',
                                    method: 'GET',
                                    path: 'status',
                                    permission: '',
                                    subuser_permission: '',
                                    handler: 'json',
                                    config: { json: { ok: true } },
                                },
                            ],
                        })
                    }
                >
                    {spec.routes.map((route, index) => (
                        <RouteCard
                            key={`${route.id}-${index}`}
                            route={route}
                            catalog={catalog}
                            onChange={(next) => updateList(spec, onChange, 'routes', index, next)}
                            onRemove={() => removeAt(spec, onChange, 'routes', index)}
                        />
                    ))}
                </ListEditor>
            </TabsContent>

            <TabsContent value='events'>
                <ListEditor
                    title={t('admin.dev.plugin_builder.architecture.events')}
                    onAdd={() =>
                        onChange({
                            ...spec,
                            events: [
                                ...spec.events,
                                {
                                    id: uniqueId(
                                        'hook',
                                        spec.events.map((item) => item.id),
                                    ),
                                    event: catalog?.events[0]?.id ?? 'onMailSent',
                                    mode: 'listen',
                                    action: 'log',
                                    message: '',
                                    code: '',
                                },
                            ],
                        })
                    }
                >
                    {spec.events.map((event, index) => (
                        <div key={`${event.id}-${index}`} className='fp-surface space-y-3 rounded-2xl border p-3'>
                            <div className='grid gap-3 md:grid-cols-2'>
                                <Field label={t('admin.dev.plugin_builder.fields.event')}>
                                    <Select
                                        value={event.event}
                                        onChange={(e) =>
                                            updateList(spec, onChange, 'events', index, {
                                                ...event,
                                                event: e.target.value,
                                            })
                                        }
                                    >
                                        {(catalog?.events ?? []).map((item) => (
                                            <option key={item.id} value={item.id}>
                                                {item.label ?? item.name ?? item.id}
                                            </option>
                                        ))}
                                    </Select>
                                </Field>
                                <Field label={t('admin.dev.plugin_builder.fields.mode')}>
                                    <Select
                                        value={event.mode}
                                        onChange={(e) =>
                                            updateList(spec, onChange, 'events', index, {
                                                ...event,
                                                mode: e.target.value,
                                            })
                                        }
                                    >
                                        <option value='listen'>
                                            {t('admin.dev.plugin_builder.fields.mode_listen')}
                                        </option>
                                        <option value='filter'>
                                            {t('admin.dev.plugin_builder.fields.mode_filter')}
                                        </option>
                                    </Select>
                                </Field>
                            </div>
                            <Field label={t('admin.dev.plugin_builder.fields.code')}>
                                <Textarea
                                    className='font-mono text-xs'
                                    rows={6}
                                    value={event.code}
                                    onChange={(e) =>
                                        updateList(spec, onChange, 'events', index, { ...event, code: e.target.value })
                                    }
                                />
                            </Field>
                            <div className='flex justify-end'>
                                <Button
                                    type='button'
                                    variant='ghost'
                                    size='sm'
                                    onClick={() => removeAt(spec, onChange, 'events', index)}
                                >
                                    <Trash2 className='mr-2 h-3.5 w-3.5' />
                                    {t('admin.dev.plugin_builder.actions.remove')}
                                </Button>
                            </div>
                        </div>
                    ))}
                </ListEditor>
            </TabsContent>

            <TabsContent value='cron'>
                <ListEditor
                    title={t('admin.dev.plugin_builder.architecture.cron')}
                    onAdd={() =>
                        onChange({
                            ...spec,
                            crons: [
                                ...spec.crons,
                                {
                                    id: uniqueId(
                                        'task',
                                        spec.crons.map((item) => item.id),
                                    ),
                                    interval: '1H',
                                    description: '',
                                    action: 'log',
                                    message: '',
                                    code: '',
                                },
                            ],
                        })
                    }
                >
                    {spec.crons.map((cron, index) => (
                        <div key={`${cron.id}-${index}`} className='fp-surface space-y-3 rounded-2xl border p-3'>
                            <div className='grid gap-3 md:grid-cols-2'>
                                <Field label={t('admin.dev.plugin_builder.fields.id')}>
                                    <Input
                                        value={cron.id}
                                        onChange={(e) =>
                                            updateList(spec, onChange, 'crons', index, { ...cron, id: e.target.value })
                                        }
                                    />
                                </Field>
                                <Field label={t('admin.dev.plugin_builder.fields.interval')}>
                                    <Select
                                        value={cron.interval}
                                        onChange={(e) =>
                                            updateList(spec, onChange, 'crons', index, {
                                                ...cron,
                                                interval: e.target.value,
                                            })
                                        }
                                    >
                                        {(catalog?.cron_intervals ?? []).map((item) => (
                                            <option key={item.id} value={item.id}>
                                                {item.name}
                                            </option>
                                        ))}
                                    </Select>
                                </Field>
                            </div>
                            <Field label={t('admin.dev.plugin_builder.fields.description')}>
                                <Input
                                    value={cron.description}
                                    onChange={(e) =>
                                        updateList(spec, onChange, 'crons', index, {
                                            ...cron,
                                            description: e.target.value,
                                        })
                                    }
                                />
                            </Field>
                            <Field label={t('admin.dev.plugin_builder.fields.code')}>
                                <Textarea
                                    className='font-mono text-xs'
                                    rows={6}
                                    value={cron.code}
                                    onChange={(e) =>
                                        updateList(spec, onChange, 'crons', index, { ...cron, code: e.target.value })
                                    }
                                />
                            </Field>
                            <div className='flex justify-end'>
                                <Button
                                    type='button'
                                    variant='ghost'
                                    size='sm'
                                    onClick={() => removeAt(spec, onChange, 'crons', index)}
                                >
                                    <Trash2 className='mr-2 h-3.5 w-3.5' />
                                    {t('admin.dev.plugin_builder.actions.remove')}
                                </Button>
                            </div>
                        </div>
                    ))}
                </ListEditor>
            </TabsContent>

            <TabsContent value='tables'>
                <ListEditor
                    title={t('admin.dev.plugin_builder.architecture.tables')}
                    onAdd={() =>
                        onChange({
                            ...spec,
                            tables: [
                                ...spec.tables,
                                {
                                    name: uniqueId(
                                        'items',
                                        spec.tables.map((item) => item.name),
                                    ),
                                    columns: [{ name: 'name', type: 'varchar', length: 191, nullable: false }],
                                },
                            ],
                        })
                    }
                >
                    {spec.tables.map((table, index) => (
                        <TableCard
                            key={`${table.name}-${index}`}
                            table={table}
                            catalog={catalog}
                            onChange={(next) => updateList(spec, onChange, 'tables', index, next)}
                            onRemove={() => removeAt(spec, onChange, 'tables', index)}
                        />
                    ))}
                </ListEditor>
            </TabsContent>
        </Tabs>
    );
}

function Field({ label, children }: { label: string; children: React.ReactNode }) {
    return (
        <div className='space-y-1.5'>
            <Label className='text-xs font-semibold'>{label}</Label>
            {children}
        </div>
    );
}

function ListEditor({ title, onAdd, children }: { title: string; onAdd: () => void; children: React.ReactNode }) {
    const { t } = useTranslation();
    return (
        <div className='space-y-3'>
            <div className='flex items-center justify-between'>
                <h3 className='text-sm font-semibold'>{title}</h3>
                <Button type='button' size='sm' variant='outline' onClick={onAdd}>
                    <Plus className='mr-2 h-3.5 w-3.5' />
                    {t('admin.dev.plugin_builder.actions.add')}
                </Button>
            </div>
            <div className='space-y-3'>{children}</div>
        </div>
    );
}

function PermissionList({
    title,
    items,
    onChange,
}: {
    title: string;
    items: PermissionField[];
    onChange: (items: PermissionField[]) => void;
}) {
    const { t } = useTranslation();
    return (
        <ListEditor
            title={title}
            onAdd={() =>
                onChange([
                    ...items,
                    {
                        name: uniqueId(
                            'view',
                            items.map((item) => item.name),
                        ),
                        display_name: 'View',
                        description: '',
                        group: '',
                    },
                ])
            }
        >
            {items.map((item, index) => (
                <div
                    key={`${item.name}-${index}`}
                    className='fp-surface grid gap-3 rounded-2xl border p-3 md:grid-cols-2'
                >
                    <Field label={t('admin.dev.plugin_builder.fields.name')}>
                        <Input
                            value={item.name}
                            onChange={(e) =>
                                onChange(items.map((row, i) => (i === index ? { ...row, name: e.target.value } : row)))
                            }
                        />
                    </Field>
                    <Field label={t('admin.dev.plugin_builder.fields.display_name')}>
                        <Input
                            value={item.display_name}
                            onChange={(e) =>
                                onChange(
                                    items.map((row, i) =>
                                        i === index ? { ...row, display_name: e.target.value } : row,
                                    ),
                                )
                            }
                        />
                    </Field>
                    <div className='md:col-span-2'>
                        <Field label={t('admin.dev.plugin_builder.fields.description')}>
                            <Input
                                value={item.description}
                                onChange={(e) =>
                                    onChange(
                                        items.map((row, i) =>
                                            i === index ? { ...row, description: e.target.value } : row,
                                        ),
                                    )
                                }
                            />
                        </Field>
                    </div>
                    <div className='flex justify-end md:col-span-2'>
                        <Button
                            type='button'
                            variant='ghost'
                            size='sm'
                            onClick={() => onChange(items.filter((_, i) => i !== index))}
                        >
                            <Trash2 className='mr-2 h-3.5 w-3.5' />
                            {t('admin.dev.plugin_builder.actions.remove')}
                        </Button>
                    </div>
                </div>
            ))}
        </ListEditor>
    );
}

function RouteCard({
    route,
    catalog,
    onChange,
    onRemove,
}: {
    route: RouteField;
    catalog: BuilderCatalog | null;
    onChange: (route: RouteField) => void;
    onRemove: () => void;
}) {
    const { t } = useTranslation();
    const jsonText = JSON.stringify(route.config.json ?? { ok: true }, null, 2);
    return (
        <div className='fp-surface space-y-3 rounded-2xl border p-3'>
            <div className='grid gap-3 md:grid-cols-2'>
                <Field label={t('admin.dev.plugin_builder.fields.id')}>
                    <Input value={route.id} onChange={(e) => onChange({ ...route, id: e.target.value })} />
                </Field>
                <Field label={t('admin.dev.plugin_builder.fields.path')}>
                    <Input value={route.path} onChange={(e) => onChange({ ...route, path: e.target.value })} />
                </Field>
                <Field label={t('admin.dev.plugin_builder.fields.area')}>
                    <Select value={route.area} onChange={(e) => onChange({ ...route, area: e.target.value })}>
                        {(catalog?.route_areas ?? []).map((area) => (
                            <option key={area} value={area}>
                                {area}
                            </option>
                        ))}
                    </Select>
                </Field>
                <Field label={t('admin.dev.plugin_builder.fields.method')}>
                    <Select value={route.method} onChange={(e) => onChange({ ...route, method: e.target.value })}>
                        {(catalog?.route_methods ?? []).map((method) => (
                            <option key={method} value={method}>
                                {method}
                            </option>
                        ))}
                    </Select>
                </Field>
                <Field label={t('admin.dev.plugin_builder.fields.handler')}>
                    <Select value={route.handler} onChange={(e) => onChange({ ...route, handler: e.target.value })}>
                        {(catalog?.route_handlers ?? []).map((handler) => (
                            <option key={handler.id} value={handler.id}>
                                {handler.name}
                            </option>
                        ))}
                    </Select>
                </Field>
                <Field label={t('admin.dev.plugin_builder.fields.permission')}>
                    <Input
                        value={route.permission}
                        onChange={(e) => onChange({ ...route, permission: e.target.value })}
                    />
                </Field>
            </div>
            {route.handler === 'json' && (
                <Field label={t('admin.dev.plugin_builder.fields.json')}>
                    <Textarea
                        className='font-mono text-xs'
                        rows={6}
                        value={jsonText}
                        onChange={(e) => {
                            try {
                                onChange({ ...route, config: { ...route.config, json: JSON.parse(e.target.value) } });
                            } catch {
                                // Keep typing until the JSON is valid.
                            }
                        }}
                    />
                </Field>
            )}
            {route.handler === 'custom' && (
                <Field label={t('admin.dev.plugin_builder.fields.code')}>
                    <Textarea
                        className='font-mono text-xs'
                        rows={8}
                        value={String(route.config.code ?? '')}
                        onChange={(e) => onChange({ ...route, config: { ...route.config, code: e.target.value } })}
                    />
                </Field>
            )}
            <div className='flex justify-end'>
                <Button type='button' variant='ghost' size='sm' onClick={onRemove}>
                    <Trash2 className='mr-2 h-3.5 w-3.5' />
                    {t('admin.dev.plugin_builder.actions.remove')}
                </Button>
            </div>
        </div>
    );
}

function TableCard({
    table,
    catalog,
    onChange,
    onRemove,
}: {
    table: TableField;
    catalog: BuilderCatalog | null;
    onChange: (table: TableField) => void;
    onRemove: () => void;
}) {
    const { t } = useTranslation();
    return (
        <div className='fp-surface space-y-3 rounded-2xl border p-3'>
            <Field label={t('admin.dev.plugin_builder.fields.name')}>
                <Input value={table.name} onChange={(e) => onChange({ ...table, name: e.target.value })} />
            </Field>
            <div className='space-y-2'>
                {table.columns.map((column, index) => (
                    <div key={`${column.name}-${index}`} className='grid grid-cols-[1fr_1fr_auto] items-end gap-2'>
                        <Field label={t('admin.dev.plugin_builder.fields.column')}>
                            <Input
                                value={column.name}
                                onChange={(e) =>
                                    onChange({
                                        ...table,
                                        columns: table.columns.map((row, i) =>
                                            i === index ? { ...row, name: e.target.value } : row,
                                        ),
                                    })
                                }
                            />
                        </Field>
                        <Field label={t('admin.dev.plugin_builder.fields.type')}>
                            <Select
                                value={column.type}
                                onChange={(e) =>
                                    onChange({
                                        ...table,
                                        columns: table.columns.map((row, i) =>
                                            i === index ? { ...row, type: e.target.value } : row,
                                        ),
                                    })
                                }
                            >
                                {(catalog?.column_types ?? []).map((type) => (
                                    <option key={type} value={type}>
                                        {type}
                                    </option>
                                ))}
                            </Select>
                        </Field>
                        <Button
                            type='button'
                            size='sm'
                            variant='ghost'
                            onClick={() => onChange({ ...table, columns: table.columns.filter((_, i) => i !== index) })}
                        >
                            <Trash2 className='h-3.5 w-3.5' />
                        </Button>
                    </div>
                ))}
                <Button
                    type='button'
                    size='sm'
                    variant='outline'
                    onClick={() =>
                        onChange({
                            ...table,
                            columns: [
                                ...table.columns,
                                { name: 'value', type: 'varchar', length: 191, nullable: true },
                            ],
                        })
                    }
                >
                    <Plus className='mr-2 h-3.5 w-3.5' />
                    {t('admin.dev.plugin_builder.actions.add_column')}
                </Button>
            </div>
            <div className='flex justify-end'>
                <Button type='button' variant='ghost' size='sm' onClick={onRemove}>
                    <Trash2 className='mr-2 h-3.5 w-3.5' />
                    {t('admin.dev.plugin_builder.actions.remove')}
                </Button>
            </div>
        </div>
    );
}

function updateList<K extends 'settings' | 'routes' | 'events' | 'crons' | 'tables'>(
    spec: PluginSpec,
    onChange: (spec: PluginSpec) => void,
    key: K,
    index: number,
    item: PluginSpec[K][number],
): void {
    const list = [...spec[key]] as PluginSpec[K];
    list[index] = item as PluginSpec[K][number];
    onChange({ ...spec, [key]: list });
}

function removeAt<K extends 'settings' | 'routes' | 'events' | 'crons' | 'tables'>(
    spec: PluginSpec,
    onChange: (spec: PluginSpec) => void,
    key: K,
    index: number,
): void {
    onChange({ ...spec, [key]: spec[key].filter((_, i) => i !== index) });
}
