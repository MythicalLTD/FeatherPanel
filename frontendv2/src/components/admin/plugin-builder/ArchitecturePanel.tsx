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

import { Children, useMemo, useState } from 'react';
import { Plus, Trash2 } from 'lucide-react';
import { Button } from '@/components/featherui/Button';
import { Input } from '@/components/featherui/Input';
import { Textarea } from '@/components/featherui/Textarea';
import { Label } from '@/components/ui/label';
import { Select } from '@/components/ui/select-native';
import { Switch } from '@/components/ui/switch';
import { Tabs, TabsContent } from '@/components/ui/tabs';
import { useTranslation } from '@/contexts/TranslationContext';
import type {
    BuilderCatalog,
    CatalogItem,
    CustomEventField,
    EventField,
    PermissionField,
    LogicGraph,
    PluginSpec,
    RouteField,
    SettingField,
    TableField,
} from '@/lib/plugin-builder';
import { uniqueId } from '@/lib/plugin-builder';
import { emptyCliLogicGraph, emptyCronLogicGraph, newGraphId } from '@/lib/plugin-builder-graph';

type ArchSection =
    | 'meta'
    | 'settings'
    | 'permissions'
    | 'routes'
    | 'events'
    | 'cron'
    | 'tables'
    | 'hooks'
    | 'mail'
    | 'assets'
    | 'frontend'
    | 'middleware'
    | 'commands'
    | 'power';

interface ArchitecturePanelProps {
    spec: PluginSpec;
    catalog: BuilderCatalog | null;
    onChange: (spec: PluginSpec) => void;
}

