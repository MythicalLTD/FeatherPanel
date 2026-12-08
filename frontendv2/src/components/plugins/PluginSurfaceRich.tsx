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

import { createContext, useCallback, useContext, useEffect, useMemo, useRef, useState, type FormEvent } from 'react';
import axios from 'axios';
import { toast } from 'sonner';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { Button } from '@/components/featherui/Button';
import { Input } from '@/components/featherui/Input';
import { Select } from '@/components/ui/select-native';
import { useTranslation } from '@/contexts/TranslationContext';
import { getApiErrorMessage } from '@/lib/api-errors';
import { cn } from '@/lib/utils';
import type { BuilderBlock, PluginSpec } from '@/lib/plugin-builder';
import {
    pickText,
    readPath,
    resolvePluginRouteUrl,
    stringMap,
    surfacePagination,
    surfaceRows,
    type SurfaceContext,
    type SurfaceRoute,
} from '@/lib/plugin-surface';

type Row = Record<string, unknown>;

interface FilterField {
    name: string;
    label?: string;
    type?: string;
    placeholder?: string;
    required?: boolean;
    options?: string[];
}

interface RowAction {
    id?: string;
    label?: string;
    route?: string;
    confirm?: string;
    map?: Record<string, string>;
}

interface SurfaceInteraction {
    plugin: string;
    routes: Record<string, SurfaceRoute>;
    context: SurfaceContext;
    /** Builder Studio preview: graph routes run through the dry-run endpoint. */
    spec: PluginSpec | null;
    disabled: boolean;
    queries: Record<string, Record<string, string>>;
    refreshVersions: Record<string, number>;
    selected: Record<string, Row | null>;
    detailBlocks: Record<string, BuilderBlock>;
    setTableQuery: (tableId: string, values: Record<string, string>) => void;
    setTablePage: (tableId: string, page: number) => void;
    refreshTable: (tableId: string) => void;
    selectRow: (detailId: string, row: Row) => void;
}

const SurfaceInteractionContext = createContext<SurfaceInteraction | null>(null);

export function useSurfaceInteraction(): SurfaceInteraction {
    const value = useContext(SurfaceInteractionContext);
    if (!value) throw new Error('SurfaceInteractionProvider is missing');
    return value;
}

export function SurfaceInteractionProvider({
    plugin,
    routes,
    context,
    spec,
    disabled,
    blocks,
    children,
}: {
    plugin: string;
    routes: Record<string, SurfaceRoute>;
    context: SurfaceContext;
    spec: PluginSpec | null;
    disabled: boolean;
    blocks: BuilderBlock[];
    children: React.ReactNode;
}) {
    const [queries, setQueries] = useState<Record<string, Record<string, string>>>({});
    const [refreshVersions, setRefreshVersions] = useState<Record<string, number>>({});
    const [selected, setSelected] = useState<Record<string, Row | null>>({});

    const detailBlocks = useMemo(() => {
        const map: Record<string, BuilderBlock> = {};
        walkBlocks(blocks, (block) => {
            if (block.type === 'detail_panel') map[block.id] = block;
        });
        return map;
    }, [blocks]);

    const setTableQuery = useCallback((tableId: string, values: Record<string, string>) => {
        if (!tableId) return;
        setQueries((current) => ({ ...current, [tableId]: { ...values, page: '1' } }));
    }, []);

    const setTablePage = useCallback((tableId: string, page: number) => {
        setQueries((current) => ({
            ...current,
            [tableId]: { ...(current[tableId] ?? {}), page: String(Math.max(1, page)) },
        }));
    }, []);

    const refreshTable = useCallback((tableId: string) => {
        if (!tableId) return;
        setRefreshVersions((current) => ({ ...current, [tableId]: (current[tableId] ?? 0) + 1 }));
    }, []);

    const selectRow = useCallback((detailId: string, row: Row) => {
        setSelected((current) => ({ ...current, [detailId]: row }));
    }, []);

    const value = useMemo<SurfaceInteraction>(
        () => ({
            plugin,
            routes,
            context,
            spec,
            disabled,
            queries,
            refreshVersions,
            selected,
            detailBlocks,
            setTableQuery,
            setTablePage,
            refreshTable,
            selectRow,
        }),
        [
            plugin,
            routes,
            context,
            spec,
            disabled,
            queries,
            refreshVersions,
            selected,
            detailBlocks,
            setTableQuery,
            setTablePage,
            refreshTable,
            selectRow,
        ],
    );

    return <SurfaceInteractionContext.Provider value={value}>{children}</SurfaceInteractionContext.Provider>;
}

