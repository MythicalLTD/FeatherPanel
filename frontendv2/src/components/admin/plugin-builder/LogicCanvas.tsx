'use client';

/*
 * This file is part of FeatherPanel.
 *
 * Copyright (C) 2025 MythicalSystems Studios
 * Copyright (C) 2025 FeatherPanel Contributors
 * Copyright (C) 2025 Cassian Gherman (aka NaysKutzu)
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as published
 * by the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * See the LICENSE file or <https://www.gnu.org/licenses/>.
 */

import { useCallback, useEffect, useMemo, useRef, useState, type DragEvent } from 'react';
import { createPortal } from 'react-dom';
import {
    Background,
    Controls,
    MiniMap,
    ReactFlow,
    ReactFlowProvider,
    Handle,
    Position,
    addEdge,
    useEdgesState,
    useNodesState,
    useReactFlow,
    type Connection,
    type Edge,
    type Node,
    type NodeProps,
    type Viewport,
} from '@xyflow/react';
import '@xyflow/react/dist/style.css';
import axios from 'axios';
import { useTranslation } from '@/contexts/TranslationContext';
import { getApiErrorMessage } from '@/lib/api-errors';
import { Maximize2, Minimize2 } from 'lucide-react';
import { Button } from '@/components/featherui/Button';
import { Input } from '@/components/featherui/Input';
import { cn } from '@/lib/utils';
import type { BuilderCatalog, GraphNodeCatalogItem, LogicGraph, PluginSpec } from '@/lib/plugin-builder';
import { uniqueId } from '@/lib/plugin-builder';
import {
    catalogById,
    cloneSelection,
    emptyEventLogicGraph,
    emptyLogicGraph,
    execOutHandles,
    isExecHandle,
    newGraphId,
    newNodeId,
} from '@/lib/plugin-builder-graph';

type FlowNodeData = {
    typeName: string;
    group: string;
    nodeType: string;
    fields: Record<string, unknown>;
    execIn: boolean;
    execOut: string[];
    dataIn: string[];
    dataOut: string[];
};
type FlowNode = Node<FlowNodeData>;
type FlowEdge = Edge;

function pinMeta(
    item: GraphNodeCatalogItem | undefined,
    fields: Record<string, unknown>,
): Pick<FlowNodeData, 'execIn' | 'execOut' | 'dataIn' | 'dataOut'> {
    return {
        execIn: item?.exec_in ?? false,
        execOut: execOutHandles(item, fields),
        dataIn: item?.data_in ?? [],
        dataOut: item?.data_out ?? [],
    };
}

interface LogicCanvasProps {
    spec: PluginSpec;
    catalog: BuilderCatalog | null;
    onChange: (spec: PluginSpec) => void;
    /** Force which graph is open (Events board). */
    activeGraphId?: string | null;
    /** Hide quick-starts + graph tabs when embedded under Events. */
    hideGraphChrome?: boolean;
}