export function ArchitecturePanel({ spec, catalog, onChange }: ArchitecturePanelProps) {
    const { t } = useTranslation();
    const meta = spec.meta;
    const [section, setSection] = useState<ArchSection>('meta');

    const navGroups: { id: string; label: string; items: { id: ArchSection; label: string; count?: number }[] }[] = [
        {
            id: 'plugin',
            label: t('admin.dev.plugin_builder.architecture.groups.plugin'),
            items: [
                { id: 'meta', label: t('admin.dev.plugin_builder.architecture.meta') },
                {
                    id: 'settings',
                    label: t('admin.dev.plugin_builder.architecture.settings'),
                    count: spec.settings.length,
                },
                {
                    id: 'permissions',
                    label: t('admin.dev.plugin_builder.architecture.permissions'),
                    count: spec.permissions.length + spec.subuser_permissions.length,
                },
            ],
        },
        {
            id: 'backend',
            label: t('admin.dev.plugin_builder.architecture.groups.backend'),
            items: [
                { id: 'routes', label: t('admin.dev.plugin_builder.architecture.routes'), count: spec.routes.length },
                { id: 'events', label: t('admin.dev.plugin_builder.architecture.events'), count: spec.events.length },
                { id: 'cron', label: t('admin.dev.plugin_builder.architecture.cron'), count: spec.crons.length },
                { id: 'tables', label: t('admin.dev.plugin_builder.architecture.tables'), count: spec.tables.length },
            ],
        },
        {
            id: 'ui',
            label: t('admin.dev.plugin_builder.architecture.groups.ui'),
            items: [
                { id: 'hooks', label: t('admin.dev.plugin_builder.architecture.hooks'), count: spec.hooks.length },
                {
                    id: 'mail',
                    label: t('admin.dev.plugin_builder.architecture.mail'),
                    count: spec.mail_templates.length,
                },
                { id: 'assets', label: t('admin.dev.plugin_builder.architecture.assets') },
                { id: 'frontend', label: t('admin.dev.plugin_builder.architecture.frontend') },
            ],
        },
        {
            id: 'advanced',
            label: t('admin.dev.plugin_builder.architecture.groups.advanced'),
            items: [
                {
                    id: 'middleware',
                    label: t('admin.dev.plugin_builder.architecture.middleware'),
                    count: (spec.middleware ?? []).length,
                },
                {
                    id: 'commands',
                    label: t('admin.dev.plugin_builder.architecture.commands'),
                    count: (spec.commands ?? []).length,
                },
                {
                    id: 'power',
                    label: t('admin.dev.plugin_builder.architecture.power_actions'),
                    count: (spec.power_actions ?? []).length,
                },
            ],
        },
    ];

    return (
        <Tabs
            value={section}
            onValueChange={(value) => setSection(value as ArchSection)}
            className='fp-arch'
            data-testid='plugin-builder-architecture'
        >
            <aside className='fp-arch-nav' aria-label={t('admin.dev.plugin_builder.architecture.nav_hint')}>
                {navGroups.map((group) => (
                    <div key={group.id} className='fp-arch-nav__group'>
                        <div className='fp-arch-nav__label'>{group.label}</div>
                        {group.items.map((item) => (
                            <button
                                key={item.id}
                                type='button'
                                className={`fp-arch-nav__item${section === item.id ? 'is-active' : ''}`}
                                onClick={() => setSection(item.id)}
                                data-testid={`plugin-builder-arch-${item.id}`}
                            >
                                <span>{item.label}</span>
                                {typeof item.count === 'number' && item.count > 0 ? (
                                    <span className='fp-arch-nav__count'>{item.count}</span>
                                ) : null}
                            </button>
                        ))}
                    </div>
                ))}
            </aside>

            <div className='fp-arch-body'>
                <TabsContent value='meta' className='fp-arch-panel mt-0 space-y-4'>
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
                            <Input
                                type='url'
                                value={meta.icon}
                                onChange={(e) => onChange({ ...spec, meta: { ...meta, icon: e.target.value } })}
                                placeholder='https://github.com/featherpanel-com.png'
                                data-testid='plugin-builder-icon'
                            />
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
                                        className='fp-surface-inset flex items-center gap-2 rounded-lg border px-3 py-1.5 text-sm'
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
                                className='fp-surface grid gap-3 rounded-lg border p-3 md:grid-cols-2'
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
                                                options:
                                                    e.target.value === 'select' && setting.options.length === 0
                                                        ? [{ value: 'option_1', label: 'Option 1' }]
                                                        : setting.options,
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
                                        <option value='global'>
                                            {t('admin.dev.plugin_builder.fields.scope_global')}
                                        </option>
                                        <option value='server'>
                                            {t('admin.dev.plugin_builder.fields.scope_server')}
                                        </option>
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
                                            updateList(spec, onChange, 'settings', index, {
                                                ...setting,
                                                required: checked,
                                            })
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
                                {setting.type === 'select' && (
                                    <div className='space-y-2 md:col-span-2'>
                                        <Label className='text-xs font-semibold'>
                                            {t('admin.dev.plugin_builder.fields.options')}
                                        </Label>
                                        {setting.options.map((option, optionIndex) => (
                                            <div
                                                key={`${option.value}-${optionIndex}`}
                                                className='flex items-end gap-2'
                                            >
                                                <Field label={t('admin.dev.plugin_builder.fields.option_value')}>
                                                    <Input
                                                        value={option.value}
                                                        onChange={(e) =>
                                                            updateList(spec, onChange, 'settings', index, {
                                                                ...setting,
                                                                options: setting.options.map((row, i) =>
                                                                    i === optionIndex
                                                                        ? { ...row, value: e.target.value }
                                                                        : row,
                                                                ),
                                                            })
                                                        }
                                                    />
                                                </Field>
                                                <Field label={t('admin.dev.plugin_builder.fields.option_label')}>
                                                    <Input
                                                        value={option.label ?? ''}
                                                        onChange={(e) =>
                                                            updateList(spec, onChange, 'settings', index, {
                                                                ...setting,
                                                                options: setting.options.map((row, i) =>
                                                                    i === optionIndex
                                                                        ? { ...row, label: e.target.value }
                                                                        : row,
                                                                ),
                                                            })
                                                        }
                                                    />
                                                </Field>
                                                <Button
                                                    aria-label={t('common.delete')}
                                                    type='button'
                                                    size='sm'
                                                    variant='ghost'
                                                    onClick={() =>
                                                        updateList(spec, onChange, 'settings', index, {
                                                            ...setting,
                                                            options: setting.options.filter(
                                                                (_, i) => i !== optionIndex,
                                                            ),
                                                        })
                                                    }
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
                                                updateList(spec, onChange, 'settings', index, {
                                                    ...setting,
                                                    options: [
                                                        ...setting.options,
                                                        {
                                                            value: uniqueId(
                                                                'option',
                                                                setting.options.map((item) => item.value),
                                                            ),
                                                            label: 'Option',
                                                        },
                                                    ],
                                                })
                                            }
                                        >
                                            <Plus className='mr-2 h-3.5 w-3.5' />
                                            {t('admin.dev.plugin_builder.actions.add')}
                                        </Button>
                                    </div>
                                )}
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

                <TabsContent value='permissions' className='mt-0 space-y-5'>
                    <PermissionList
                        title={t('admin.dev.plugin_builder.architecture.permissions')}
                        description={t('admin.dev.plugin_builder.architecture.permissions_help')}
                        emptyHint={t('admin.dev.plugin_builder.architecture.permissions_empty')}
                        items={spec.permissions}
                        onChange={(permissions) => onChange({ ...spec, permissions })}
                    />
                    <PermissionList
                        title={t('admin.dev.plugin_builder.architecture.subuser_permissions')}
                        description={t('admin.dev.plugin_builder.architecture.subuser_permissions_help')}
                        emptyHint={t('admin.dev.plugin_builder.architecture.subuser_permissions_empty')}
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
                                        config: { json: '{\n  "ok": true\n}' },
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
                                graphs={spec.graphs ?? []}
                                settings={spec.settings}
                                tables={spec.tables}
                                onChange={(next) => updateList(spec, onChange, 'routes', index, next)}
                                onRemove={() => removeAt(spec, onChange, 'routes', index)}
                            />
                        ))}
                    </ListEditor>
                </TabsContent>

                <TabsContent value='events' className='space-y-6'>
                    <div className='fp-surface space-y-3 rounded-lg border p-4'>
                        <h3 className='text-sm font-semibold'>
                            {t('admin.dev.plugin_builder.architecture.events_help_title')}
                        </h3>
                        <p className='text-muted-foreground text-sm leading-relaxed'>
                            {t('admin.dev.plugin_builder.architecture.events_help_body')}
                        </p>
                        <div className='flex flex-wrap gap-2'>
                            {(
                                [
                                    {
                                        id: 'featherpanel:server:created',
                                        label: t('admin.dev.plugin_builder.architecture.quick_server_created'),
                                    },
                                    {
                                        id: 'featherpanel:server:power:action',
                                        label: t('admin.dev.plugin_builder.architecture.quick_server_power'),
                                    },
                                    {
                                        id: 'featherpanel:server:delete',
                                        label: t('admin.dev.plugin_builder.architecture.quick_server_deleted'),
                                    },
                                    {
                                        id: 'featherpanel:user:created',
                                        label: t('admin.dev.plugin_builder.architecture.quick_user_created'),
                                    },
                                ] as const
                            ).map((preset) => {
                                const exists = (catalog?.events ?? []).some((item) => item.id === preset.id);
                                if (!exists) return null;
                                return (
                                    <Button
                                        key={preset.id}
                                        type='button'
                                        size='sm'
                                        variant='outline'
                                        onClick={() =>
                                            onChange({
                                                ...spec,
                                                events: [
                                                    ...spec.events,
                                                    {
                                                        id: uniqueId(
                                                            'hook',
                                                            spec.events.map((item) => item.id),
                                                        ),
                                                        event: preset.id,
                                                        mode: 'listen',
                                                        action: 'graph',
                                                        message: '',
                                                        code: '',
                                                        graph_id: spec.graphs[0]?.id ?? '',
                                                    },
                                                ],
                                            })
                                        }
                                    >
                                        <Plus className='mr-1.5 h-3.5 w-3.5' />
                                        {preset.label}
                                    </Button>
                                );
                            })}
                        </div>
                    </div>

                    <ListEditor
                        title={t('admin.dev.plugin_builder.architecture.event_listeners')}
                        description={t('admin.dev.plugin_builder.architecture.event_listeners_help')}
                        addLabel={t('admin.dev.plugin_builder.actions.add_listener')}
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
                                        event:
                                            findCatalogEventId(catalog, 'featherpanel:server:created') ??
                                            (spec.custom_events ?? [])[0]?.id ??
                                            catalog?.events[0]?.id ??
                                            'onMailSent',
                                        mode: 'listen',
                                        action: 'graph',
                                        message: '',
                                        code: '',
                                        graph_id: spec.graphs[0]?.id ?? '',
                                    },
                                ],
                            })
                        }
                    >
                        {spec.events.length === 0 ? (
                            <p className='text-muted-foreground rounded-lg border border-dashed px-4 py-6 text-center text-sm'>
                                {t('admin.dev.plugin_builder.architecture.event_listeners_empty')}
                            </p>
                        ) : null}
                        {spec.events.map((event, index) => (
                            <EventListenerCard
                                key={`${event.id}-${index}`}
                                event={event}
                                index={index}
                                spec={spec}
                                catalog={catalog}
                                onChange={onChange}
                            />
                        ))}
                    </ListEditor>

                    <details className='fp-surface rounded-lg border p-4'>
                        <summary className='cursor-pointer text-sm font-semibold'>
                            {t('admin.dev.plugin_builder.architecture.custom_events_advanced')}
                        </summary>
                        <p className='text-muted-foreground mt-2 mb-4 text-xs leading-relaxed'>
                            {t('admin.dev.plugin_builder.architecture.custom_events_help')}
                        </p>
                        <ListEditor
                            title={t('admin.dev.plugin_builder.architecture.custom_events')}
                            addLabel={t('admin.dev.plugin_builder.actions.add_event')}
                            onAdd={() =>
                                onChange({
                                    ...spec,
                                    custom_events: [
                                        ...(spec.custom_events ?? []),
                                        {
                                            id: `plugin.${uniqueId(
                                                'event',
                                                (spec.custom_events ?? []).map((item) =>
                                                    item.id.replace(/^plugin\./, ''),
                                                ),
                                            )}`,
                                            label: t('admin.dev.plugin_builder.fields.custom_event_label_default'),
                                            description: '',
                                        },
                                    ],
                                })
                            }
                        >
                            {(spec.custom_events ?? []).map((custom, index) => (
                                <div key={`${custom.id}-${index}`} className='fp-arch-card space-y-3'>
                                    <div className='grid gap-3 md:grid-cols-2'>
                                        <Field
                                            label={t('admin.dev.plugin_builder.fields.event_id')}
                                            hint={t('admin.dev.plugin_builder.fields.event_id_hint')}
                                        >
                                            <Input
                                                value={custom.id}
                                                onChange={(e) =>
                                                    updateList(spec, onChange, 'custom_events', index, {
                                                        ...custom,
                                                        id: e.target.value,
                                                    })
                                                }
                                                placeholder='plugin.my-event'
                                                data-testid='plugin-builder-custom-event-id'
                                            />
                                        </Field>
                                        <Field label={t('admin.dev.plugin_builder.fields.label')}>
                                            <Input
                                                value={custom.label}
                                                onChange={(e) =>
                                                    updateList(spec, onChange, 'custom_events', index, {
                                                        ...custom,
                                                        label: e.target.value,
                                                    })
                                                }
                                            />
                                        </Field>
                                    </div>
                                    <Field label={t('admin.dev.plugin_builder.fields.description')}>
                                        <Input
                                            value={custom.description}
                                            onChange={(e) =>
                                                updateList(spec, onChange, 'custom_events', index, {
                                                    ...custom,
                                                    description: e.target.value,
                                                })
                                            }
                                        />
                                    </Field>
                                    <div className='flex justify-end'>
                                        <Button
                                            type='button'
                                            variant='ghost'
                                            size='sm'
                                            onClick={() => removeAt(spec, onChange, 'custom_events', index)}
                                        >
                                            <Trash2 className='mr-2 h-3.5 w-3.5' />
                                            {t('admin.dev.plugin_builder.actions.remove')}
                                        </Button>
                                    </div>
                                </div>
                            ))}
                        </ListEditor>
                    </details>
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
                            <div key={`${cron.id}-${index}`} className='fp-arch-card space-y-3'>
                                <div className='grid gap-3 md:grid-cols-2'>
                                    <Field label={t('admin.dev.plugin_builder.fields.id')}>
                                        <Input
                                            value={cron.id}
                                            onChange={(e) =>
                                                updateList(spec, onChange, 'crons', index, {
                                                    ...cron,
                                                    id: e.target.value,
                                                })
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
                                <Field label={t('admin.dev.plugin_builder.fields.action')}>
                                    <Select
                                        value={cron.action}
                                        onChange={(e) =>
                                            updateList(spec, onChange, 'crons', index, {
                                                ...cron,
                                                action: e.target.value,
                                                code:
                                                    e.target.value === 'custom' && cron.code === ''
                                                        ? '// no-op'
                                                        : cron.code,
                                            })
                                        }
                                    >
                                        <option value='log'>{t('admin.dev.plugin_builder.fields.action_log')}</option>
                                        <option value='custom'>
                                            {t('admin.dev.plugin_builder.fields.action_custom')}
                                        </option>
                                        <option value='graph'>
                                            {t('admin.dev.plugin_builder.fields.action_graph')}
                                        </option>
                                    </Select>
                                </Field>
                                {cron.action === 'log' && (
                                    <Field label={t('admin.dev.plugin_builder.fields.message')}>
                                        <Input
                                            value={cron.message}
                                            onChange={(e) =>
                                                updateList(spec, onChange, 'crons', index, {
                                                    ...cron,
                                                    message: e.target.value,
                                                })
                                            }
                                        />
                                    </Field>
                                )}
                                {cron.action === 'custom' && (
                                    <Field label={t('admin.dev.plugin_builder.fields.code')}>
                                        <Textarea
                                            className='font-mono text-xs'
                                            rows={6}
                                            value={cron.code}
                                            onChange={(e) =>
                                                updateList(spec, onChange, 'crons', index, {
                                                    ...cron,
                                                    code: e.target.value,
                                                })
                                            }
                                        />
                                    </Field>
                                )}
                                {cron.action === 'graph' && (
                                    <div className='space-y-2'>
                                        <Field label={t('admin.dev.plugin_builder.fields.graph')}>
                                            <GraphPicker
                                                graphs={spec.graphs ?? []}
                                                value={cron.graph_id ?? ''}
                                                onChange={(graph_id) =>
                                                    updateList(spec, onChange, 'crons', index, { ...cron, graph_id })
                                                }
                                            />
                                        </Field>
                                        <Button
                                            type='button'
                                            size='sm'
                                            variant='outline'
                                            onClick={() => {
                                                const graphId = newGraphId(spec.graphs ?? []);
                                                const graph = emptyCronLogicGraph(
                                                    graphId,
                                                    cron.id ? `Cron ${cron.id}` : 'Cron job',
                                                );
                                                onChange({
                                                    ...spec,
                                                    graphs: [...(spec.graphs ?? []), graph],
                                                    crons: spec.crons.map((item, i) =>
                                                        i === index
                                                            ? { ...item, action: 'graph', graph_id: graphId }
                                                            : item,
                                                    ),
                                                });
                                            }}
                                        >
                                            {t('admin.dev.plugin_builder.actions.create_cron_graph')}
                                        </Button>
                                    </div>
                                )}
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
                <TabsContent value='hooks'>
                    <ListEditor
                        title={t('admin.dev.plugin_builder.architecture.hooks')}
                        onAdd={() =>
                            onChange({
                                ...spec,
                                hooks: [
                                    ...spec.hooks,
                                    {
                                        id: uniqueId(
                                            'hook',
                                            spec.hooks.map((item) => item.id),
                                        ),
                                        kind: 'slot',
                                        target:
                                            catalog?.hook_targets?.find((item) => item.kind === 'slot')?.id ??
                                            'toolbar.server-console',
                                        label: '',
                                        graph_id: '',
                                        route_id: '',
                                        widget_id: '',
                                    },
                                ],
                            })
                        }
                    >
                        {spec.hooks.map((hook, index) => (
                            <div
                                key={`hook-${index}`}
                                className='fp-arch-card space-y-3'
                                data-testid='plugin-builder-hook'
                            >
                                <div className='grid gap-3 md:grid-cols-2'>
                                    <Field label={t('admin.dev.plugin_builder.fields.id')}>
                                        <Input
                                            value={hook.id}
                                            onChange={(e) =>
                                                updateList(spec, onChange, 'hooks', index, {
                                                    ...hook,
                                                    id: e.target.value,
                                                })
                                            }
                                        />
                                    </Field>
                                    <Field label={t('admin.dev.plugin_builder.fields.kind')}>
                                        <Select
                                            value={hook.kind}
                                            onChange={(e) => {
                                                const kind = e.target.value === 'action' ? 'action' : 'slot';
                                                const stillValid = (catalog?.hook_targets ?? []).some(
                                                    (item) =>
                                                        item.id === hook.target && (!item.kind || item.kind === kind),
                                                );
                                                updateList(spec, onChange, 'hooks', index, {
                                                    ...hook,
                                                    kind,
                                                    target: stillValid ? hook.target : '',
                                                });
                                            }}
                                        >
                                            <option value='slot'>{t('admin.dev.plugin_builder.fields.slot')}</option>
                                            <option value='action'>
                                                {t('admin.dev.plugin_builder.fields.action_hook')}
                                            </option>
                                        </Select>
                                    </Field>
                                    <Field label={t('admin.dev.plugin_builder.fields.target')}>
                                        <Select
                                            value={hook.target}
                                            onChange={(e) =>
                                                updateList(spec, onChange, 'hooks', index, {
                                                    ...hook,
                                                    target: e.target.value,
                                                })
                                            }
                                        >
                                            {(catalog?.hook_targets ?? [])
                                                .filter((item) => !item.kind || item.kind === hook.kind)
                                                .map((item) => (
                                                    <option key={item.id} value={item.id}>
                                                        {item.name || item.id}
                                                    </option>
                                                ))}
                                            {!(catalog?.hook_targets ?? []).some((item) => item.id === hook.target) &&
                                                hook.target !== '' && (
                                                    <option value={hook.target}>{hook.target}</option>
                                                )}
                                        </Select>
                                    </Field>
                                    <Field label={t('admin.dev.plugin_builder.fields.label')}>
                                        <Input
                                            value={hook.label}
                                            onChange={(e) =>
                                                updateList(spec, onChange, 'hooks', index, {
                                                    ...hook,
                                                    label: e.target.value,
                                                })
                                            }
                                        />
                                    </Field>
                                    <Field label={t('admin.dev.plugin_builder.fields.graph')}>
                                        <Select
                                            value={hook.graph_id}
                                            onChange={(e) =>
                                                updateList(spec, onChange, 'hooks', index, {
                                                    ...hook,
                                                    graph_id: e.target.value,
                                                })
                                            }
                                        >
                                            <option value=''>
                                                {t('admin.dev.plugin_builder.fields.choose_graph')}
                                            </option>
                                            {spec.graphs.map((graph) => (
                                                <option key={graph.id} value={graph.id}>
                                                    {graph.name || graph.id}
                                                </option>
                                            ))}
                                        </Select>
                                    </Field>
                                    <Field label={t('admin.dev.plugin_builder.fields.route')}>
                                        <Select
                                            value={hook.route_id}
                                            onChange={(e) =>
                                                updateList(spec, onChange, 'hooks', index, {
                                                    ...hook,
                                                    route_id: e.target.value,
                                                })
                                            }
                                        >
                                            <option value=''>{t('admin.dev.plugin_builder.fields.no_route')}</option>
                                            {spec.routes.map((route) => (
                                                <option key={route.id} value={route.id}>
                                                    {route.id}
                                                </option>
                                            ))}
                                        </Select>
                                    </Field>
                                    <Field label={t('admin.dev.plugin_builder.fields.widget')}>
                                        <Select
                                            value={hook.widget_id}
                                            onChange={(e) =>
                                                updateList(spec, onChange, 'hooks', index, {
                                                    ...hook,
                                                    widget_id: e.target.value,
                                                })
                                            }
                                        >
                                            <option value=''>—</option>
                                            {spec.widgets.map((widget) => (
                                                <option key={widget.id} value={widget.id}>
                                                    {widget.title || widget.id}
                                                </option>
                                            ))}
                                        </Select>
                                    </Field>
                                </div>
                                <div className='flex justify-end'>
                                    <Button
                                        type='button'
                                        variant='outline'
                                        onClick={() => removeAt(spec, onChange, 'hooks', index)}
                                    >
                                        <Trash2 className='mr-2 h-4 w-4' />
                                        {t('admin.dev.plugin_builder.actions.remove')}
                                    </Button>
                                </div>
                            </div>
                        ))}
                    </ListEditor>
                </TabsContent>
                <TabsContent value='mail'>
                    <ListEditor
                        title={t('admin.dev.plugin_builder.architecture.mail')}
                        onAdd={() =>
                            onChange({
                                ...spec,
                                mail_templates: [
                                    ...spec.mail_templates,
                                    {
                                        name: uniqueId(
                                            `${spec.meta.identifier || 'plugin'}_mail`,
                                            spec.mail_templates.map((item) => item.name),
                                        ),
                                        subject: '',
                                        body: '{component:default_header}\n<p></p>\n{component:default_footer}\n',
                                        locked: false,
                                    },
                                ],
                            })
                        }
                    >
                        {spec.mail_templates.map((mail, index) => (
                            <div
                                key={`mail-${index}`}
                                className='fp-arch-card space-y-3'
                                data-testid='plugin-builder-mail'
                            >
                                <div className='grid gap-3 md:grid-cols-2'>
                                    <Field label={t('admin.dev.plugin_builder.fields.name')}>
                                        <Input
                                            value={mail.name}
                                            onChange={(e) =>
                                                updateList(spec, onChange, 'mail_templates', index, {
                                                    ...mail,
                                                    name: e.target.value,
                                                })
                                            }
                                        />
                                    </Field>
                                    <Field label={t('admin.dev.plugin_builder.fields.subject')}>
                                        <Input
                                            value={mail.subject}
                                            onChange={(e) =>
                                                updateList(spec, onChange, 'mail_templates', index, {
                                                    ...mail,
                                                    subject: e.target.value,
                                                })
                                            }
                                        />
                                    </Field>
                                </div>
                                <Field label={t('admin.dev.plugin_builder.fields.body')}>
                                    <Textarea
                                        className='min-h-40 font-mono text-sm'
                                        value={mail.body}
                                        onChange={(e) =>
                                            updateList(spec, onChange, 'mail_templates', index, {
                                                ...mail,
                                                body: e.target.value,
                                            })
                                        }
                                    />
                                </Field>
                                <div className='flex items-center justify-between'>
                                    <label className='flex items-center gap-2 text-sm'>
                                        <Switch
                                            checked={mail.locked}
                                            onCheckedChange={(checked) =>
                                                updateList(spec, onChange, 'mail_templates', index, {
                                                    ...mail,
                                                    locked: checked,
                                                })
                                            }
                                        />
                                        {t('admin.dev.plugin_builder.fields.locked')}
                                    </label>
                                    <Button
                                        type='button'
                                        variant='outline'
                                        onClick={() => removeAt(spec, onChange, 'mail_templates', index)}
                                    >
                                        <Trash2 className='mr-2 h-4 w-4' />
                                        {t('admin.dev.plugin_builder.actions.remove')}
                                    </Button>
                                </div>
                            </div>
                        ))}
                    </ListEditor>
                </TabsContent>
                <TabsContent value='assets'>
                    <div className='fp-surface space-y-4 rounded-lg border p-4' data-testid='plugin-builder-assets'>
                        <Field label={t('admin.dev.plugin_builder.fields.css')}>
                            <Textarea
                                className='min-h-40 font-mono text-sm'
                                value={spec.assets.css}
                                onChange={(e) => onChange({ ...spec, assets: { ...spec.assets, css: e.target.value } })}
                                data-testid='plugin-builder-assets-css'
                            />
                        </Field>
                        <Field label={t('admin.dev.plugin_builder.fields.js')}>
                            <Textarea
                                className='min-h-40 font-mono text-sm'
                                value={spec.assets.js}
                                onChange={(e) => onChange({ ...spec, assets: { ...spec.assets, js: e.target.value } })}
                                data-testid='plugin-builder-assets-js'
                            />
                        </Field>
                    </div>
                </TabsContent>

                <TabsContent value='frontend' className='mt-0 space-y-4'>
                    <div className='fp-arch-panel space-y-4' data-testid='plugin-builder-frontend'>
                        <Field label={t('admin.dev.plugin_builder.fields.frontend_mode')}>
                            <Select
                                value={spec.frontend?.mode ?? 'html'}
                                onChange={(e) =>
                                    onChange({
                                        ...spec,
                                        frontend: { mode: e.target.value === 'react' ? 'react' : 'html' },
                                    })
                                }
                            >
                                <option value='html'>HTML blocks</option>
                                <option value='react'>React / Vite app</option>
                            </Select>
                        </Field>
                        <p className='text-muted-foreground text-xs'>
                            {t('admin.dev.plugin_builder.fields.frontend_mode_hint')}
                        </p>
                    </div>
                    <div className='fp-arch-panel space-y-4' data-testid='plugin-builder-theme'>
                        <div className='fp-arch-panel__title'>{t('admin.dev.plugin_builder.architecture.theme')}</div>
                        <div className='flex items-center justify-between gap-3'>
                            <Label>{t('admin.dev.plugin_builder.fields.theme_enabled')}</Label>
                            <Switch
                                checked={Boolean(spec.theme?.enabled)}
                                onCheckedChange={(checked) =>
                                    onChange({ ...spec, theme: { ...spec.theme, enabled: checked } })
                                }
                            />
                        </div>
                        <Field label={t('admin.dev.plugin_builder.fields.theme_name')}>
                            <Input
                                value={spec.theme?.name ?? ''}
                                onChange={(e) => onChange({ ...spec, theme: { ...spec.theme, name: e.target.value } })}
                            />
                        </Field>
                        <Field label={t('admin.dev.plugin_builder.fields.theme_tokens')}>
                            <Textarea
                                className='min-h-32 font-mono text-sm'
                                value={spec.theme?.tokens_json ?? ''}
                                onChange={(e) =>
                                    onChange({ ...spec, theme: { ...spec.theme, tokens_json: e.target.value } })
                                }
                                placeholder='{ "light": { "primary": "199 89% 48%" }, "dark": { ... } }'
                            />
                        </Field>
                        <Field label={t('admin.dev.plugin_builder.fields.theme_css')}>
                            <Textarea
                                className='min-h-24 font-mono text-sm'
                                value={spec.theme?.css ?? ''}
                                onChange={(e) => onChange({ ...spec, theme: { ...spec.theme, css: e.target.value } })}
                            />
                        </Field>
                        <div className='flex items-center justify-between gap-3'>
                            <Label>{t('admin.dev.plugin_builder.fields.ui_pack_enabled')}</Label>
                            <Switch
                                checked={Boolean(spec.ui_pack?.enabled)}
                                onCheckedChange={(checked) =>
                                    onChange({ ...spec, ui_pack: { ...spec.ui_pack, enabled: checked } })
                                }
                            />
                        </div>
                        <Field label={t('admin.dev.plugin_builder.fields.ui_pack_overrides')}>
                            <Textarea
                                className='min-h-24 font-mono text-sm'
                                value={spec.ui_pack?.overrides_json ?? ''}
                                onChange={(e) =>
                                    onChange({ ...spec, ui_pack: { ...spec.ui_pack, overrides_json: e.target.value } })
                                }
                            />
                        </Field>
                    </div>
                </TabsContent>

                <TabsContent value='middleware'>
                    <ListEditor
                        title={t('admin.dev.plugin_builder.architecture.middleware')}
                        onAdd={() =>
                            onChange({
                                ...spec,
                                middleware: [
                                    ...(spec.middleware ?? []),
                                    {
                                        id: uniqueId(
                                            'mw',
                                            (spec.middleware ?? []).map((item) => item.id),
                                        ),
                                        class_name: '',
                                        code: 'return $next($request);',
                                    },
                                ],
                            })
                        }
                    >
                        {(spec.middleware ?? []).map((item, index) => (
                            <div key={`mw-${index}`} className='fp-arch-card space-y-3'>
                                <div className='flex justify-end'>
                                    <button
                                        type='button'
                                        className='fp-builder-toolbtn fp-builder-toolbtn--ghost'
                                        aria-label={t('admin.dev.plugin_builder.actions.remove')}
                                        onClick={() => removeAt(spec, onChange, 'middleware', index)}
                                    >
                                        <Trash2 className='h-3.5 w-3.5' />
                                    </button>
                                </div>
                                <Field label={t('admin.dev.plugin_builder.fields.id')}>
                                    <Input
                                        value={item.id}
                                        onChange={(e) =>
                                            updateList(spec, onChange, 'middleware', index, {
                                                ...item,
                                                id: e.target.value,
                                            })
                                        }
                                    />
                                </Field>
                                <Field label={t('admin.dev.plugin_builder.fields.class_name')}>
                                    <Input
                                        value={item.class_name}
                                        onChange={(e) =>
                                            updateList(spec, onChange, 'middleware', index, {
                                                ...item,
                                                class_name: e.target.value,
                                            })
                                        }
                                    />
                                </Field>
                                <Field label={t('admin.dev.plugin_builder.fields.code')}>
                                    <Textarea
                                        className='min-h-28 font-mono text-sm'
                                        value={item.code}
                                        onChange={(e) =>
                                            updateList(spec, onChange, 'middleware', index, {
                                                ...item,
                                                code: e.target.value,
                                            })
                                        }
                                    />
                                </Field>
                            </div>
                        ))}
                    </ListEditor>
                </TabsContent>

                <TabsContent value='commands'>
                    <ListEditor
                        title={t('admin.dev.plugin_builder.architecture.commands')}
                        onAdd={() =>
                            onChange({
                                ...spec,
                                commands: [
                                    ...(spec.commands ?? []),
                                    {
                                        id: uniqueId(
                                            'cmd',
                                            (spec.commands ?? []).map((item) => item.id),
                                        ),
                                        name: 'mystudio',
                                        description: '',
                                        action: 'custom',
                                        code: '',
                                        graph_id: '',
                                    },
                                ],
                            })
                        }
                    >
                        {(spec.commands ?? []).map((item, index) => (
                            <div key={`cmd-${index}`} className='fp-arch-card space-y-3'>
                                <div className='flex justify-end'>
                                    <Button
                                        aria-label={t('common.delete')}
                                        type='button'
                                        size='sm'
                                        variant='ghost'
                                        onClick={() => removeAt(spec, onChange, 'commands', index)}
                                    >
                                        <Trash2 className='h-3.5 w-3.5' />
                                    </Button>
                                </div>
                                <div className='grid gap-3 md:grid-cols-2'>
                                    <Field label={t('admin.dev.plugin_builder.fields.id')}>
                                        <Input
                                            value={item.id}
                                            onChange={(e) =>
                                                updateList(spec, onChange, 'commands', index, {
                                                    ...item,
                                                    id: e.target.value,
                                                })
                                            }
                                        />
                                    </Field>
                                    <Field label={t('admin.dev.plugin_builder.fields.name')}>
                                        <Input
                                            value={item.name}
                                            onChange={(e) =>
                                                updateList(spec, onChange, 'commands', index, {
                                                    ...item,
                                                    name: e.target.value,
                                                })
                                            }
                                        />
                                    </Field>
                                </div>
                                <Field label={t('admin.dev.plugin_builder.fields.description')}>
                                    <Input
                                        value={item.description}
                                        onChange={(e) =>
                                            updateList(spec, onChange, 'commands', index, {
                                                ...item,
                                                description: e.target.value,
                                            })
                                        }
                                    />
                                </Field>
                                <Field label={t('admin.dev.plugin_builder.fields.action')}>
                                    <Select
                                        value={item.action || 'custom'}
                                        onChange={(e) =>
                                            updateList(spec, onChange, 'commands', index, {
                                                ...item,
                                                action: e.target.value,
                                                code:
                                                    e.target.value === 'custom' && item.code === ''
                                                        ? "// $app = \\App\\Cli\\App::getInstance();\n// $app->send('&aHello');\n"
                                                        : item.code,
                                            })
                                        }
                                    >
                                        <option value='custom'>
                                            {t('admin.dev.plugin_builder.fields.action_custom')}
                                        </option>
                                        <option value='graph'>
                                            {t('admin.dev.plugin_builder.fields.action_graph')}
                                        </option>
                                    </Select>
                                </Field>
                                {(item.action || 'custom') === 'custom' && (
                                    <Field label={t('admin.dev.plugin_builder.fields.code')}>
                                        <Textarea
                                            className='min-h-28 font-mono text-sm'
                                            value={item.code}
                                            onChange={(e) =>
                                                updateList(spec, onChange, 'commands', index, {
                                                    ...item,
                                                    code: e.target.value,
                                                })
                                            }
                                        />
                                    </Field>
                                )}
                                {item.action === 'graph' && (
                                    <div className='space-y-2'>
                                        <Field label={t('admin.dev.plugin_builder.fields.graph')}>
                                            <GraphPicker
                                                graphs={spec.graphs ?? []}
                                                value={item.graph_id ?? ''}
                                                onChange={(graph_id) =>
                                                    updateList(spec, onChange, 'commands', index, { ...item, graph_id })
                                                }
                                            />
                                        </Field>
                                        <Button
                                            type='button'
                                            size='sm'
                                            variant='outline'
                                            onClick={() => {
                                                const graphId = newGraphId(spec.graphs ?? []);
                                                const graph = emptyCliLogicGraph(
                                                    graphId,
                                                    item.id ? `CLI ${item.id}` : 'CLI command',
                                                );
                                                onChange({
                                                    ...spec,
                                                    graphs: [...(spec.graphs ?? []), graph],
                                                    commands: (spec.commands ?? []).map((cmd, i) =>
                                                        i === index
                                                            ? { ...cmd, action: 'graph', graph_id: graphId }
                                                            : cmd,
                                                    ),
                                                });
                                            }}
                                        >
                                            {t('admin.dev.plugin_builder.actions.create_cli_graph')}
                                        </Button>
                                        <p className='text-muted-foreground text-xs'>
                                            {t('admin.dev.plugin_builder.fields.cli_fuse_hint', {
                                                id: item.id || 'command_id',
                                            })}
                                        </p>
                                    </div>
                                )}
                            </div>
                        ))}
                    </ListEditor>
                </TabsContent>

                <TabsContent value='power'>
                    <ListEditor
                        title={t('admin.dev.plugin_builder.architecture.power_actions')}
                        onAdd={() =>
                            onChange({
                                ...spec,
                                power_actions: [
                                    ...(spec.power_actions ?? []),
                                    {
                                        id: uniqueId(
                                            'pwr',
                                            (spec.power_actions ?? []).map((item) => item.id),
                                        ),
                                        target: 'fp:server:power',
                                        cancel_message: 'Kill this server?',
                                        when: 'kill',
                                    },
                                ],
                            })
                        }
                    >
                        {(spec.power_actions ?? []).map((item, index) => (
                            <div key={`pwr-${index}`} className='fp-arch-card space-y-3'>
                                <div className='flex justify-end'>
                                    <Button
                                        aria-label={t('common.delete')}
                                        type='button'
                                        size='sm'
                                        variant='ghost'
                                        onClick={() => removeAt(spec, onChange, 'power_actions', index)}
                                    >
                                        <Trash2 className='h-3.5 w-3.5' />
                                    </Button>
                                </div>
                                <div className='grid gap-3 md:grid-cols-2'>
                                    <Field label={t('admin.dev.plugin_builder.fields.id')}>
                                        <Input
                                            value={item.id}
                                            onChange={(e) =>
                                                updateList(spec, onChange, 'power_actions', index, {
                                                    ...item,
                                                    id: e.target.value,
                                                })
                                            }
                                        />
                                    </Field>
                                    <Field label={t('admin.dev.plugin_builder.fields.target')}>
                                        <Select
                                            value={item.target}
                                            onChange={(e) =>
                                                updateList(spec, onChange, 'power_actions', index, {
                                                    ...item,
                                                    target: e.target.value,
                                                })
                                            }
                                        >
                                            {(catalog?.hook_targets ?? [])
                                                .filter((target) => target.kind === 'action')
                                                .map((target) => (
                                                    <option key={target.id} value={target.id}>
                                                        {target.id}
                                                    </option>
                                                ))}
                                        </Select>
                                    </Field>
                                    <Field label={t('admin.dev.plugin_builder.fields.when')}>
                                        <Input
                                            value={item.when}
                                            onChange={(e) =>
                                                updateList(spec, onChange, 'power_actions', index, {
                                                    ...item,
                                                    when: e.target.value,
                                                })
                                            }
                                        />
                                    </Field>
                                    <Field label={t('admin.dev.plugin_builder.fields.cancel_message')}>
                                        <Input
                                            value={item.cancel_message}
                                            onChange={(e) =>
                                                updateList(spec, onChange, 'power_actions', index, {
                                                    ...item,
                                                    cancel_message: e.target.value,
                                                })
                                            }
                                        />
                                    </Field>
                                </div>
                            </div>
                        ))}
                    </ListEditor>
                </TabsContent>
            </div>
        </Tabs>
    );
}

