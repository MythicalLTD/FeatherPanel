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

import { useEffect, useMemo, useState } from 'react';
import { Plus, Trash2, Workflow } from 'lucide-react';
import { useTranslation } from '@/contexts/TranslationContext';
import { cn } from '@/lib/utils';
import type { BuilderCatalog, EventField, PluginSpec } from '@/lib/plugin-builder';
import { uniqueId } from '@/lib/plugin-builder';
import { emptyEventLogicGraph, newGraphId } from '@/lib/plugin-builder-graph';
import { LogicCanvas } from './LogicCanvas';
import './builder-studio.css';

const QUICK_EVENTS = [
    { id: 'featherpanel:server:created', labelKey: 'admin.dev.plugin_builder.architecture.quick_server_created' },
    { id: 'featherpanel:server:power:action', labelKey: 'admin.dev.plugin_builder.architecture.quick_server_power' },
    { id: 'featherpanel:server:delete', labelKey: 'admin.dev.plugin_builder.architecture.quick_server_deleted' },
    { id: 'featherpanel:user:created', labelKey: 'admin.dev.plugin_builder.architecture.quick_user_created' },
] as const;

interface EventsBoardProps {
    spec: PluginSpec;
    catalog: BuilderCatalog | null;
    onChange: (spec: PluginSpec) => void;
}

export function EventsBoard({ spec, catalog, onChange }: EventsBoardProps) {
    const { t } = useTranslation();
    const listeners = useMemo(() => spec.events ?? [], [spec.events]);
    const [selectedId, setSelectedId] = useState(listeners[0]?.id ?? '');

    useEffect(() => {
        if (listeners.some((item) => item.id === selectedId)) return;
        setSelectedId(listeners[0]?.id ?? '');
    }, [listeners, selectedId]);

    const selected = useMemo(
        () => listeners.find((item) => item.id === selectedId) ?? listeners[0] ?? null,
        [listeners, selectedId],
    );

    const graphId = selected?.action === 'graph' ? (selected.graph_id ?? '') : '';

    const friendly = (eventId: string) => {
        const hit = (catalog?.events ?? []).find((item) => item.id === eventId);
        return hit?.label || hit?.name || eventId;
    };

    const addListener = (eventId: string, label: string) => {
        const graphs = spec.graphs ?? [];
        const id = newGraphId(graphs);
        const graph = emptyEventLogicGraph(id, eventId, label);
        const hookId = uniqueId(
            'hook',
            listeners.map((item) => item.id),
        );
        const hook: EventField = {
            id: hookId,
            event: eventId,
            mode: 'listen',
            action: 'graph',
            message: '',
            code: '',
            graph_id: id,
        };
        onChange({
            ...spec,
            graphs: [...graphs, graph],
            events: [...listeners, hook],
        });
        setSelectedId(hookId);
    };

    const ensureGraph = (listener: EventField) => {
        if (listener.action === 'graph' && listener.graph_id) {
            const exists = (spec.graphs ?? []).some((graph) => graph.id === listener.graph_id);
            if (exists) return;
        }
        const graphs = spec.graphs ?? [];
        const id = newGraphId(graphs);
        const graph = emptyEventLogicGraph(id, listener.event, friendly(listener.event));
        onChange({
            ...spec,
            graphs: [...graphs, graph],
            events: listeners.map((item) =>
                item.id === listener.id ? { ...item, action: 'graph', graph_id: id } : item,
            ),
        });
    };

    const removeListener = (id: string) => {
        const target = listeners.find((item) => item.id === id);
        const nextEvents = listeners.filter((item) => item.id !== id);
        let nextGraphs = spec.graphs ?? [];
        if (target?.graph_id) {
            const stillUsed = nextEvents.some((item) => item.graph_id === target.graph_id);
            if (!stillUsed) {
                nextGraphs = nextGraphs.filter((graph) => graph.id !== target.graph_id);
            }
        }
        onChange({ ...spec, events: nextEvents, graphs: nextGraphs });
        if (selectedId === id) setSelectedId(nextEvents[0]?.id ?? '');
    };

    return (
        <div className='fp-builder-events' data-testid='builder-studio-events'>
            <div className='fp-builder-events__list'>
                <div className='fp-builder-browser__toolbar'>
                    <span className='fp-builder-browser__title'>{t('admin.builder.stages.events')}</span>
                    <button
                        type='button'
                        className='fp-builder-toolbtn'
                        onClick={() =>
                            addListener(
                                catalog?.events[0]?.id ?? 'featherpanel:server:created',
                                t('admin.dev.plugin_builder.architecture.listener_card'),
                            )
                        }
                        data-testid='builder-studio-events-add'
                    >
                        <Plus className='h-3.5 w-3.5' />
                        {t('admin.dev.plugin_builder.actions.add_listener')}
                    </button>
                </div>

                <div className='fp-builder-events__quick'>
                    {QUICK_EVENTS.map((preset) => {
                        if (!(catalog?.events ?? []).some((item) => item.id === preset.id)) return null;
                        return (
                            <button
                                key={preset.id}
                                type='button'
                                className='fp-builder-toolbtn'
                                onClick={() => addListener(preset.id, t(preset.labelKey))}
                            >
                                <Plus className='h-3 w-3' />
                                {t(preset.labelKey)}
                            </button>
                        );
                    })}
                </div>

                {listeners.length === 0 ? (
                    <div className='fp-builder-empty'>
                        <p>{t('admin.dev.plugin_builder.architecture.event_listeners_empty')}</p>
                    </div>
                ) : (
                    <ul className='fp-builder-events__rows'>
                        {listeners.map((listener) => (
                            <li key={listener.id}>
                                <button
                                    type='button'
                                    className={cn(
                                        'fp-builder-events__row',
                                        selected?.id === listener.id && 'is-selected',
                                    )}
                                    onClick={() => {
                                        setSelectedId(listener.id);
                                        ensureGraph(listener);
                                    }}
                                    data-testid={`builder-studio-event-${listener.id}`}
                                >
                                    <Workflow className='h-3.5 w-3.5 shrink-0 opacity-70' />
                                    <span className='min-w-0 flex-1 truncate'>{friendly(listener.event)}</span>
                                    <span className='fp-builder-muted shrink-0 text-[10px] uppercase'>
                                        {listener.action || 'listen'}
                                    </span>
                                </button>
                                <button
                                    type='button'
                                    className='fp-builder-toolbtn fp-builder-toolbtn--danger'
                                    title={t('admin.dev.plugin_builder.actions.remove')}
                                    onClick={() => removeListener(listener.id)}
                                >
                                    <Trash2 className='h-3.5 w-3.5' />
                                </button>
                            </li>
                        ))}
                    </ul>
                )}
            </div>

            <div className='fp-builder-events__board'>
                {selected && graphId ? (
                    <LogicCanvas
                        key={graphId}
                        spec={spec}
                        catalog={catalog}
                        onChange={onChange}
                        activeGraphId={graphId}
                        hideGraphChrome
                    />
                ) : selected ? (
                    <div className='fp-builder-empty'>
                        <p>{t('admin.builder.events.open_board')}</p>
                        <button
                            type='button'
                            className='fp-builder-toolbtn fp-builder-toolbtn--accent'
                            onClick={() => ensureGraph(selected)}
                        >
                            <Workflow className='h-3.5 w-3.5' />
                            {t('admin.builder.events.create_board')}
                        </button>
                    </div>
                ) : (
                    <div className='fp-builder-empty'>
                        <p>{t('admin.builder.events.pick_listener')}</p>
                    </div>
                )}
            </div>
        </div>
    );
}