function walkBlocks(blocks: BuilderBlock[], visit: (block: BuilderBlock) => void) {
    blocks.forEach((block) => {
        visit(block);
        (block.children ?? []).forEach((column) => walkBlocks(column, visit));
    });
}

function str(value: unknown): string {
    return typeof value === 'string' ? value : value == null ? '' : String(value);
}

export interface RouteCallResult {
    data: unknown;
    message: string;
}

function graphIdForRoute(spec: PluginSpec, routeId: string, route: SurfaceRoute): string | null {
    if (route.handler !== 'graph') return null;
    const defined = (spec.routes ?? []).find((item) => item.id === routeId);
    const configured = defined?.config?.graph_id;
    if (typeof configured === 'string' && configured !== '') return configured;
    const graphs = spec.graphs ?? [];
    return graphs.some((graph) => graph.id === routeId) ? routeId : null;
}

/** Calls a plugin route with query parameters (GET) or a JSON body (other methods). */
export async function callPluginRoute(
    plugin: string,
    routeId: string,
    route: SurfaceRoute | undefined,
    context: SurfaceContext,
    options: {
        query?: Record<string, string>;
        body?: Record<string, unknown>;
        spec?: PluginSpec | null;
        /** Also send the query parameters on POST/PUT/... requests (logic graphs read both). */
        queryOnAllMethods?: boolean;
    } = {},
): Promise<RouteCallResult> {
    if (!route) throw new Error('Route not found');
    const spec = options.spec ?? null;
    const graphId = spec ? graphIdForRoute(spec, routeId, route) : null;
    if (spec && graphId) {
        const response = await axios.post(
            '/api/admin/plugin-builder/dry-run',
            {
                spec,
                graph_id: graphId,
                input: {
                    method: (route.method || 'GET').toUpperCase(),
                    path: '/' + (route.path ?? '').replace(/^\/+/, ''),
                    query: options.query ?? {},
                    body: options.body ?? {},
                },
            },
            { withCredentials: true },
        );
        return dryRunResult(response.data);
    }
    const url = resolvePluginRouteUrl(plugin, route, context);
    if (!url || url.includes('{uuidShort}')) throw new Error('Route not found');
    const method = (route.method || 'GET').toUpperCase();
    const query = Object.fromEntries(Object.entries(options.query ?? {}).filter(([, value]) => value !== ''));
    const response = await axios({
        method: method.toLowerCase(),
        url,
        params: method === 'GET' || options.queryOnAllMethods ? query : undefined,
        data: method === 'GET' ? undefined : (options.body ?? query),
        withCredentials: true,
    });
    const payload = response.data;
    if (payload && typeof payload === 'object' && (payload as Record<string, unknown>).success === false) {
        const message = (payload as Record<string, unknown>).error_message;
        throw new Error(typeof message === 'string' && message ? message : 'Request failed');
    }
    const data =
        payload && typeof payload === 'object' && 'data' in (payload as Record<string, unknown>)
            ? (payload as Record<string, unknown>).data
            : payload;
    const message =
        payload && typeof payload === 'object' && typeof (payload as Record<string, unknown>).message === 'string'
            ? ((payload as Record<string, unknown>).message as string)
            : '';
    return { data, message };
}

/** Result of the Builder Studio dry-run endpoint; a graph that finished with an error response is a failure. */
function dryRunResult(body: unknown): RouteCallResult {
    const envelope = body && typeof body === 'object' ? (body as Record<string, unknown>) : {};
    const payload = (envelope.data && typeof envelope.data === 'object' ? envelope.data : envelope) as Record<
        string,
        unknown
    >;
    if (payload.error) throw new Error(String(payload.error));
    const status = Number(payload.response_status ?? 0);
    if (Number.isFinite(status) && status >= 400) {
        const message = payload.response_message;
        throw new Error(typeof message === 'string' && message ? message : 'Request failed');
    }
    return { data: 'result' in payload ? payload.result : payload, message: '' };
}