function Field({ label, hint, children }: { label: string; hint?: string; children: React.ReactNode }) {
    return (
        <div className='space-y-1'>
            <Label className='text-xs font-medium text-[var(--fpb-faint,#5c5c68)]'>{label}</Label>
            {hint ? <p className='text-muted-foreground text-xs leading-snug'>{hint}</p> : null}
            {children}
        </div>
    );
}

function ListEditor({
    title,
    description,
    onAdd,
    addLabel,
    children,
    empty,
}: {
    title: string;
    description?: string;
    onAdd: () => void;
    addLabel?: string;
    children: React.ReactNode;
    empty?: React.ReactNode;
}) {
    const { t } = useTranslation();
    const hasItems = Children.toArray(children).some(Boolean);
    return (
        <div className='fp-arch-section'>
            <div className='fp-arch-section__head'>
                <div className='min-w-0 space-y-0.5'>
                    <h3 className='fp-arch-section__title'>{title}</h3>
                    {description ? <p className='fp-arch-section__hint'>{description}</p> : null}
                </div>
                <button type='button' className='fp-builder-toolbtn' onClick={onAdd}>
                    <Plus className='h-3.5 w-3.5' />
                    {addLabel ?? t('admin.dev.plugin_builder.actions.add')}
                </button>
            </div>
            <div className='fp-arch-section__body'>{hasItems ? children : empty}</div>
        </div>
    );
}

