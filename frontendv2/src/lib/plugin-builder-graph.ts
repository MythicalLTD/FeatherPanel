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

import type { GraphNodeCatalogItem, LogicGraph, LogicGraphEdge, LogicGraphNode } from '@/lib/plugin-builder';

export const EXEC_HANDLES = new Set([
    'exec',
    'true',
    'false',
    'body',
    'done',
    'try',
    'catch',
    'default',
    'then1',
    'then2',
    'then3',
    'then4',
    'then5',
    'then6',
    'then7',
    'then8',
]);

export function isExecHandle(handle: string | null | undefined): boolean {
    if (!handle) return false;
    return EXEC_HANDLES.has(handle) || handle.startsWith('then') || handle.startsWith('case_');
}

export function newGraphId(existing: LogicGraph[]): string {
    const used = new Set(existing.map((graph) => graph.id));
    for (let i = 1; i < 100; i++) {
        const id = i === 1 ? 'graph' : `graph_${i}`;
        if (!used.has(id)) return id;
    }
    return `graph_${Date.now()}`;
}

export function emptyLogicGraph(id: string, name = 'Logic'): LogicGraph {
    return {
        id,
        name,
        nodes: [
            {
                id: 'start',
                type: 'route_request',
                position: { x: 80, y: 120 },
                data: {},
            },
        ],
        edges: [],
        viewport: { x: 0, y: 0, zoom: 1 },
    };
}

export function emptyEventLogicGraph(id: string, eventId: string, name = 'Event listener'): LogicGraph {
    return {
        id,
        name,
        nodes: [
            {
                id: 'start',
                type: 'panel_event',
                position: { x: 80, y: 120 },
                data: { event: eventId },
            },
            {
                id: 'log',
                type: 'log',
                position: { x: 340, y: 120 },
                data: { message: 'Event received' },
            },
        ],
        edges: [
            {
                id: 'e1',
                source: 'start',
                sourceHandle: 'exec',
                target: 'log',
                targetHandle: 'exec',
            },
        ],
        viewport: { x: 0, y: 0, zoom: 1 },
    };
}

export function emptyCronLogicGraph(id: string, name = 'Cron job'): LogicGraph {
    return {
        id,
        name,
        nodes: [
            {
                id: 'start',
                type: 'cron_tick',
                position: { x: 80, y: 120 },
                data: {},
            },
            {
                id: 'log',
                type: 'log',
                position: { x: 340, y: 120 },
                data: { message: 'Cron tick' },
            },
        ],
        edges: [
            {
                id: 'e1',
                source: 'start',
                sourceHandle: 'exec',
                target: 'log',
                targetHandle: 'exec',
            },
        ],
        viewport: { x: 0, y: 0, zoom: 1 },
    };
}

export function emptyCliLogicGraph(id: string, name = 'CLI command'): LogicGraph {
    return {
        id,
        name,
        nodes: [
            {
                id: 'start',
                type: 'cli_start',
                position: { x: 80, y: 120 },
                data: {},
            },
            {
                id: 'msg',
                type: 'cli_message',
                position: { x: 340, y: 120 },
                data: { text: 'Command ran', color: 'a' },
            },
        ],
        edges: [
            {
                id: 'e1',
                source: 'start',
                sourceHandle: 'exec',
                target: 'msg',
                targetHandle: 'exec',
            },
        ],
        viewport: { x: 0, y: 0, zoom: 1 },
    };
}

export function newNodeId(nodes: LogicGraphNode[]): string {
    const used = new Set(nodes.map((node) => node.id));
    for (let i = 1; i < 1000; i++) {
        const id = `n${i}`;
        if (!used.has(id)) return id;
    }
    return `n${Date.now()}`;
}

export function catalogById(catalog: GraphNodeCatalogItem[] | undefined): Map<string, GraphNodeCatalogItem> {
    const map = new Map<string, GraphNodeCatalogItem>();
    for (const item of catalog ?? []) map.set(item.id, item);
    return map;
}

export function execOutHandles(item: GraphNodeCatalogItem | undefined, data: Record<string, unknown>): string[] {
    if (!item) return [];
    if (item.id === 'switch') {
        const cases = Array.isArray(data.cases) ? data.cases : [];
        return [...cases.map((_, index) => `case_${index}`), 'default'];
    }
    if (item.id === 'sequence') {
        const count = Math.max(1, Math.min(8, Number(data.count ?? 2) || 2));
        return Array.from({ length: count }, (_, index) => `then${index + 1}`);
    }
    return item.exec_out;
}

export function serializeGraph(
    nodes: LogicGraphNode[],
    edges: LogicGraphEdge[],
    viewport?: LogicGraph['viewport'],
): Pick<LogicGraph, 'nodes' | 'edges' | 'viewport'> {
    return { nodes, edges, viewport };
}

export function cloneSelection(
    nodes: LogicGraphNode[],
    edges: LogicGraphEdge[],
    selectedIds: string[],
): { nodes: LogicGraphNode[]; edges: LogicGraphEdge[] } {
    const selected = new Set(selectedIds);
    const from = nodes.filter((node) => selected.has(node.id));
    const copiedNodes = from.map((node) => ({
        ...node,
        id: `${node.id}_copy`,
        position: { x: node.position.x + 40, y: node.position.y + 40 },
        data: { ...node.data },
    }));
    const map = new Map(from.map((node, index) => [node.id, copiedNodes[index].id]));
    const copiedEdges = edges
        .filter((edge) => selected.has(edge.source) && selected.has(edge.target))
        .map((edge, index) => ({
            ...edge,
            id: `${edge.id}_copy_${index}`,
            source: map.get(edge.source) ?? edge.source,
            target: map.get(edge.target) ?? edge.target,
        }));
    return { nodes: copiedNodes, edges: copiedEdges };
}