/**
 * Runs a logic graph a block is bound to (source = graph).
 * Builder Studio preview: dry-run endpoint. Installed plugin: the generated `_graph/<id>` route.
 */
export async function callPluginGraph(
    plugin: string,
    graphId: string,
    routes: Record<string, SurfaceRoute>,
    context: SurfaceContext,
    options: { query?: Record<string, string>; body?: Record<string, string>; spec?: PluginSpec | null } = {},
): Promise<RouteCallResult> {
    if (!graphId) return { data: null, message: '' };
    const spec = options.spec ?? null;
    const query = Object.fromEntries(Object.entries(options.query ?? {}).filter(([, value]) => value !== ''));
    const body = Object.fromEntries(Object.entries(options.body ?? {}).filter(([, value]) => value !== ''));
    const match = graphRouteFor(graphId, routes, spec);
    const route = match?.[1] ?? { area: 'admin', method: 'POST', path: `_graph/${graphId}` };
    if (spec) {
        // Same request shape as the installed route: its method and path, query and body.
        const response = await axios.post(
            '/api/admin/plugin-builder/dry-run',
            {
                spec,
                graph_id: graphId,
                input: {
                    method: (route.method || 'POST').toUpperCase(),
                    path: '/' + (route.path ?? '').replace(/^\/+/, ''),
                    query,
                    body,
                },
            },
            { withCredentials: true },
        );
        return dryRunResult(response.data);
    }
    // Graphs read the query string and the JSON body separately, so both are sent whatever the method.
    return callPluginRoute(plugin, match?.[0] ?? graphId, route, context, { query, body, queryOnAllMethods: true });
}

/** Route that serves a logic graph: a declared graph route first, then the generated `_graph/<id>` route. */
function graphRouteFor(
    graphId: string,
    routes: Record<string, SurfaceRoute>,
    spec: PluginSpec | null,
): [string, SurfaceRoute] | undefined {
    const entries = Object.entries(routes);
    const declared = entries.find(([id, route]) => {
        if (route.handler !== 'graph') return false;
        if (route.graph_id) return route.graph_id === graphId;
        const configured = (spec?.routes ?? []).find((item) => item.id === id)?.config?.graph_id;
        return configured === graphId;
    });
    return (
        declared ??
        entries.find(([, route]) => (route.path ?? '').replace(/^\/+/, '') === `_graph/${graphId}`) ??
        entries.find(([id]) => id.startsWith('ui_graph_') && id.endsWith(`_${graphId}`))
    );
}

function mappedValues(map: Record<string, string>, row: Row): Record<string, unknown> {
    const out: Record<string, unknown> = {};
    Object.entries(map).forEach(([key, path]) => {
        out[key] = readPath(row, path);
    });
    return out;
}

function rowKey(row: Row, index: number): string {
    const id = row.id;
    return id === undefined || id === null || id === '' ? `row-${index}` : String(id);
}