export function LogicCanvas({
    spec,
    catalog,
    onChange,
    activeGraphId = null,
    hideGraphChrome = false,
}: LogicCanvasProps) {
    const { t } = useTranslation();
    const graphs = useMemo(() => spec.graphs ?? [], [spec.graphs]);
    const [activeId, setActiveId] = useState(activeGraphId || graphs[0]?.id || '');
    const active = graphs.find((graph) => graph.id === activeId) ?? graphs[0] ?? null;

    useEffect(() => {
        if (activeGraphId && graphs.some((graph) => graph.id === activeGraphId)) {
            setActiveId(activeGraphId);
            return;
        }
        if (active || graphs.length === 0) return;
        setActiveId(graphs[0].id);
    }, [active, activeGraphId, graphs]);

    const addGraph = () => {
        const id = newGraphId(graphs);
        const next = emptyLogicGraph(id, `Graph ${graphs.length + 1}`);
        onChange(syncEventListenersFromGraphs({ ...spec, graphs: [...graphs, next] }));
        setActiveId(id);
    };

    const addEventGraph = (eventId: string, name: string) => {
        const id = newGraphId(graphs);
        const next = emptyEventLogicGraph(id, eventId, name);
        onChange(syncEventListenersFromGraphs({ ...spec, graphs: [...graphs, next] }));
        setActiveId(id);
    };

    const removeGraph = (id: string) => {
        const next = graphs.filter((graph) => graph.id !== id);
        onChange(syncEventListenersFromGraphs({ ...spec, graphs: next }));
        setActiveId(next[0]?.id ?? '');
    };

    const updateGraph = (id: string, patch: Partial<LogicGraph>) => {
        onChange(
            syncEventListenersFromGraphs({
                ...spec,
                graphs: graphs.map((graph) => (graph.id === id ? { ...graph, ...patch } : graph)),
            }),
        );
    };

    return (
        <div
            className={cn('space-y-4', hideGraphChrome && 'h-full min-h-0 space-y-0')}
            data-testid='plugin-builder-logic'
        >
            {!hideGraphChrome ? (
                <>
                    <div className='fp-surface space-y-3 rounded-2xl border p-3'>
                        <div>
                            <p className='text-sm font-semibold'>
                                {t('admin.dev.plugin_builder.logic.board_help_title')}
                            </p>
                            <p className='text-muted-foreground text-xs leading-relaxed'>
                                {t('admin.dev.plugin_builder.logic.board_help_body')}
                            </p>
                        </div>
                        <div className='flex flex-wrap gap-2'>
                            <Button
                                type='button'
                                size='sm'
                                variant='outline'
                                onClick={() =>
                                    addEventGraph(
                                        'featherpanel:server:created',
                                        t('admin.dev.plugin_builder.logic.quick_server_created'),
                                    )
                                }
                                data-testid='plugin-builder-logic-quick-server-created'
                            >
                                {t('admin.dev.plugin_builder.logic.quick_server_created')}
                            </Button>
                            <Button
                                type='button'
                                size='sm'
                                variant='outline'
                                onClick={() =>
                                    addEventGraph(
                                        'featherpanel:server:power:action',
                                        t('admin.dev.plugin_builder.logic.quick_power'),
                                    )
                                }
                                data-testid='plugin-builder-logic-quick-power'
                            >
                                {t('admin.dev.plugin_builder.logic.quick_power')}
                            </Button>
                            <Button
                                type='button'
                                size='sm'
                                variant='outline'
                                onClick={() =>
                                    addEventGraph(
                                        'featherpanel:user:created',
                                        t('admin.dev.plugin_builder.logic.quick_user_created'),
                                    )
                                }
                            >
                                {t('admin.dev.plugin_builder.logic.quick_user_created')}
                            </Button>
                            <Button
                                type='button'
                                size='sm'
                                variant='outline'
                                onClick={addGraph}
                                data-testid='plugin-builder-graph-add'
                            >
                                {t('admin.dev.plugin_builder.logic.add_graph')}
                            </Button>
                        </div>
                    </div>
                    <div className='flex flex-wrap items-center gap-2'>
                        {graphs.map((graph) => (
                            <button
                                key={graph.id}
                                type='button'
                                onClick={() => setActiveId(graph.id)}
                                className={cn(
                                    'border-border rounded-md border px-2.5 py-1 text-xs font-medium',
                                    graph.id === activeId ? 'bg-muted text-foreground' : 'text-muted-foreground',
                                )}
                                data-testid={`plugin-builder-graph-${graph.id}`}
                            >
                                {graph.name || graph.id}
                            </button>
                        ))}
                        {active ? (
                            <Button type='button' size='sm' variant='outline' onClick={() => removeGraph(active.id)}>
                                {t('admin.dev.plugin_builder.actions.remove')}
                            </Button>
                        ) : null}
                    </div>
                </>
            ) : null}
            {active ? (
                <ReactFlowProvider>
                    <GraphEditor
                        key={active.id}
                        spec={spec}
                        graph={active}
                        catalog={catalog}
                        onChange={(patch) => updateGraph(active.id, patch)}
                    />
                </ReactFlowProvider>
            ) : (
                <p className='text-muted-foreground text-sm' data-testid='plugin-builder-logic-empty'>
                    {t('admin.dev.plugin_builder.logic.empty')}
                </p>
            )}
        </div>
    );
}