function humanizeCamel(value: string): string {
    return value
        .replace(/^on/, '')
        .replace(/([a-z0-9])([A-Z])/g, '$1 $2')
        .replace(/[_.:-]+/g, ' ')
        .replace(/\s+/g, ' ')
        .trim()
        .replace(/^\w/, (char) => char.toUpperCase());
}

function friendlyEventGroup(group?: string): string {
    if (!group) return 'Panel';
    return group.replace(/Event$/i, '').replace(/([a-z0-9])([A-Z])/g, '$1 $2');
}

function friendlyEventLabel(item: { id: string; label?: string; name?: string; group?: string }): string {
    const method = item.label?.match(/::(\w+)\(\)/)?.[1];
    if (method) return humanizeCamel(method);
    if (item.id.startsWith('featherpanel:')) {
        return humanizeCamel(item.id.replace(/^featherpanel:/, ''));
    }
    return item.label ?? item.name ?? humanizeCamel(item.id);
}

function groupCatalogEvents(
    events: { id: string; label?: string; name?: string; group?: string }[],
): { group: string; items: { id: string; label?: string; name?: string; group?: string }[] }[] {
    const map = new Map<string, { id: string; label?: string; name?: string; group?: string }[]>();
    for (const event of events) {
        const key = friendlyEventGroup(event.group);
        const list = map.get(key) ?? [];
        list.push(event);
        map.set(key, list);
    }
    return Array.from(map.entries())
        .sort(([a], [b]) => a.localeCompare(b))
        .map(([group, items]) => ({
            group,
            items: [...items].sort((a, b) => friendlyEventLabel(a).localeCompare(friendlyEventLabel(b))),
        }));
}