export function FilterBarBlock({ block }: { block: BuilderBlock }) {
    const { t } = useTranslation();
    const interaction = useSurfaceInteraction();
    const p = block.props;
    const fields = (Array.isArray(p.fields) ? p.fields : []) as FilterField[];
    const target = str(p.target_table);
    const [values, setValues] = useState<Record<string, string>>({});

    return (
        <form
            className='fp-surface flex flex-wrap items-end gap-3 rounded-xl border p-4'
            data-testid='plugin-surface-filter-bar'
            onSubmit={(event: FormEvent<HTMLFormElement>) => {
                event.preventDefault();
                if (interaction.disabled) return;
                interaction.setTableQuery(target, values);
            }}
        >
            {fields.map((field) => (
                <label key={field.name} className='grid min-w-40 flex-1 gap-1.5 text-sm'>
                    <span className='text-muted-foreground text-xs font-medium'>{field.label || field.name}</span>
                    {field.type === 'select' ? (
                        <Select
                            value={values[field.name] ?? ''}
                            disabled={interaction.disabled}
                            onChange={(event) =>
                                setValues((current) => ({ ...current, [field.name]: event.target.value }))
                            }
                        >
                            <option value=''>{t('plugins.surface.any')}</option>
                            {(field.options ?? []).map((option) => (
                                <option key={option} value={option}>
                                    {option}
                                </option>
                            ))}
                        </Select>
                    ) : (
                        <Input
                            type={field.type === 'number' ? 'number' : 'text'}
                            placeholder={field.placeholder}
                            required={field.required}
                            disabled={interaction.disabled}
                            value={values[field.name] ?? ''}
                            onChange={(event) =>
                                setValues((current) => ({ ...current, [field.name]: event.target.value }))
                            }
                        />
                    )}
                </label>
            ))}
            <Button type='submit' size='sm' className='h-10' disabled={interaction.disabled}>
                {str(p.submit) || t('plugins.surface.search')}
            </Button>
        </form>
    );
}