function syncEventListenersFromGraphs(spec: PluginSpec): PluginSpec {
    const needed: { event: string; graphId: string }[] = [];
    for (const graph of spec.graphs ?? []) {
        for (const node of graph.nodes) {
            if (node.type !== 'panel_event') continue;
            const event = String(node.data?.event ?? '').trim();
            if (!event) continue;
            needed.push({ event, graphId: graph.id });
        }
    }
    if (needed.length === 0) return spec;

    const events = [...(spec.events ?? [])];
    const usedIds = events.map((item) => item.id);
    for (const item of needed) {
        const existingIndex = events.findIndex(
            (listener) => listener.event === item.event && listener.action === 'graph',
        );
        if (existingIndex >= 0) {
            events[existingIndex] = {
                ...events[existingIndex],
                mode: events[existingIndex].mode || 'listen',
                graph_id: item.graphId,
            };
            continue;
        }
        const id = uniqueId('hook', usedIds);
        usedIds.push(id);
        events.push({
            id,
            event: item.event,
            mode: 'listen',
            action: 'graph',
            message: '',
            code: '',
            graph_id: item.graphId,
        });
    }
    return { ...spec, events };
}

function GraphEditor({
    spec,
    graph,
    catalog,
    onChange,
}: {
    spec: PluginSpec;
    graph: LogicGraph;
    catalog: BuilderCatalog | null;
    onChange: (patch: Partial<LogicGraph>) => void;
}) {
    const { t } = useTranslation();
    const catalogMap = useMemo(() => catalogById(catalog?.graph_nodes), [catalog]);
    const [nodes, setNodes, onNodesChange] = useNodesState(toFlowNodes(graph.nodes, catalogMap));
    const [edges, setEdges, onEdgesChange] = useEdgesState(toFlowEdges(graph.edges));
    const [selectedId, setSelectedId] = useState<string | null>(graph.nodes[0]?.id ?? null);
    const [trace, setTrace] = useState<{ id: string; type: string; error?: string | null }[]>([]);
    const [runError, setRunError] = useState<string | null>(null);
    const [running, setRunning] = useState(false);
    const [fullscreen, setFullscreen] = useState(false);
    const history = useRef<{ nodes: LogicGraph['nodes']; edges: LogicGraph['edges'] }[]>([]);
    const historyIndex = useRef(-1);
    const skipPersist = useRef(false);
    const { screenToFlowPosition, fitView } = useReactFlow();

    useEffect(() => {
        if (!fullscreen) return;
        const onKey = (event: KeyboardEvent) => {
            if (event.key === 'Escape') setFullscreen(false);
        };
        window.addEventListener('keydown', onKey);
        const previous = document.body.style.overflow;
        document.body.style.overflow = 'hidden';
        const frame = window.requestAnimationFrame(() => fitView({ padding: 0.15, duration: 200 }));
        return () => {
            window.removeEventListener('keydown', onKey);
            document.body.style.overflow = previous;
            window.cancelAnimationFrame(frame);
        };
    }, [fullscreen, fitView]);

    const persist = useCallback(
        (nextNodes: FlowNode[], nextEdges: FlowEdge[], viewport?: Viewport) => {
            const graphNodes = fromFlowNodes(nextNodes);
            const graphEdges = fromFlowEdges(nextEdges);
            if (!skipPersist.current) {
                history.current = history.current.slice(0, historyIndex.current + 1);
                history.current.push({ nodes: graphNodes, edges: graphEdges });
                historyIndex.current = history.current.length - 1;
            }
            onChange({
                nodes: graphNodes,
                edges: graphEdges,
                viewport: viewport ? { x: viewport.x, y: viewport.y, zoom: viewport.zoom } : graph.viewport,
            });
        },
        [graph.viewport, onChange],
    );

    const onConnect = useCallback(
        (connection: Connection) => {
            if (!connection.source || !connection.target) return;
            const srcExec = isExecHandle(connection.sourceHandle);
            const tgtExec = isExecHandle(connection.targetHandle);
            if (srcExec !== tgtExec) return;
            const next = addEdge(
                {
                    ...connection,
                    id: `e_${connection.source}_${connection.sourceHandle}_${connection.target}_${connection.targetHandle}`,
                    className: srcExec ? 'fp-exec-edge' : 'fp-data-edge',
                },
                edges,
            );
            setEdges(next);
            persist(nodes, next);
        },
        [edges, nodes, persist, setEdges],
    );

    const addNode = (type: string, position: { x: number; y: number }) => {
        const item = catalogMap.get(type);
        const id = newNodeId(fromFlowNodes(nodes));
        const fields: Record<string, unknown> =
            type === 'panel_event'
                ? { event: 'featherpanel:server:created' }
                : type === 'emit_event'
                  ? { event: 'plugin.my-event' }
                  : {};
        const node: FlowNode = {
            id,
            type: 'logic',
            position,
            data: {
                typeName: item?.name ?? type,
                group: item?.group ?? '',
                nodeType: type,
                fields,
                ...pinMeta(item, fields),
            },
        };
        const next = [...nodes, node];
        setNodes(next);
        setSelectedId(id);
        persist(next, edges);
    };

    const onDrop = (event: DragEvent) => {
        event.preventDefault();
        const type = event.dataTransfer.getData('application/fp-graph-node');
        if (!type) return;
        addNode(type, screenToFlowPosition({ x: event.clientX, y: event.clientY }));
    };

    const selected = nodes.find((node) => node.id === selectedId);
    const selectedItem = selected ? catalogMap.get(selected.data.nodeType) : undefined;

    const updateSelectedFields = (fields: Record<string, unknown>) => {
        if (!selected) return;
        const item = catalogMap.get(selected.data.nodeType);
        const next = nodes.map((node) =>
            node.id === selected.id
                ? {
                      ...node,
                      data: {
                          ...node.data,
                          fields,
                          ...pinMeta(item, fields),
                      },
                  }
                : node,
        );
        setNodes(next);
        persist(next, edges);
    };

    const undo = () => {
        if (historyIndex.current <= 0) return;
        historyIndex.current -= 1;
        const snap = history.current[historyIndex.current];
        skipPersist.current = true;
        setNodes(toFlowNodes(snap.nodes, catalogMap));
        setEdges(toFlowEdges(snap.edges));
        onChange({ nodes: snap.nodes, edges: snap.edges });
        skipPersist.current = false;
    };

    const redo = () => {
        if (historyIndex.current >= history.current.length - 1) return;
        historyIndex.current += 1;
        const snap = history.current[historyIndex.current];
        skipPersist.current = true;
        setNodes(toFlowNodes(snap.nodes, catalogMap));
        setEdges(toFlowEdges(snap.edges));
        onChange({ nodes: snap.nodes, edges: snap.edges });
        skipPersist.current = false;
    };

    const copySelected = async () => {
        const selectedIds = nodes.filter((node) => node.selected || node.id === selectedId).map((node) => node.id);
        const payload = cloneSelection(fromFlowNodes(nodes), fromFlowEdges(edges), selectedIds);
        await navigator.clipboard.writeText(JSON.stringify(payload));
    };

    const paste = async () => {
        try {
            const raw = JSON.parse(await navigator.clipboard.readText()) as {
                nodes?: LogicGraph['nodes'];
                edges?: LogicGraph['edges'];
            };
            if (!raw.nodes?.length) return;
            const nextNodes = [...fromFlowNodes(nodes), ...raw.nodes];
            const nextEdges = [...fromFlowEdges(edges), ...(raw.edges ?? [])];
            setNodes(toFlowNodes(nextNodes, catalogMap));
            setEdges(toFlowEdges(nextEdges));
            persist(toFlowNodes(nextNodes, catalogMap), toFlowEdges(nextEdges));
        } catch {
            /* ignore invalid clipboard */
        }
    };

    const run = async () => {
        setRunning(true);
        setRunError(null);
        try {
            const response = await axios.post('/api/admin/plugin-builder/dry-run', {
                spec,
                graph_id: graph.id,
                input: { entry: 'route_request', method: 'GET', path: '/preview', query: { flag: 'yes' } },
            });
            const data = response.data?.data ?? {};
            setTrace(Array.isArray(data.trace) ? data.trace : []);
            setRunError(data.error ?? null);
        } catch (error) {
            setRunError(getApiErrorMessage(error, t, 'admin.dev.plugin_builder.messages.generate_failed'));
            setTrace([]);
        } finally {
            setRunning(false);
        }
    };

    const groups = useMemo(() => {
        const items = catalog?.graph_nodes ?? [];
        const grouped = new Map<string, GraphNodeCatalogItem[]>();
        for (const item of items) {
            const list = grouped.get(item.group) ?? [];
            list.push(item);
            grouped.set(item.group, list);
        }
        return grouped;
    }, [catalog]);

    const shell = (
        <div
            className={cn(
                'grid gap-4',
                fullscreen
                    ? 'bg-background h-full grid-cols-1 md:grid-cols-[240px_minmax(0,1fr)_300px]'
                    : 'xl:grid-cols-[220px_minmax(0,1fr)_260px]',
            )}
        >
            <div
                className={cn(
                    'border-border bg-card/40 space-y-3 overflow-auto rounded-xl border p-3',
                    fullscreen ? 'max-h-none' : 'max-h-[640px]',
                )}
            >
                <div className='flex items-center justify-between gap-2'>
                    <p className='text-sm font-medium'>{t('admin.dev.plugin_builder.logic.palette')}</p>
                    <Button
                        type='button'
                        size='sm'
                        variant='outline'
                        onClick={() => setFullscreen((value) => !value)}
                        data-testid='plugin-builder-logic-fullscreen-toggle'
                    >
                        {fullscreen ? (
                            <Minimize2 className='mr-1.5 h-3.5 w-3.5' />
                        ) : (
                            <Maximize2 className='mr-1.5 h-3.5 w-3.5' />
                        )}
                        {fullscreen
                            ? t('admin.dev.plugin_builder.logic.exit_fullscreen')
                            : t('admin.dev.plugin_builder.logic.fullscreen')}
                    </Button>
                </div>
                <p className='text-muted-foreground text-[11px] leading-snug'>
                    {t('admin.dev.plugin_builder.logic.palette_hint')}
                </p>
                {Array.from(groups.entries()).map(([group, items]) => (
                    <div key={group} className='space-y-1'>
                        <p className='text-muted-foreground text-[11px] font-medium tracking-wide uppercase'>{group}</p>
                        {items.map((item) => (
                            <button
                                key={item.id}
                                type='button'
                                draggable
                                onDragStart={(event) =>
                                    event.dataTransfer.setData('application/fp-graph-node', item.id)
                                }
                                onClick={() =>
                                    addNode(item.id, { x: 120 + nodes.length * 16, y: 80 + nodes.length * 24 })
                                }
                                className='border-border hover:bg-muted/40 w-full rounded-md border px-2 py-1.5 text-left text-xs'
                                data-testid={`plugin-builder-node-${item.id}`}
                            >
                                <span className='text-foreground block font-medium'>{item.name}</span>
                                <span className='text-muted-foreground block'>{item.description}</span>
                            </button>
                        ))}
                    </div>
                ))}
            </div>
            <div
                className={cn(
                    'border-border bg-background overflow-hidden rounded-xl border',
                    fullscreen ? 'h-full min-h-0' : 'h-[640px]',
                )}
                data-testid='plugin-builder-logic-canvas'
                onDragOver={(event) => event.preventDefault()}
                onDrop={onDrop}
            >
                <ReactFlow
                    nodes={nodes}
                    edges={edges}
                    onNodesChange={(changes) => {
                        onNodesChange(changes);
                    }}
                    onEdgesChange={(changes) => {
                        onEdgesChange(changes);
                    }}
                    onConnect={onConnect}
                    onNodeDragStop={() => persist(nodes, edges)}
                    onSelectionChange={({ nodes: selectedNodes }) => setSelectedId(selectedNodes[0]?.id ?? null)}
                    onMoveEnd={(_, viewport) => persist(nodes, edges, viewport)}
                    nodeTypes={nodeTypes}
                    fitView
                    proOptions={{ hideAttribution: true }}
                    className='fp-logic-flow'
                >
                    <Background gap={20} size={1} />
                    <MiniMap pannable zoomable className='!bg-card !border-border' />
                    <Controls showInteractive={false} />
                </ReactFlow>
            </div>
            <div
                className={cn(
                    'border-border bg-card/40 space-y-3 overflow-auto rounded-xl border p-3',
                    fullscreen ? 'max-h-none' : '',
                )}
            >
                <div className='space-y-2'>
                    <label className='text-xs font-medium'>{t('admin.dev.plugin_builder.fields.name')}</label>
                    <Input value={graph.name} onChange={(e) => onChange({ name: e.target.value })} />
                </div>
                <div className='flex flex-wrap gap-2'>
                    <Button type='button' size='sm' variant='outline' onClick={undo}>
                        {t('admin.dev.plugin_builder.logic.undo')}
                    </Button>
                    <Button type='button' size='sm' variant='outline' onClick={redo}>
                        {t('admin.dev.plugin_builder.logic.redo')}
                    </Button>
                    <Button type='button' size='sm' variant='outline' onClick={() => void copySelected()}>
                        {t('admin.dev.plugin_builder.logic.copy')}
                    </Button>
                    <Button type='button' size='sm' variant='outline' onClick={() => void paste()}>
                        {t('admin.dev.plugin_builder.logic.paste')}
                    </Button>
                </div>
                {selected && selectedItem ? (
                    <NodeInspector
                        item={selectedItem}
                        fields={selected.data.fields}
                        graphs={spec.graphs ?? []}
                        customEvents={spec.custom_events ?? []}
                        catalogEvents={catalog?.events ?? []}
                        onChange={updateSelectedFields}
                    />
                ) : (
                    <p className='text-muted-foreground text-xs'>{t('admin.dev.plugin_builder.logic.select_node')}</p>
                )}
                <div className='border-border space-y-2 border-t pt-3'>
                    <Button
                        type='button'
                        size='sm'
                        onClick={() => void run()}
                        disabled={running}
                        data-testid='plugin-builder-logic-run'
                    >
                        {running
                            ? t('admin.dev.plugin_builder.logic.running')
                            : t('admin.dev.plugin_builder.logic.run')}
                    </Button>
                    {runError ? <p className='text-destructive text-xs'>{runError}</p> : null}
                    <ol
                        className='text-muted-foreground max-h-48 space-y-1 overflow-auto text-xs'
                        data-testid='plugin-builder-logic-trace'
                    >
                        {trace.map((step, index) => (
                            <li key={`${step.id}-${index}`}>
                                {index + 1}. {step.type}
                                {step.error ? ` — ${step.error}` : ''}
                            </li>
                        ))}
                    </ol>
                </div>
            </div>
        </div>
    );

    if (fullscreen && typeof document !== 'undefined') {
        return createPortal(
            <div
                className='bg-background fixed inset-0 z-[500] flex flex-col p-3'
                data-testid='plugin-builder-logic-fullscreen'
            >
                <div className='mb-2 flex items-center justify-between gap-2'>
                    <div>
                        <p className='text-sm font-semibold'>{graph.name || graph.id}</p>
                        <p className='text-muted-foreground text-xs'>
                            {t('admin.dev.plugin_builder.logic.fullscreen_hint')}
                        </p>
                    </div>
                    <Button
                        type='button'
                        size='sm'
                        variant='outline'
                        onClick={() => setFullscreen(false)}
                        data-testid='plugin-builder-logic-fullscreen-exit'
                    >
                        <Minimize2 className='mr-1.5 h-3.5 w-3.5' />
                        {t('admin.dev.plugin_builder.logic.exit_fullscreen')}
                    </Button>
                </div>
                <div className='min-h-0 flex-1'>{shell}</div>
            </div>,
            document.body,
        );
    }

    return shell;
}