function PermissionList({
    title,
    description,
    emptyHint,
    items,
    onChange,
}: {
    title: string;
    description?: string;
    emptyHint?: string;
    items: PermissionField[];
    onChange: (items: PermissionField[]) => void;
}) {
    const { t } = useTranslation();
    return (
        <ListEditor
            title={title}
            description={description}
            empty={emptyHint ? <p className='fp-arch-empty'>{emptyHint}</p> : null}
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
                <div key={`${item.name}-${index}`} className='fp-arch-row'>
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
                    <button
                        type='button'
                        className='fp-builder-toolbtn fp-builder-toolbtn--ghost fp-arch-row__remove'
                        aria-label={t('admin.dev.plugin_builder.actions.remove')}
                        onClick={() => onChange(items.filter((_, i) => i !== index))}
                    >
                        <Trash2 className='h-3.5 w-3.5' />
                    </button>
                </div>
            ))}
        </ListEditor>
    );
}

function GraphPicker({
    graphs,
    value,
    onChange,
}: {
    graphs: LogicGraph[];
    value: string;
    onChange: (id: string) => void;
}) {
    const { t } = useTranslation();
    return (
        <Select value={value} onChange={(e) => onChange(e.target.value)} data-testid='plugin-builder-graph-picker'>
            <option value=''>{t('admin.dev.plugin_builder.fields.choose_graph')}</option>
            {graphs.map((graph) => (
                <option key={graph.id} value={graph.id}>
                    {graph.name || graph.id}
                </option>
            ))}
        </Select>
    );
}

