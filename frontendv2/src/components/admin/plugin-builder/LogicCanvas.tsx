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
import { Button } from '@/components/featherui/Button';
import { Input } from '@/components/featherui/Input';
import { cn } from '@/lib/utils';
import type { BuilderCatalog, GraphNodeCatalogItem, LogicGraph, PluginSpec } from '@/lib/plugin-builder';
import {
    catalogById,
    cloneSelection,
    emptyLogicGraph,
    execOutHandles,
    isExecHandle,
    newGraphId,
    newNodeId,
} from '@/lib/plugin-builder-graph';

type FlowNode = Node<{ typeName: string; group: string; nodeType: string; fields: Record<string, unknown> }>;
type FlowEdge = Edge;

interface LogicCanvasProps {
    spec: PluginSpec;
    catalog: BuilderCatalog | null;
    onChange: (spec: PluginSpec) => void;
}

export function LogicCanvas({ spec, catalog, onChange }: LogicCanvasProps) {
    const { t } = useTranslation();
    const graphs = useMemo(() => spec.graphs ?? [], [spec.graphs]);
    const [activeId, setActiveId] = useState(graphs[0]?.id ?? '');
    const active = graphs.find((graph) => graph.id === activeId) ?? graphs[0] ?? null;

    useEffect(() => {
        if (active || graphs.length === 0) return;
        setActiveId(graphs[0].id);
    }, [active, graphs]);

    const addGraph = () => {
        const id = newGraphId(graphs);
        const next = emptyLogicGraph(id, `Graph ${graphs.length + 1}`);
        onChange({ ...spec, graphs: [...graphs, next] });
        setActiveId(id);
    };

    const removeGraph = (id: string) => {
        const next = graphs.filter((graph) => graph.id !== id);
        onChange({ ...spec, graphs: next });
        setActiveId(next[0]?.id ?? '');
    };

    const updateGraph = (id: string, patch: Partial<LogicGraph>) => {
        onChange({
            ...spec,
            graphs: graphs.map((graph) => (graph.id === id ? { ...graph, ...patch } : graph)),
        });
    };

    return (
        <div className='space-y-4' data-testid='plugin-builder-logic'>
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
                <Button type='button' size='sm' variant='outline' onClick={addGraph} data-testid='plugin-builder-graph-add'>
                    {t('admin.dev.plugin_builder.logic.add_graph')}
                </Button>
                {active ? (
                    <Button type='button' size='sm' variant='outline' onClick={() => removeGraph(active.id)}>
                        {t('admin.dev.plugin_builder.actions.remove')}
                    </Button>
                ) : null}
            </div>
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
    const history = useRef<{ nodes: LogicGraph['nodes']; edges: LogicGraph['edges'] }[]>([]);
    const historyIndex = useRef(-1);
    const skipPersist = useRef(false);
    const { screenToFlowPosition } = useReactFlow();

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
                viewport: viewport
                    ? { x: viewport.x, y: viewport.y, zoom: viewport.zoom }
                    : graph.viewport,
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
            setEdges((current) => {
                const next = addEdge(
                    {
                        ...connection,
                        id: `e_${connection.source}_${connection.sourceHandle}_${connection.target}_${connection.targetHandle}`,
                        className: srcExec ? 'fp-exec-edge' : 'fp-data-edge',
                    },
                    current,
                );
                persist(nodes, next);
                return next;
            });
        },
        [nodes, persist, setEdges],
    );

    const addNode = (type: string, position: { x: number; y: number }) => {
        const item = catalogMap.get(type);
        const id = newNodeId(fromFlowNodes(nodes));
        const node: FlowNode = {
            id,
            type: 'logic',
            position,
            data: { typeName: item?.name ?? type, group: item?.group ?? '', nodeType: type, fields: {} },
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
        const next = nodes.map((node) => (node.id === selected.id ? { ...node, data: { ...node.data, fields } } : node));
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
            const raw = JSON.parse(await navigator.clipboard.readText()) as { nodes?: LogicGraph['nodes']; edges?: LogicGraph['edges'] };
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

    return (
        <div className='grid gap-4 xl:grid-cols-[220px_minmax(0,1fr)_260px]'>
            <div className='border-border bg-card/40 max-h-[640px] space-y-3 overflow-auto rounded-xl border p-3'>
                <p className='text-sm font-medium'>{t('admin.dev.plugin_builder.logic.palette')}</p>
                {Array.from(groups.entries()).map(([group, items]) => (
                    <div key={group} className='space-y-1'>
                        <p className='text-muted-foreground text-[11px] font-medium tracking-wide uppercase'>{group}</p>
                        {items.map((item) => (
                            <button
                                key={item.id}
                                type='button'
                                draggable
                                onDragStart={(event) => event.dataTransfer.setData('application/fp-graph-node', item.id)}
                                onClick={() => addNode(item.id, { x: 120 + nodes.length * 16, y: 80 + nodes.length * 24 })}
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
                className='border-border bg-background h-[640px] overflow-hidden rounded-xl border'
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
            <div className='border-border bg-card/40 space-y-3 rounded-xl border p-3'>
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
                    <NodeInspector item={selectedItem} fields={selected.data.fields} onChange={updateSelectedFields} />
                ) : (
                    <p className='text-muted-foreground text-xs'>{t('admin.dev.plugin_builder.logic.select_node')}</p>
                )}
                <div className='border-border space-y-2 border-t pt-3'>
                    <Button type='button' size='sm' onClick={() => void run()} disabled={running} data-testid='plugin-builder-logic-run'>
                        {running ? t('admin.dev.plugin_builder.logic.running') : t('admin.dev.plugin_builder.logic.run')}
                    </Button>
                    {runError ? <p className='text-destructive text-xs'>{runError}</p> : null}
                    <ol className='text-muted-foreground max-h-48 space-y-1 overflow-auto text-xs' data-testid='plugin-builder-logic-trace'>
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
}

function NodeInspector({
    item,
    fields,
    onChange,
}: {
    item: GraphNodeCatalogItem;
    fields: Record<string, unknown>;
    onChange: (fields: Record<string, unknown>) => void;
}) {
    const { t } = useTranslation();
    if (item.fields.length === 0) {
        return <p className='text-muted-foreground text-xs'>{item.description}</p>;
    }
    return (
        <div className='space-y-2'>
            <p className='text-sm font-medium'>{item.name}</p>
            {item.fields.map((field) => (
                <label key={field} className='block space-y-1 text-xs'>
                    <span className='text-muted-foreground'>
                        {t(`admin.dev.plugin_builder.logic.fields.${field}`)}
                    </span>
                    <Input
                        value={Array.isArray(fields[field]) ? (fields[field] as unknown[]).join(', ') : String(fields[field] ?? '')}
                        onChange={(event) => {
                            const raw = event.target.value;
                            const value = field === 'cases' ? raw.split(',').map((item) => item.trim()).filter(Boolean) : raw;
                            onChange({ ...fields, [field]: value });
                        }}
                    />
                </label>
            ))}
        </div>
    );
}

function LogicNodeView({ data, selected }: NodeProps<FlowNode>) {
    const itemLike = data as FlowNode['data'];
    return (
        <div
            className={cn(
                'border-border bg-card min-w-[160px] rounded-lg border px-2 py-2 text-xs shadow-none',
                selected ? 'border-foreground/40' : '',
            )}
        >
            <p className='text-muted-foreground mb-1 text-[10px] tracking-wide uppercase'>{itemLike.group}</p>
            <p className='text-foreground font-medium'>{itemLike.typeName}</p>
            <Handle type='target' position={Position.Left} id='exec' className='fp-exec-handle !top-5' />
            <Handle type='target' position={Position.Left} id='value' className='fp-data-handle !top-8' />
            <Handle type='source' position={Position.Right} id='exec' className='fp-exec-handle !top-5' />
            <Handle type='source' position={Position.Right} id='value' className='fp-data-handle !top-8' />
            <Handle type='source' position={Position.Right} id='true' className='fp-exec-handle !top-11' />
            <Handle type='source' position={Position.Right} id='false' className='fp-exec-handle !top-14' />
            <Handle type='source' position={Position.Right} id='body' className='fp-exec-handle !top-11' />
            <Handle type='source' position={Position.Right} id='done' className='fp-exec-handle !top-14' />
        </div>
    );
}

const nodeTypes = { logic: LogicNodeView };

function toFlowNodes(nodes: LogicGraph['nodes'], catalog: Map<string, GraphNodeCatalogItem>): FlowNode[] {
    return nodes.map((node) => {
        const item = catalog.get(node.type);
        return {
            id: node.id,
            type: 'logic',
            position: node.position,
            data: {
                typeName: item?.name ?? node.type,
                group: item?.group ?? '',
                nodeType: node.type,
                fields: node.data ?? {},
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

void execOutHandles;