function NodeInspector({
    item,
    fields,
    graphs,
    customEvents,
    catalogEvents,
    onChange,
}: {
    item: GraphNodeCatalogItem;
    fields: Record<string, unknown>;
    graphs: LogicGraph[];
    customEvents: { id: string; label: string; description?: string }[];
    catalogEvents: { id: string; label?: string; name?: string; group?: string }[];
    onChange: (fields: Record<string, unknown>) => void;
}) {
    const { t } = useTranslation();
    if (item.fields.length === 0) {
        return <p className='text-muted-foreground text-xs'>{item.description}</p>;
    }
    return (
        <div className='space-y-2'>
            <p className='text-sm font-medium'>{item.name}</p>
            {item.id === 'panel_event' ? (
                <p className='text-muted-foreground text-[11px] leading-snug'>
                    {t('admin.dev.plugin_builder.logic.panel_event_hint')}
                </p>
            ) : null}
            {item.fields.map((field) => {
                if (field === 'graph_id' && item.id === 'call_graph') {
                    return (
                        <label key={field} className='block space-y-1 text-xs'>
                            <span className='text-muted-foreground'>
                                {t('admin.dev.plugin_builder.logic.fields.graph_id')}
                            </span>
                            <select
                                className='border-border bg-background w-full rounded-md border px-2 py-1.5 text-xs'
                                value={String(fields.graph_id ?? '')}
                                onChange={(event) => onChange({ ...fields, graph_id: event.target.value })}
                                data-testid='plugin-builder-call-graph-id'
                            >
                                <option value=''>{t('admin.dev.plugin_builder.logic.select_graph')}</option>
                                {graphs.map((graph) => (
                                    <option key={graph.id} value={graph.id}>
                                        {graph.name || graph.id}
                                    </option>
                                ))}
                            </select>
                        </label>
                    );
                }
                if (field === 'event' && (item.id === 'emit_event' || item.id === 'panel_event')) {
                    const eventValue = String(fields.event ?? '');
                    const known = new Set([
                        ...catalogEvents.map((event) => event.id),
                        ...customEvents.map((event) => event.id),
                    ]);
                    return (
                        <label key={field} className='block space-y-1 text-xs'>
                            <span className='text-muted-foreground'>
                                {item.id === 'panel_event'
                                    ? t('admin.dev.plugin_builder.logic.fields.listen_event')
                                    : t('admin.dev.plugin_builder.logic.fields.event')}
                            </span>
                            <select
                                className='border-border bg-background w-full rounded-md border px-2 py-1.5 text-xs'
                                value={known.has(eventValue) ? eventValue : eventValue ? '__custom__' : ''}
                                onChange={(event) => {
                                    const next = event.target.value;
                                    onChange({
                                        ...fields,
                                        event:
                                            next === '__custom__' ? eventValue || 'featherpanel:server:created' : next,
                                    });
                                }}
                                data-testid={
                                    item.id === 'panel_event'
                                        ? 'plugin-builder-listen-event'
                                        : 'plugin-builder-emit-event'
                                }
                            >
                                <option value=''>{t('admin.dev.plugin_builder.logic.select_event')}</option>
                                {customEvents.length > 0 ? (
                                    <optgroup label={t('admin.dev.plugin_builder.architecture.custom_events')}>
                                        {customEvents.map((event) => (
                                            <option key={event.id} value={event.id}>
                                                {event.label || event.id}
                                            </option>
                                        ))}
                                    </optgroup>
                                ) : null}
                                <optgroup label={t('admin.dev.plugin_builder.architecture.panel_events')}>
                                    {catalogEvents.map((event) => (
                                        <option key={event.id} value={event.id}>
                                            {friendlyCatalogEventLabel(event)}
                                        </option>
                                    ))}
                                </optgroup>
                                <option value='__custom__'>
                                    {t('admin.dev.plugin_builder.fields.custom_event_id')}
                                </option>
                            </select>
                            {!known.has(eventValue) || eventValue === '' ? (
                                <Input
                                    className='mt-1'
                                    value={eventValue}
                                    placeholder='featherpanel:server:created'
                                    onChange={(event) => onChange({ ...fields, event: event.target.value })}
                                />
                            ) : null}
                        </label>
                    );
                }
                return (
                    <label key={field} className='block space-y-1 text-xs'>
                        <span className='text-muted-foreground'>
                            {t(`admin.dev.plugin_builder.logic.fields.${field}`)}
                        </span>
                        <Input
                            value={
                                Array.isArray(fields[field])
                                    ? (fields[field] as unknown[]).join(', ')
                                    : String(fields[field] ?? '')
                            }
                            onChange={(event) => {
                                const raw = event.target.value;
                                const value =
                                    field === 'cases'
                                        ? raw
                                              .split(',')
                                              .map((part) => part.trim())
                                              .filter(Boolean)
                                        : raw;
                                onChange({ ...fields, [field]: value });
                            }}
                        />
                    </label>
                );
            })}
        </div>
    );
}