function applyRouteHandler(
    route: RouteField,
    handler: string,
    settings: SettingField[],
    tables: TableField[],
): RouteField {
    const config = { ...route.config };
    const next: RouteField = { ...route, handler, config };
    if (handler === 'json' && (config.json === undefined || config.json === '')) {
        config.json = '{\n  "ok": true\n}';
    }
    if (handler === 'custom' && String(config.code ?? '').trim() === '') {
        config.code = "return \\App\\Helpers\\ApiResponse::success([], 'OK');";
    }
    if (handler === 'console') {
        next.area = 'server';
        if (next.method === 'GET') next.method = 'POST';
        if (String(config.command ?? '').trim() === '') config.command = '{command}';
    }
    if ((handler === 'settings_write' || handler === 'db_insert') && next.method === 'GET') {
        next.method = 'POST';
    }
    if ((handler === 'settings_read' || handler === 'settings_write') && !Array.isArray(config.keys)) {
        config.keys = settings.map((item) => item.name);
    }
    if ((handler === 'db_list' || handler === 'db_insert') && tables[0] && !config.table) {
        config.table = tables[0].name;
        config.limit = 50;
    }
    next.config = config;
    return next;
}

const PUBLIC_BLOCKED_HANDLERS = ['settings_read', 'settings_write', 'console', 'db_insert'];