export function DataTableBlock({ block }: { block: BuilderBlock }) {
    const { t } = useTranslation();
    const interaction = useSurfaceInteraction();
    const p = block.props;
    const columns = (Array.isArray(p.columns) ? p.columns : []) as { key: string; label: string }[];
    const iconKey = str(p.icon_key);
    const rowActions = (Array.isArray(p.row_actions) ? p.row_actions : []) as RowAction[];
    const detailId = str(p.detail_panel);
    const detailBlock = detailId ? interaction.detailBlocks[detailId] : undefined;
    const paginationEnabled = Boolean(p.pagination ?? true);
    const routeId = str(p.route);
    const query = interaction.queries[block.id] ?? {};
    const refreshVersion = interaction.refreshVersions[block.id] ?? 0;
    const queryKey = JSON.stringify(query);
    const { plugin, routes, context } = interaction;
    const contextKey = JSON.stringify([context.serverUuid ?? '', context.vdsId ?? '', context.webspaceUuid ?? '']);
    const contextRef = useRef(context);
    const specRef = useRef(interaction.spec);
    specRef.current = interaction.spec;
    contextRef.current = context;

    const [rows, setRows] = useState<Row[]>([]);
    const [pagination, setPagination] = useState<{ current_page: number; total_pages: number } | null>(null);
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const [busyAction, setBusyAction] = useState('');

    const field = str(p.field);
    const graphId = str(p.graph_id);
    const source = str(p.source) || (graphId ? 'graph' : routeId ? 'route' : 'static');
    const fromGraph = source === 'graph' && graphId !== '';

    useEffect(() => {
        if (source === 'static' || (!fromGraph && !routeId)) {
            setRows([]);
            return;
        }
        let cancelled = false;
        setLoading(true);
        setError(null);
        const requestQuery = JSON.parse(queryKey) as Record<string, string>;
        (fromGraph
            ? callPluginGraph(plugin, graphId, routes, contextRef.current, {
                  spec: specRef.current,
                  query: requestQuery,
                  body: requestQuery,
              })
            : callPluginRoute(plugin, routeId, routes[routeId], contextRef.current, {
                  spec: specRef.current,
                  query: requestQuery,
              })
        )
            .then((result) => {
                if (cancelled) return;
                setRows(surfaceRows(result.data, field));
                setPagination(surfacePagination(result.data));
            })
            .catch((err: unknown) => {
                if (cancelled) return;
                setRows([]);
                setPagination(null);
                setError(getApiErrorMessage(err, t, 'plugins.surface.load_failed'));
            })
            .finally(() => {
                if (!cancelled) setLoading(false);
            });
        return () => {
            cancelled = true;
        };
        // t is stable enough; re-running on locale change is not needed here.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [plugin, routes, contextKey, routeId, graphId, fromGraph, source, field, queryKey, refreshVersion]);

    const selectedRow = detailId ? interaction.selected[detailId] : null;
    const selectedKey = selectedRow ? rowKey(selectedRow, -1) : null;
    const selectable = Boolean(detailBlock) && !interaction.disabled;
    const columnCount = columns.length + (iconKey ? 1 : 0) + (rowActions.length ? 1 : 0);
    const page = Number(query.page ?? pagination?.current_page ?? 1) || 1;

    const runRowAction = async (action: RowAction, row: Row, index: number) => {
        if (interaction.disabled || !action.route || !routes[action.route]) return;
        if (action.confirm && !window.confirm(action.confirm)) return;
        const key = `${rowKey(row, index)}:${action.id || action.label}`;
        setBusyAction(key);
        try {
            const values = mappedValues(stringMap(action.map), row);
            const isGet = (routes[action.route].method || 'GET').toUpperCase() === 'GET';
            const result = await callPluginRoute(plugin, action.route, routes[action.route], context, {
                spec: specRef.current,
                // GET routes read their input from the query string, other methods from the JSON body.
                ...(isGet
                    ? {
                          query: Object.fromEntries(
                              Object.entries(values).map(([key, value]) => [
                                  key,
                                  value === undefined || value === null ? '' : String(value),
                              ]),
                          ),
                      }
                    : { body: values }),
            });
            toast.success(result.message && result.message !== 'OK' ? result.message : t('plugins.surface.done'));
            interaction.refreshTable(block.id);
        } catch (err) {
            toast.error(getApiErrorMessage(err, t, 'plugins.surface.load_failed'));
        } finally {
            setBusyAction('');
        }
    };

    return (
        <div className='space-y-4' data-testid='plugin-surface-data-table'>
            <div className='overflow-hidden rounded-xl border'>
                <Table>
                    <TableHeader>
                        <TableRow>
                            {iconKey && <TableHead className='w-12' />}
                            {columns.map((column) => (
                                <TableHead key={column.key}>{column.label || column.key}</TableHead>
                            ))}
                            {rowActions.length > 0 && (
                                <TableHead className='text-right'>{t('common.actions')}</TableHead>
                            )}
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        {loading && (
                            <TableRow>
                                <TableCell colSpan={Math.max(1, columnCount)} className='text-muted-foreground'>
                                    {t('plugins.surface.loading')}
                                </TableCell>
                            </TableRow>
                        )}
                        {!loading &&
                            rows.map((row, index) => {
                                const key = rowKey(row, index);
                                const icon = iconKey ? pickText(row, iconKey) : '';
                                return (
                                    <TableRow
                                        key={key}
                                        data-testid='plugin-surface-data-row'
                                        className={cn(
                                            selectable &&
                                                'focus-visible:ring-ring cursor-pointer outline-none focus-visible:ring-2 focus-visible:ring-inset',
                                            selectedKey === key && 'bg-primary/10',
                                        )}
                                        tabIndex={selectable ? 0 : undefined}
                                        aria-selected={selectable ? selectedKey === key : undefined}
                                        onClick={() => {
                                            if (selectable) interaction.selectRow(detailId, row);
                                        }}
                                        onKeyDown={(event) => {
                                            if (!selectable || event.target !== event.currentTarget) return;
                                            if (event.key === 'Enter' || event.key === ' ') {
                                                event.preventDefault();
                                                interaction.selectRow(detailId, row);
                                            }
                                        }}
                                    >
                                        {iconKey && (
                                            <TableCell>
                                                {icon ? (
                                                    // Plugin data supplies the icon URL.
                                                    // eslint-disable-next-line @next/next/no-img-element
                                                    <img
                                                        src={icon}
                                                        alt=''
                                                        className='bg-muted h-8 w-8 rounded-md object-cover'
                                                    />
                                                ) : (
                                                    <div className='bg-muted h-8 w-8 rounded-md' />
                                                )}
                                            </TableCell>
                                        )}
                                        {columns.map((column) => (
                                            <TableCell key={column.key}>{pickText(row, column.key)}</TableCell>
                                        ))}
                                        {rowActions.length > 0 && (
                                            <TableCell className='text-right'>
                                                <div
                                                    className='flex flex-wrap justify-end gap-2'
                                                    onClick={(event) => event.stopPropagation()}
                                                >
                                                    {rowActions.map((action) => {
                                                        const actionKey = `${key}:${action.id || action.label}`;
                                                        return (
                                                            <Button
                                                                key={action.id || action.label}
                                                                type='button'
                                                                size='sm'
                                                                variant='outline'
                                                                disabled={
                                                                    interaction.disabled || busyAction === actionKey
                                                                }
                                                                onClick={() => void runRowAction(action, row, index)}
                                                            >
                                                                {action.label || t('plugins.surface.run')}
                                                            </Button>
                                                        );
                                                    })}
                                                </div>
                                            </TableCell>
                                        )}
                                    </TableRow>
                                );
                            })}
                        {!loading && rows.length === 0 && (
                            <TableRow>
                                <TableCell colSpan={Math.max(1, columnCount)} className='text-muted-foreground'>
                                    {error || str(p.empty) || t('plugins.surface.empty')}
                                </TableCell>
                            </TableRow>
                        )}
                    </TableBody>
                </Table>
            </div>
            {paginationEnabled && pagination && (
                <div className='flex items-center justify-end gap-3 text-sm'>
                    <span className='text-muted-foreground'>
                        {t('common.pagination.page', {
                            current: String(pagination.current_page),
                            total: String(pagination.total_pages),
                        })}
                    </span>
                    <Button
                        type='button'
                        size='sm'
                        variant='outline'
                        disabled={interaction.disabled || loading || page <= 1}
                        onClick={() => interaction.setTablePage(block.id, page - 1)}
                    >
                        {t('common.previous')}
                    </Button>
                    <Button
                        type='button'
                        size='sm'
                        variant='outline'
                        disabled={interaction.disabled || loading || page >= pagination.total_pages}
                        onClick={() => interaction.setTablePage(block.id, page + 1)}
                    >
                        {t('common.next')}
                    </Button>
                </div>
            )}
            {detailBlock && <DetailPanelBlock block={detailBlock} row={selectedRow ?? null} />}
        </div>
    );
}

export function DetailPanelBlock({ block, row }: { block: BuilderBlock; row: Row | null }) {
    const { t } = useTranslation();
    const interaction = useSurfaceInteraction();
    const p = block.props;
    const versionsRouteId = str(p.versions_route);
    const installRouteId = str(p.install_route);
    const map = stringMap(p.map);
    const installMap = stringMap(p.install_map);
    const versionIdKey = str(p.version_id_key) || 'id';
    const versionLabelKey = str(p.version_label_key) || 'name';

    // Versions, install progress and feedback are tied to the row they were loaded or started for.
    const [loadedVersions, setLoadedVersions] = useState<{ rowKey: string; list: Row[] }>({ rowKey: '', list: [] });
    const [versionId, setVersionId] = useState('');
    const [pendingRows, setPendingRows] = useState<Record<string, true>>({});
    const [feedback, setFeedback] = useState<Record<string, string>>({});
    const [loadErrors, setLoadErrors] = useState<Record<string, string>>({});
    const pendingRef = useRef<Set<string>>(new Set());

    const { plugin, routes, context } = interaction;
    const rowKeyValue = row ? JSON.stringify(row) : '';
    const versions = loadedVersions.rowKey === rowKeyValue ? loadedVersions.list : [];
    const busy = Boolean(pendingRows[rowKeyValue]);
    const message = feedback[rowKeyValue] || loadErrors[rowKeyValue] || '';
    const contextKey = JSON.stringify([context.serverUuid ?? '', context.vdsId ?? '', context.webspaceUuid ?? '']);
    const contextRef = useRef(context);
    const specRef = useRef(interaction.spec);
    specRef.current = interaction.spec;
    contextRef.current = context;

    useEffect(() => {
        // Drop the previous row's versions and selection right away so they cannot be installed for this row.
        setLoadedVersions({ rowKey: '', list: [] });
        setVersionId('');
        if (!row || !versionsRouteId) {
            return;
        }
        let cancelled = false;
        const query: Record<string, string> = {};
        Object.entries(map).forEach(([key, path]) => {
            query[key] = pickText(row, path);
        });
        callPluginRoute(plugin, versionsRouteId, routes[versionsRouteId], contextRef.current, {
            spec: specRef.current,
            query,
        })
            .then((result) => {
                if (cancelled) return;
                const list = surfaceRows(result.data);
                setLoadedVersions({ rowKey: rowKeyValue, list });
                setLoadErrors((current) => {
                    if (!(rowKeyValue in current)) return current;
                    const next = { ...current };
                    delete next[rowKeyValue];
                    return next;
                });
                setVersionId(list[0] ? pickText(list[0], versionIdKey) : '');
            })
            .catch((err: unknown) => {
                if (cancelled) return;
                setLoadedVersions({ rowKey: '', list: [] });
                setVersionId('');
                setLoadErrors((current) => ({
                    ...current,
                    [rowKeyValue]: getApiErrorMessage(err, t, 'plugins.surface.load_failed'),
                }));
            });
        return () => {
            cancelled = true;
        };
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [rowKeyValue, versionsRouteId, plugin, routes, contextKey]);

    if (!row) {
        return (
            <div
                className='fp-surface text-muted-foreground rounded-xl border border-dashed p-4 text-sm'
                data-testid='plugin-surface-detail-panel'
            >
                {str(p.empty) || t('plugins.surface.empty')}
            </div>
        );
    }

    const install = async () => {
        if (interaction.disabled || !installRouteId || !versionId || loadedVersions.rowKey !== rowKeyValue) return;
        const startedFor = rowKeyValue;
        // One install per row at a time; installs for different rows may run side by side.
        if (pendingRef.current.has(startedFor)) return;
        pendingRef.current.add(startedFor);
        setPendingRows((current) => ({ ...current, [startedFor]: true }));
        setFeedback((current) => ({ ...current, [startedFor]: '' }));
        try {
            const selected = versions.find((version) => pickText(version, versionIdKey) === versionId) ?? {
                id: versionId,
            };
            const body: Record<string, unknown> = {
                plugin_id: row.id,
                plugin_name: row.name || row.title || row.id,
                provider: row.provider || 'modrinth',
                version_name: pickText(selected, versionLabelKey) || versionId,
            };
            Object.entries(installMap).forEach(([key, path]) => {
                body[key] = path === 'id' || path === versionIdKey ? versionId : readPath(selected, path);
            });
            if (!body.version_id) body.version_id = versionId;
            const result = await callPluginRoute(plugin, installRouteId, routes[installRouteId], context, {
                spec: specRef.current,
                body,
            });
            const text = result.message && result.message !== 'OK' ? result.message : t('plugins.surface.installed');
            setFeedback((current) => ({ ...current, [startedFor]: text }));
        } catch (err) {
            const text = getApiErrorMessage(err, t, 'plugins.surface.load_failed');
            setFeedback((current) => ({ ...current, [startedFor]: text }));
        } finally {
            pendingRef.current.delete(startedFor);
            setPendingRows((current) => {
                const next = { ...current };
                delete next[startedFor];
                return next;
            });
        }
    };

    return (
        <div className='fp-surface space-y-3 rounded-xl border p-4' data-testid='plugin-surface-detail-panel'>
            <div className='text-sm font-semibold'>
                {str(p.title) || t('plugins.surface.details')}: {String(row.name || row.title || row.id || '')}
            </div>
            <label className='grid max-w-md gap-1.5 text-sm'>
                <span className='text-muted-foreground text-xs'>{t('plugins.surface.version')}</span>
                <Select
                    value={versionId}
                    disabled={interaction.disabled}
                    onChange={(event) => setVersionId(event.target.value)}
                >
                    {versions.length === 0 && <option value=''>{t('plugins.surface.no_versions')}</option>}
                    {versions.map((version, index) => {
                        const id = pickText(version, versionIdKey);
                        return (
                            <option key={id || index} value={id}>
                                {pickText(version, versionLabelKey) || id}
                            </option>
                        );
                    })}
                </Select>
            </label>
            <Button
                type='button'
                size='sm'
                disabled={interaction.disabled || !versionId || busy || !installRouteId}
                onClick={() => void install()}
            >
                {busy ? t('plugins.surface.installing') : str(p.install_label) || t('plugins.surface.install')}
            </Button>
            {message && <p className='text-muted-foreground text-sm'>{message}</p>}
        </div>
    );
}