function LogicNodeView({ data, selected }: NodeProps<FlowNode>) {
    const itemLike = data as FlowNodeData;
    const leftPins = [
        ...(itemLike.execIn ? [{ id: 'exec', kind: 'exec' as const }] : []),
        ...itemLike.dataIn.map((id) => ({ id, kind: 'data' as const })),
    ];
    const rightPins = [
        ...itemLike.execOut.map((id) => ({ id, kind: 'exec' as const })),
        ...itemLike.dataOut.map((id) => ({ id, kind: 'data' as const })),
    ];
    const rows = Math.max(leftPins.length, rightPins.length, 1);
    const eventLabel =
        itemLike.nodeType === 'panel_event' || itemLike.nodeType === 'emit_event'
            ? String(itemLike.fields.event ?? '')
            : '';

    return (
        <div
            className={cn(
                'border-border bg-card relative min-w-[180px] rounded-lg border px-2 py-2 text-xs shadow-none',
                selected ? 'border-foreground/40' : '',
                itemLike.nodeType === 'panel_event' ? 'border-primary/30' : '',
            )}
            style={{ minHeight: `${36 + rows * 14}px` }}
        >
            <p className='text-muted-foreground mb-1 text-[10px] tracking-wide uppercase'>{itemLike.group}</p>
            <p className='text-foreground font-medium'>{itemLike.typeName}</p>
            {eventLabel ? (
                <p className='text-primary mt-0.5 line-clamp-2 text-[10px] font-medium'>
                    {friendlyCatalogEventLabel({ id: eventLabel })}
                </p>
            ) : null}
            <div className='text-muted-foreground mt-2 space-y-0.5 pr-2 pl-2'>
                {Array.from({ length: rows }).map((_, index) => (
                    <div key={index} className='flex h-3.5 items-center justify-between gap-2'>
                        <span className='truncate text-[9px]'>{leftPins[index]?.id ?? ''}</span>
                        <span className='truncate text-right text-[9px]'>{rightPins[index]?.id ?? ''}</span>
                    </div>
                ))}
            </div>
            {leftPins.map((pin, index) => (
                <Handle
                    key={`in-${pin.id}`}
                    type='target'
                    position={Position.Left}
                    id={pin.id}
                    className={cn(pin.kind === 'exec' ? 'fp-exec-handle' : 'fp-data-handle')}
                    style={{ top: 36 + index * 14 }}
                    title={pin.id}
                />
            ))}
            {rightPins.map((pin, index) => (
                <Handle
                    key={`out-${pin.id}`}
                    type='source'
                    position={Position.Right}
                    id={pin.id}
                    className={cn(pin.kind === 'exec' ? 'fp-exec-handle' : 'fp-data-handle')}
                    style={{ top: 36 + index * 14 }}
                    title={pin.id}
                />
            ))}
        </div>
    );
}