function RouteCard({
    route,
    catalog,
    graphs,
    settings,
    tables,
    onChange,
    onRemove,
}: {
    route: RouteField;
    catalog: BuilderCatalog | null;
    graphs: LogicGraph[];
    settings: SettingField[];
    tables: TableField[];
    onChange: (route: RouteField) => void;
    onRemove: () => void;
}) {
    const { t } = useTranslation();
    const jsonText =
        typeof route.config.json === 'string'
            ? route.config.json
            : JSON.stringify(route.config.json ?? { ok: true }, null, 2);
    const selectedKeys = Array.isArray(route.config.keys) ? (route.config.keys as string[]) : [];
    return (
        <div className='fp-arch-card space-y-3'>
            <div className='grid gap-3 md:grid-cols-2'>
                <Field label={t('admin.dev.plugin_builder.fields.id')}>
                    <Input value={route.id} onChange={(e) => onChange({ ...route, id: e.target.value })} />
                </Field>
                <Field label={t('admin.dev.plugin_builder.fields.path')}>
                    <Input value={route.path} onChange={(e) => onChange({ ...route, path: e.target.value })} />
                </Field>
                <Field label={t('admin.dev.plugin_builder.fields.area')}>
                    <Select
                        value={route.area}
                        onChange={(e) => {
                            const area = e.target.value;
                            const blocked = area === 'public' && PUBLIC_BLOCKED_HANDLERS.includes(route.handler);
                            onChange(
                                blocked
                                    ? applyRouteHandler({ ...route, area }, 'json', settings, tables)
                                    : { ...route, area },
                            );
                        }}
                    >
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
                    <Select
                        value={route.handler}
                        onChange={(e) => onChange(applyRouteHandler(route, e.target.value, settings, tables))}
                    >
                        {(catalog?.route_handlers ?? []).map((handler) => (
                            <option
                                key={handler.id}
                                value={handler.id}
                                disabled={route.area === 'public' && PUBLIC_BLOCKED_HANDLERS.includes(handler.id)}
                            >
                                {handler.name}
                            </option>
                        ))}
                    </Select>
                </Field>
                {route.area === 'admin' && (
                    <Field label={t('admin.dev.plugin_builder.fields.permission')}>
                        <Input
                            value={route.permission}
                            onChange={(e) => onChange({ ...route, permission: e.target.value })}
                        />
                    </Field>
                )}
                {route.area === 'server' && (
                    <Field label={t('admin.dev.plugin_builder.fields.subuser_permission')}>
                        <Input
                            value={route.subuser_permission}
                            onChange={(e) => onChange({ ...route, subuser_permission: e.target.value })}
                        />
                    </Field>
                )}
            </div>
            {route.handler === 'json' && (
                <Field label={t('admin.dev.plugin_builder.fields.json')}>
                    <Textarea
                        className='font-mono text-xs'
                        rows={6}
                        value={jsonText}
                        onChange={(e) => onChange({ ...route, config: { ...route.config, json: e.target.value } })}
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
            {route.handler === 'graph' && (
                <Field label={t('admin.dev.plugin_builder.fields.graph')}>
                    <GraphPicker
                        graphs={graphs}
                        value={String(route.config.graph_id ?? '')}
                        onChange={(graph_id) => onChange({ ...route, config: { ...route.config, graph_id } })}
                    />
                </Field>
            )}
            {(route.handler === 'settings_read' || route.handler === 'settings_write') && (
                <Field label={t('admin.dev.plugin_builder.fields.keys')}>
                    <div className='flex flex-wrap gap-2'>
                        {settings.length === 0 && (
                            <p className='text-muted-foreground text-xs'>
                                {t('admin.dev.plugin_builder.fields.no_setting')}
                            </p>
                        )}
                        {settings.map((setting) => {
                            const checked = selectedKeys.includes(setting.name);
                            return (
                                <label
                                    key={setting.name}
                                    className='fp-surface-inset flex items-center gap-2 rounded-lg border px-3 py-1.5 text-sm'
                                >
                                    <input
                                        type='checkbox'
                                        checked={checked}
                                        onChange={(e) => {
                                            const keys = e.target.checked
                                                ? [...selectedKeys, setting.name]
                                                : selectedKeys.filter((item) => item !== setting.name);
                                            onChange({ ...route, config: { ...route.config, keys } });
                                        }}
                                    />
                                    {setting.display_name || setting.name}
                                </label>
                            );
                        })}
                    </div>
                </Field>
            )}
            {route.handler === 'console' && (
                <Field label={t('admin.dev.plugin_builder.fields.command')}>
                    <Input
                        value={String(route.config.command ?? '')}
                        onChange={(e) => onChange({ ...route, config: { ...route.config, command: e.target.value } })}
                    />
                </Field>
            )}
            {(route.handler === 'db_list' || route.handler === 'db_insert') && (
                <div className='grid gap-3 md:grid-cols-2'>
                    <Field label={t('admin.dev.plugin_builder.fields.table')}>
                        <Select
                            value={String(route.config.table ?? '')}
                            onChange={(e) => onChange({ ...route, config: { ...route.config, table: e.target.value } })}
                        >
                            <option value=''>{t('admin.dev.plugin_builder.fields.empty')}</option>
                            {tables.map((table) => (
                                <option key={table.name} value={table.name}>
                                    {table.name}
                                </option>
                            ))}
                        </Select>
                    </Field>
                    {route.handler === 'db_list' && (
                        <Field label={t('admin.dev.plugin_builder.fields.limit')}>
                            <Input
                                type='number'
                                min={1}
                                max={500}
                                value={Number(route.config.limit ?? 50)}
                                onChange={(e) =>
                                    onChange({
                                        ...route,
                                        config: { ...route.config, limit: Number(e.target.value) || 50 },
                                    })
                                }
                            />
                        </Field>
                    )}
                </div>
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
        <div className='fp-arch-card space-y-3'>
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
                            aria-label={t('common.delete')}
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
                                {
                                    name: uniqueId(
                                        'value',
                                        table.columns.map((item) => item.name),
                                    ),
                                    type: 'varchar',
                                    length: 191,
                                    nullable: true,
                                },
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

function findCatalogEventId(catalog: BuilderCatalog | null, id: string): string | null {
    return (catalog?.events ?? []).some((item) => item.id === id) ? id : null;
}

function EventListenerCard({
    event,
    index,
    spec,
    catalog,
    onChange,
}: {
    event: EventField;
    index: number;
    spec: PluginSpec;
    catalog: BuilderCatalog | null;
    onChange: (spec: PluginSpec) => void;
}) {
    const { t } = useTranslation();
    const selected =
        (catalog?.events ?? []).find((item) => item.id === event.event) ??
        (spec.custom_events ?? []).find((item) => item.id === event.event);
    const selectedLabel = selected
        ? 'label' in selected && selected.label && !String(selected.label).includes('::')
            ? String(selected.label)
            : friendlyEventLabel(selected as CatalogItem)
        : event.event;

    return (
        <div className='fp-surface space-y-4 rounded-lg border p-4' data-testid='plugin-builder-listener-card'>
            <div className='flex items-start justify-between gap-3'>
                <div className='min-w-0'>
                    <p className='text-muted-foreground text-xs font-medium'>
                        {t('admin.dev.plugin_builder.architecture.listener_card')}
                    </p>
                    <p className='text-foreground truncate text-sm font-semibold'>{selectedLabel}</p>
                </div>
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

            <div className='grid gap-4'>
                <div className='space-y-2 rounded-lg border border-dashed p-3'>
                    <p className='text-xs font-semibold'>1. {t('admin.dev.plugin_builder.architecture.step_when')}</p>
                    <EventPicker
                        value={event.event}
                        catalogEvents={catalog?.events ?? []}
                        customEvents={spec.custom_events ?? []}
                        onChange={(next) => updateList(spec, onChange, 'events', index, { ...event, event: next })}
                    />
                </div>

                <div className='space-y-2 rounded-lg border border-dashed p-3'>
                    <p className='text-xs font-semibold'>2. {t('admin.dev.plugin_builder.architecture.step_how')}</p>
                    <Field
                        label={t('admin.dev.plugin_builder.fields.mode')}
                        hint={t('admin.dev.plugin_builder.fields.mode_hint')}
                    >
                        <Select
                            value={event.mode}
                            onChange={(e) =>
                                updateList(spec, onChange, 'events', index, {
                                    ...event,
                                    mode: e.target.value,
                                })
                            }
                        >
                            <option value='listen'>{t('admin.dev.plugin_builder.fields.mode_listen_easy')}</option>
                            <option value='filter'>{t('admin.dev.plugin_builder.fields.mode_filter_easy')}</option>
                        </Select>
                    </Field>
                </div>

                <div className='space-y-2 rounded-lg border border-dashed p-3'>
                    <p className='text-xs font-semibold'>3. {t('admin.dev.plugin_builder.architecture.step_do')}</p>
                    <Field
                        label={t('admin.dev.plugin_builder.fields.action')}
                        hint={t('admin.dev.plugin_builder.fields.action_hint')}
                    >
                        <Select
                            value={event.action}
                            onChange={(e) =>
                                updateList(spec, onChange, 'events', index, {
                                    ...event,
                                    action: e.target.value,
                                    code:
                                        e.target.value === 'custom' && event.code === ''
                                            ? 'return $value ?? null;'
                                            : event.code,
                                })
                            }
                        >
                            <option value='graph'>{t('admin.dev.plugin_builder.fields.action_graph_easy')}</option>
                            <option value='log'>{t('admin.dev.plugin_builder.fields.action_log_easy')}</option>
                            <option value='custom'>{t('admin.dev.plugin_builder.fields.action_custom_easy')}</option>
                        </Select>
                    </Field>
                    {event.action === 'log' && (
                        <Field label={t('admin.dev.plugin_builder.fields.message')}>
                            <Input
                                value={event.message}
                                placeholder={t('admin.dev.plugin_builder.fields.message_placeholder')}
                                onChange={(e) =>
                                    updateList(spec, onChange, 'events', index, {
                                        ...event,
                                        message: e.target.value,
                                    })
                                }
                            />
                        </Field>
                    )}
                    {event.action === 'custom' && (
                        <Field
                            label={t('admin.dev.plugin_builder.fields.code')}
                            hint={t('admin.dev.plugin_builder.fields.code_hint')}
                        >
                            <Textarea
                                className='font-mono text-xs'
                                rows={6}
                                value={event.code}
                                onChange={(e) =>
                                    updateList(spec, onChange, 'events', index, {
                                        ...event,
                                        code: e.target.value,
                                    })
                                }
                            />
                        </Field>
                    )}
                    {event.action === 'graph' && (
                        <Field
                            label={t('admin.dev.plugin_builder.fields.graph')}
                            hint={t('admin.dev.plugin_builder.fields.graph_hint')}
                        >
                            <GraphPicker
                                graphs={spec.graphs ?? []}
                                value={event.graph_id ?? ''}
                                onChange={(graph_id) =>
                                    updateList(spec, onChange, 'events', index, {
                                        ...event,
                                        graph_id,
                                    })
                                }
                            />
                        </Field>
                    )}
                </div>
            </div>
        </div>
    );
}

function EventPicker({
    value,
    catalogEvents,
    customEvents,
    onChange,
}: {
    value: string;
    catalogEvents: CatalogItem[];
    customEvents: CustomEventField[];
    onChange: (value: string) => void;
}) {
    const { t } = useTranslation();
    const [query, setQuery] = useState('');
    const knownIds = useMemo(
        () => new Set([...customEvents.map((item) => item.id), ...catalogEvents.map((item) => item.id)]),
        [catalogEvents, customEvents],
    );
    const isCustom = value !== '' && !knownIds.has(value);
    const selectValue = isCustom ? '__custom__' : value;
    const grouped = useMemo(() => {
        const q = query.trim().toLowerCase();
        const filtered = catalogEvents.filter((item) => {
            if (!q) return true;
            const hay = `${friendlyEventLabel(item)} ${item.id} ${item.group ?? ''} ${item.label ?? ''}`.toLowerCase();
            return hay.includes(q);
        });
        return groupCatalogEvents(filtered);
    }, [catalogEvents, query]);
    const filteredCustom = useMemo(() => {
        const q = query.trim().toLowerCase();
        return customEvents.filter((item) => {
            if (!q) return true;
            return `${item.label} ${item.id} ${item.description}`.toLowerCase().includes(q);
        });
    }, [customEvents, query]);

    return (
        <div className='space-y-2'>
            <Input
                value={query}
                onChange={(e) => setQuery(e.target.value)}
                placeholder={t('admin.dev.plugin_builder.architecture.event_search')}
                data-testid='plugin-builder-event-search'
            />
            <Select
                value={selectValue}
                onChange={(e) => {
                    const next = e.target.value;
                    onChange(
                        next === '__custom__' ? (value && !knownIds.has(value) ? value : 'plugin.my-event') : next,
                    );
                }}
                data-testid='plugin-builder-listener-event'
            >
                {filteredCustom.length > 0 ? (
                    <optgroup label={t('admin.dev.plugin_builder.architecture.custom_events')}>
                        {filteredCustom.map((item) => (
                            <option key={item.id} value={item.id}>
                                {item.label || item.id}
                            </option>
                        ))}
                    </optgroup>
                ) : null}
                {grouped.map((group) => (
                    <optgroup key={group.group} label={group.group}>
                        {group.items.map((item) => (
                            <option key={item.id} value={item.id}>
                                {friendlyEventLabel(item)}
                            </option>
                        ))}
                    </optgroup>
                ))}
                <option value='__custom__'>{t('admin.dev.plugin_builder.fields.custom_event_id')}</option>
            </Select>
            {selectValue === '__custom__' ? (
                <Input value={value} placeholder='plugin.my-event' onChange={(e) => onChange(e.target.value)} />
            ) : (
                <p className='text-muted-foreground text-xs'>
                    {t('admin.dev.plugin_builder.architecture.event_selected_hint', {
                        event: friendlyEventLabel(
                            catalogEvents.find((item) => item.id === value) ??
                                customEvents.find((item) => item.id === value) ?? { id: value },
                        ),
                    })}
                </p>
            )}
        </div>
    );
}

function updateList<
    K extends
        | 'settings'
        | 'routes'
        | 'events'
        | 'custom_events'
        | 'crons'
        | 'tables'
        | 'hooks'
        | 'mail_templates'
        | 'middleware'
        | 'commands'
        | 'power_actions',
>(spec: PluginSpec, onChange: (spec: PluginSpec) => void, key: K, index: number, item: PluginSpec[K][number]): void {
    const list = [...(spec[key] ?? [])] as PluginSpec[K];
    list[index] = item as PluginSpec[K][number];
    onChange({ ...spec, [key]: list });
}

function removeAt<
    K extends
        | 'settings'
        | 'routes'
        | 'events'
        | 'custom_events'
        | 'crons'
        | 'tables'
        | 'hooks'
        | 'mail_templates'
        | 'middleware'
        | 'commands'
        | 'power_actions',
>(spec: PluginSpec, onChange: (spec: PluginSpec) => void, key: K, index: number): void {
    onChange({ ...spec, [key]: (spec[key] ?? []).filter((_, i) => i !== index) });
}