function friendlyCatalogEventLabel(item: { id: string; label?: string; name?: string }): string {
    const method = item.label?.match(/::(\w+)\(\)/)?.[1];
    if (method) {
        return method
            .replace(/^on/, '')
            .replace(/([a-z0-9])([A-Z])/g, '$1 $2')
            .replace(/^\w/, (char) => char.toUpperCase());
    }
    if (item.id.startsWith('featherpanel:')) {
        return item.id
            .replace(/^featherpanel:/, '')
            .split(':')
            .join(' ')
            .replace(/^\w/, (char) => char.toUpperCase());
    }
    return item.label ?? item.name ?? item.id;
}

const nodeTypes = { logic: LogicNodeView };

function toFlowNodes(nodes: LogicGraph['nodes'], catalog: Map<string, GraphNodeCatalogItem>): FlowNode[] {
    return nodes.map((node) => {
        const item = catalog.get(node.type);
        const fields = node.data ?? {};
        return {
            id: node.id,
            type: 'logic',
            position: node.position,
            data: {
                typeName: item?.name ?? node.type,
                group: item?.group ?? '',
                nodeType: node.type,
                fields,
                ...pinMeta(item, fields),
            },
        };
    });
}

function fromFlowNodes(nodes: FlowNode[]): LogicGraph['nodes'] {
    return nodes.map((node) => ({
        id: node.id,
        type: node.data.nodeType,
        position: node.position,
        data: node.data.fields ?? {},
    }));
}

function toFlowEdges(edges: LogicGraph['edges']): FlowEdge[] {
    return edges.map((edge) => ({
        id: edge.id,
        source: edge.source,
        target: edge.target,
        sourceHandle: edge.sourceHandle,
        targetHandle: edge.targetHandle,
        className: isExecHandle(edge.sourceHandle) ? 'fp-exec-edge' : 'fp-data-edge',
    }));
}

function fromFlowEdges(edges: FlowEdge[]): LogicGraph['edges'] {
    return edges.map((edge) => ({
        id: edge.id,
        source: edge.source,
        target: edge.target,
        sourceHandle: edge.sourceHandle ?? 'value',
        targetHandle: edge.targetHandle ?? 'value',
    }));
}
