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

import { useCallback, useEffect, useMemo, useRef, useState, type FormEvent } from 'react';
import axios from 'axios';
import {
    Bar,
    BarChart,
    CartesianGrid,
    Line,
    LineChart,
    Pie,
    PieChart,
    ResponsiveContainer,
    Tooltip,
    XAxis,
    YAxis,
} from 'recharts';
import { toast } from 'sonner';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Dialog, DialogContent, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Switch } from '@/components/ui/switch';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { Button } from '@/components/featherui/Button';
import { Input } from '@/components/featherui/Input';
import { Textarea } from '@/components/featherui/Textarea';
import { Select } from '@/components/ui/select-native';
import { useTranslation } from '@/contexts/TranslationContext';
import { getApiErrorMessage } from '@/lib/api-errors';
import { cn } from '@/lib/utils';
import type { BuilderBlock, LogicGraph, PluginSpec } from '@/lib/plugin-builder';
import {
    DataTableBlock,
    FilterBarBlock,
    SurfaceInteractionProvider,
    useSurfaceInteraction,
} from '@/components/plugins/PluginSurfaceRich';
import {
    asRecords,
    asText,
    readPath,
    renderInlineMarkdown,
    resolvePluginRouteUrl,
    type SurfaceContext,
    type SurfaceRoute,
} from '@/lib/plugin-surface';

type SurfaceMode = 'edit' | 'preview' | 'live';

interface PluginSurfaceRendererProps {
    plugin: string;
    blocks: BuilderBlock[];
    routes?: Record<string, SurfaceRoute>;
    graphs?: LogicGraph[];
    spec?: PluginSpec | null;
    mode?: SurfaceMode;
    selectedId?: string | null;
    onSelect?: (id: string) => void;
    context?: SurfaceContext;
    className?: string;
    /** Defaults to plugin-builder-surface. Pass false to omit (e.g. canvas vs live preview). */
    testId?: string | false;
}

interface BoundState {
    loading: boolean;
    error: string | null;
    data: unknown;
}

export function PluginSurfaceRenderer({
    plugin,
    blocks,
    routes = {},
    graphs = [],
    spec = null,
    mode = 'live',
    selectedId = null,
    onSelect,
    context = {},
    className,
    testId = 'plugin-builder-surface',
}: PluginSurfaceRendererProps) {
    const { t } = useTranslation();
    const [bound, setBound] = useState<Record<string, BoundState>>({});
    const pluginRef = useRef(plugin);
    const routesRef = useRef(routes);
    const specRef = useRef(spec);
    const contextRef = useRef(context);
    const tRef = useRef(t);
    pluginRef.current = plugin;
    routesRef.current = routes;
    specRef.current = spec;
    contextRef.current = context;
    tRef.current = t;

    const loadBinding = useCallback(async (block: BuilderBlock, extra?: Record<string, unknown>) => {
        const props = block.props;
        const source = String(props.source ?? (props.graph_id ? 'graph' : props.route ? 'route' : 'static'));
        if (source === 'static') return;
        setBound((current) => ({
            ...current,
            [block.id]: { loading: true, error: null, data: current[block.id]?.data ?? null },
        }));
        try {
            const data = await fetchBoundData({
                plugin: pluginRef.current,
                block,
                source,
                routes: routesRef.current,
                spec: specRef.current,
                context: contextRef.current,
                extra,
            });
            setBound((current) => ({ ...current, [block.id]: { loading: false, error: null, data } }));
        } catch (error) {
            setBound((current) => ({
                ...current,
                [block.id]: {
                    loading: false,
                    error: getApiErrorMessage(error, tRef.current, 'plugins.surface.load_failed'),
                    data: null,
                },
            }));
        }
    }, []);

    const boundBlocks = useMemo(() => flattenBlocks(blocks).filter((block) => hasBinding(block)), [blocks]);
    const bindingKey = boundBlocks
        .map((block) =>
            [
                block.id,
                block.props.source,
                block.props.route,
                block.props.graph_id,
                block.props.field,
                block.props.path,
            ].join(':'),
        )
        .join('|');

    useEffect(() => {
        if (mode === 'edit') return;
        boundBlocks.forEach((block) => {
            void loadBinding(block);
        });
    }, [bindingKey, boundBlocks, loadBinding, mode, plugin]);

    return (
        <SurfaceInteractionProvider
            plugin={plugin}
            routes={routes}
            context={context}
            spec={spec}
            disabled={mode === 'edit'}
            blocks={blocks}
        >
            <div className={cn('space-y-4', className)} {...(testId ? { 'data-testid': testId } : {})}>
                {blocks.length === 0 ? (
                    <p className='text-muted-foreground py-10 text-center text-sm'>{t('plugins.surface.empty')}</p>
                ) : (
                    blocks.map((block) => (
                        <BlockView
                            key={block.id}
                            block={block}
                            mode={mode}
                            selectedId={selectedId}
                            onSelect={onSelect}
                            bound={bound}
                            loadBinding={loadBinding}
                            plugin={plugin}
                            routes={routes}
                            graphs={graphs}
                            spec={spec}
                            context={context}
                        />
                    ))
                )}
            </div>
        </SurfaceInteractionProvider>
    );
}

function BlockView({
    block,
    mode,
    selectedId,
    onSelect,
    bound,
    loadBinding,
    plugin,
    routes,
    graphs,
    spec,
    context,
}: {
    block: BuilderBlock;
    mode: SurfaceMode;
    selectedId: string | null;
    onSelect?: (id: string) => void;
    bound: Record<string, BoundState>;
    loadBinding: (block: BuilderBlock, extra?: Record<string, unknown>) => Promise<void>;
    plugin: string;
    routes: Record<string, SurfaceRoute>;
    graphs: LogicGraph[];
    spec: PluginSpec | null;
    context: SurfaceContext;
}) {
    const { t } = useTranslation();
    const interaction = useSurfaceInteraction();
    const selected = selectedId === block.id;
    const p = block.props;
    const state = bound[block.id];
    const children = (column: number) =>
        (block.children[column] ?? []).map((child) => (
            <BlockView
                key={child.id}
                block={child}
                mode={mode}
                selectedId={selectedId}
                onSelect={onSelect}
                bound={bound}
                loadBinding={loadBinding}
                plugin={plugin}
                routes={routes}
                graphs={graphs}
                spec={spec}
                context={context}
            />
        ));

    const wrap = (node: React.ReactNode) => (
        <div
            data-testid={`plugin-builder-surface-block-${block.type}`}
            className={cn(
                onSelect && 'cursor-pointer rounded-xl',
                selected && onSelect && 'ring-primary/40 ring-offset-background ring-2 ring-offset-2',
            )}
            onClick={(event) => {
                if (!onSelect) return;
                event.stopPropagation();
                onSelect(block.id);
            }}
        >
            {node}
        </div>
    );

    switch (block.type) {
        case 'section':
            return wrap(
                <Card>
                    {(str(p.title) || str(p.description)) && (
                        <CardHeader>
                            {str(p.title) && <CardTitle>{str(p.title)}</CardTitle>}
                            {str(p.description) && <CardDescription>{str(p.description)}</CardDescription>}
                        </CardHeader>
                    )}
                    <CardContent className='space-y-4'>{children(0)}</CardContent>
                </Card>,
            );
        case 'grid': {
            const columns = Math.max(2, Math.min(4, Number(p.columns ?? 2) || 2));
            const colClass =
                { 2: 'md:grid-cols-2', 3: 'md:grid-cols-3', 4: 'md:grid-cols-4' }[columns] ?? 'md:grid-cols-2';
            return wrap(
                <div className={cn('grid grid-cols-1 gap-4', colClass)}>
                    {Array.from({ length: columns }, (_, index) => (
                        <div key={index} className='space-y-4'>
                            {children(index)}
                        </div>
                    ))}
                </div>,
            );
        }
        case 'stack':
            return wrap(
                <div
                    className={cn(
                        'flex gap-4',
                        str(p.direction) === 'horizontal' ? 'flex-col md:flex-row md:flex-wrap' : 'flex-col',
                        str(p.gap) === 'sm' && 'gap-2',
                        str(p.gap) === 'lg' && 'gap-6',
                    )}
                >
                    {children(0)}
                </div>,
            );
        case 'tabs': {
            const tabs = Array.isArray(p.tabs) ? (p.tabs as { id: string; label: string }[]) : [];
            const first = tabs[0]?.id ?? 'tab';
            return wrap(
                <Tabs defaultValue={first} className='w-full'>
                    <TabsList>
                        {tabs.map((tab) => (
                            <TabsTrigger key={tab.id} value={tab.id}>
                                {tab.label || tab.id}
                            </TabsTrigger>
                        ))}
                    </TabsList>
                    {tabs.map((tab, index) => (
                        <TabsContent key={tab.id} value={tab.id} className='space-y-4'>
                            {children(index)}
                        </TabsContent>
                    ))}
                </Tabs>,
            );
        }
        case 'heading': {
            const level = Number(p.level ?? 2);
            const className = 'font-semibold tracking-tight';
            if (level <= 1) return wrap(<h1 className={cn(className, 'text-2xl')}>{str(p.text)}</h1>);
            if (level >= 3) return wrap(<h3 className={cn(className, 'text-lg')}>{str(p.text)}</h3>);
            return wrap(<h2 className={cn(className, 'text-xl')}>{str(p.text)}</h2>);
        }
        case 'text':
            return wrap(
                <div
                    className='text-muted-foreground space-y-2 text-sm leading-relaxed'
                    dangerouslySetInnerHTML={{
                        __html: renderInlineMarkdown(str(p.text))
                            .replace(/\n{2,}/g, '</p><p>')
                            .replace(/^/, '<p>')
                            .replace(/$/, '</p>'),
                    }}
                />,
            );
        case 'stat':
            return wrap(
                <Card>
                    <CardContent className='pt-6'>
                        <div className='text-muted-foreground text-xs font-medium tracking-wide uppercase'>
                            {str(p.label)}
                        </div>
                        <div className='mt-1 text-3xl font-semibold'>
                            {state?.loading
                                ? t('plugins.surface.loading')
                                : asText(readPath(state?.data, str(p.field)) ?? p.value)}
                        </div>
                        {str(p.hint) && <p className='text-muted-foreground mt-1 text-xs'>{str(p.hint)}</p>}
                        {state?.error && <p className='text-destructive mt-2 text-xs'>{state.error}</p>}
                    </CardContent>
                </Card>,
            );
        case 'badges':
            return wrap(
                <div className='flex flex-wrap gap-2'>
                    {(Array.isArray(p.items) ? p.items : []).map((item, index) => {
                        const badge = item as { label?: string; tone?: string };
                        return (
                            <Badge key={index} variant={badge.tone === 'danger' ? 'destructive' : 'secondary'}>
                                {badge.label}
                            </Badge>
                        );
                    })}
                </div>,
            );
        case 'table': {
            const columns = (Array.isArray(p.columns) ? p.columns : []) as { key: string; label: string }[];
            const rows = asRecords(state?.data, str(p.field));
            return wrap(
                <div className='overflow-hidden rounded-xl border'>
                    <Table>
                        <TableHeader>
                            <TableRow>
                                {columns.map((column) => (
                                    <TableHead key={column.key}>{column.label || column.key}</TableHead>
                                ))}
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {state?.loading && (
                                <TableRow>
                                    <TableCell colSpan={Math.max(1, columns.length)} className='text-muted-foreground'>
                                        {t('plugins.surface.loading')}
                                    </TableCell>
                                </TableRow>
                            )}
                            {!state?.loading &&
                                rows.map((row, index) => (
                                    <TableRow key={index}>
                                        {columns.map((column) => (
                                            <TableCell key={column.key}>{asText(row[column.key])}</TableCell>
                                        ))}
                                    </TableRow>
                                ))}
                            {!state?.loading && rows.length === 0 && (
                                <TableRow>
                                    <TableCell colSpan={Math.max(1, columns.length)} className='text-muted-foreground'>
                                        {state?.error || str(p.empty) || t('plugins.surface.empty')}
                                    </TableCell>
                                </TableRow>
                            )}
                        </TableBody>
                    </Table>
                </div>,
            );
        }
        case 'data_table':
            return wrap(<DataTableBlock block={block} />);
        case 'filter_bar':
            return wrap(<FilterBarBlock block={block} />);
        case 'detail_panel':
            // Rendered under the data table that references it (props.detail_panel).
            return null;
        case 'list': {
            const rows = asRecords(state?.data, str(p.field));
            return wrap(
                <ul className='space-y-2'>
                    {state?.loading && (
                        <li className='text-muted-foreground text-sm'>{t('plugins.surface.loading')}</li>
                    )}
                    {!state?.loading &&
                        rows.map((row, index) => (
                            <li key={index} className='fp-surface rounded-xl border p-3'>
                                <div className='text-sm font-medium'>{asText(row[str(p.title_key) || 'name'])}</div>
                                {str(p.subtitle_key) && (
                                    <div className='text-muted-foreground text-xs'>
                                        {asText(row[str(p.subtitle_key)])}
                                    </div>
                                )}
                            </li>
                        ))}
                    {!state?.loading && rows.length === 0 && (
                        <li className='text-muted-foreground text-sm'>
                            {state?.error || str(p.empty) || t('plugins.surface.empty')}
                        </li>
                    )}
                </ul>,
            );
        }
        case 'keyvalue':
            return wrap(
                <dl className='fp-surface divide-border rounded-xl border'>
                    {(Array.isArray(p.items) ? p.items : []).map((item, index) => {
                        const row = item as { key?: string; value?: string };
                        return (
                            <div key={index} className='flex items-start justify-between gap-4 px-4 py-3 text-sm'>
                                <dt className='text-muted-foreground'>{row.key}</dt>
                                <dd className='text-right font-medium'>{row.value}</dd>
                            </div>
                        );
                    })}
                </dl>,
            );
        case 'alert':
            return wrap(
                <Alert
                    variant={
                        str(p.tone) === 'danger' ? 'destructive' : str(p.tone) === 'warning' ? 'warning' : 'default'
                    }
                >
                    {str(p.title) && <AlertTitle>{str(p.title)}</AlertTitle>}
                    {str(p.text) && <AlertDescription>{str(p.text)}</AlertDescription>}
                </Alert>,
            );
        case 'divider':
            return wrap(<hr className='border-border' />);
        case 'spacer':
            return wrap(
                <div
                    aria-hidden
                    className={cn(
                        str(p.size) === 'sm' && 'h-4',
                        str(p.size) === 'lg' && 'h-16',
                        (!p.size || p.size === 'md') && 'h-8',
                    )}
                />,
            );
        case 'code':
            return wrap(
                <figure className='fp-surface overflow-hidden rounded-xl border'>
                    {str(p.title) && (
                        <figcaption className='text-muted-foreground border-b px-3 py-2 text-xs'>
                            {str(p.title)}
                        </figcaption>
                    )}
                    <pre className='bg-background max-h-80 overflow-auto p-3 font-mono text-xs whitespace-pre-wrap'>
                        {state?.loading ? t('plugins.surface.loading') : asText(state?.data) || str(p.text)}
                    </pre>
                </figure>,
            );
        case 'embed':
            return str(p.url)
                ? wrap(
                      <iframe
                          title={str(p.title) || t('plugins.surface.embed')}
                          src={str(p.url)}
                          height={Number(p.height ?? 320)}
                          className='w-full rounded-xl border'
                          loading='lazy'
                          referrerPolicy='no-referrer'
                          sandbox='allow-scripts allow-same-origin allow-popups allow-forms'
                      />,
                  )
                : null;
        case 'image':
            return str(p.src)
                ? wrap(
                      // Plugin authors supply the URL; next/image needs a configured host per source.
                      // eslint-disable-next-line @next/next/no-img-element
                      <img
                          src={str(p.src)}
                          alt={str(p.alt)}
                          style={{ maxHeight: Number(p.height ?? 180) }}
                          className={cn(
                              'w-full rounded-xl border object-contain',
                              str(p.fit) === 'cover' && 'object-cover',
                          )}
                      />,
                  )
                : wrap(
                      <div className='text-muted-foreground rounded-xl border border-dashed p-8 text-center text-sm'>
                          {str(p.alt) || t('plugins.surface.image_empty')}
                      </div>,
                  );
        case 'chart':
            return wrap(<ChartBlock props={p} state={state} emptyLabel={str(p.empty) || t('plugins.surface.empty')} />);
        case 'button':
            return wrap(
                <Button
                    type='button'
                    variant={
                        str(p.variant) === 'danger'
                            ? 'destructive'
                            : str(p.variant) === 'outline'
                              ? 'outline'
                              : 'default'
                    }
                    disabled={mode === 'edit'}
                    onClick={() =>
                        void runButton({
                            block,
                            plugin,
                            routes,
                            spec,
                            context,
                            t,
                            refreshTable: interaction.refreshTable,
                        })
                    }
                >
                    {str(p.label) || t('plugins.surface.run')}
                </Button>,
            );
        case 'form':
            return wrap(
                <FormBlock
                    block={block}
                    disabled={mode === 'edit'}
                    onSubmit={(payload) => void submitForm({ block, plugin, routes, context, t, payload })}
                />,
            );
        case 'toggle':
            return wrap(
                <div className='flex items-center justify-between gap-4 rounded-xl border px-4 py-3'>
                    <div>
                        <div className='text-sm font-medium'>{str(p.label)}</div>
                        {str(p.description) && <p className='text-muted-foreground text-xs'>{str(p.description)}</p>}
                    </div>
                    <Switch disabled={mode === 'edit'} />
                </div>,
            );
        case 'select':
            return wrap(
                <label className='grid gap-2 text-sm'>
                    <span>{str(p.label)}</span>
                    <Select disabled={mode === 'edit'} defaultValue=''>
                        {(Array.isArray(p.options) ? p.options : []).map((option) => (
                            <option key={String(option)} value={String(option)}>
                                {String(option)}
                            </option>
                        ))}
                    </Select>
                    {str(p.description) && <span className='text-muted-foreground text-xs'>{str(p.description)}</span>}
                </label>,
            );
        case 'modal':
            return wrap(
                <ModalBlock
                    label={str(p.label) || t('plugins.surface.open')}
                    title={str(p.title) || str(p.label)}
                    variant={str(p.variant)}
                    disabled={mode === 'edit'}
                >
                    {children(0)}
                </ModalBlock>,
            );
        case 'file':
            return wrap(
                <label className='grid gap-2 text-sm'>
                    <span>{str(p.label) || t('plugins.surface.choose_file')}</span>
                    <Input
                        type='file'
                        disabled={mode === 'edit'}
                        accept={str(p.accept) || undefined}
                        multiple={Boolean(p.multiple)}
                    />
                </label>,
            );
        default:
            return null;
    }
}

function ModalBlock({
    label,
    title,
    variant,
    disabled,
    children,
}: {
    label: string;
    title: string;
    variant: string;
    disabled: boolean;
    children: React.ReactNode;
}) {
    const [open, setOpen] = useState(false);
    return (
        <>
            <Button
                type='button'
                variant={variant === 'danger' ? 'destructive' : variant === 'primary' ? 'default' : 'outline'}
                disabled={disabled}
                onClick={() => setOpen(true)}
            >
                {label}
            </Button>
            <Dialog open={open} onClose={() => setOpen(false)}>
                <DialogHeader>
                    <DialogTitle>{title || label}</DialogTitle>
                </DialogHeader>
                <DialogContent>
                    <div className='space-y-4'>{children}</div>
                </DialogContent>
            </Dialog>
        </>
    );
}

function ChartBlock({
    props,
    state,
    emptyLabel,
}: {
    props: Record<string, unknown>;
    state?: BoundState;
    emptyLabel: string;
}) {
    const { t } = useTranslation();
    const labelKey = str(props.label_key) || 'label';
    const valueKey = str(props.value_key) || 'value';
    const rows = asRecords(state?.data, str(props.field)).map((row) => ({
        label: asText(row[labelKey]),
        value: Number(row[valueKey] ?? 0) || 0,
    }));
    if (state?.loading) return <p className='text-muted-foreground text-sm'>{t('plugins.surface.loading')}</p>;
    if (rows.length === 0) return <p className='text-muted-foreground text-sm'>{state?.error || emptyLabel}</p>;
    const kind = str(props.chart) || 'bar';
    return (
        <div className='fp-surface h-56 rounded-xl border p-3' data-testid='plugin-builder-chart'>
            <ResponsiveContainer width='100%' height='100%'>
                {kind === 'line' ? (
                    <LineChart data={rows}>
                        <CartesianGrid strokeDasharray='3 3' className='stroke-border' />
                        <XAxis dataKey='label' />
                        <YAxis />
                        <Tooltip />
                        <Line type='monotone' dataKey='value' stroke='currentColor' dot={false} />
                    </LineChart>
                ) : kind === 'pie' ? (
                    <PieChart>
                        <Tooltip />
                        <Pie data={rows} dataKey='value' nameKey='label' innerRadius={40} outerRadius={70} />
                    </PieChart>
                ) : (
                    <BarChart data={rows}>
                        <CartesianGrid strokeDasharray='3 3' className='stroke-border' />
                        <XAxis dataKey='label' />
                        <YAxis />
                        <Tooltip />
                        <Bar dataKey='value' fill='currentColor' radius={[4, 4, 0, 0]} />
                    </BarChart>
                )}
            </ResponsiveContainer>
        </div>
    );
}

function FormBlock({
    block,
    disabled,
    onSubmit,
}: {
    block: BuilderBlock;
    disabled: boolean;
    onSubmit: (payload: Record<string, unknown>) => void;
}) {
    const { t } = useTranslation();
    const fields = (Array.isArray(block.props.fields) ? block.props.fields : []) as {
        name: string;
        label: string;
        type: string;
        placeholder?: string;
        required?: boolean;
        options?: string[];
    }[];
    return (
        <form
            className='fp-surface space-y-4 rounded-xl border p-4'
            onSubmit={(event: FormEvent<HTMLFormElement>) => {
                event.preventDefault();
                if (disabled) return;
                const form = new FormData(event.currentTarget);
                const payload: Record<string, unknown> = {};
                fields.forEach((field) => {
                    payload[field.name] = form.get(field.name);
                });
                onSubmit(payload);
            }}
        >
            {str(block.props.title) && <h3 className='text-base font-semibold'>{str(block.props.title)}</h3>}
            {fields.map((field) => (
                <label key={field.name} className='grid gap-2 text-sm'>
                    <span>{field.label || field.name}</span>
                    {field.type === 'textarea' ? (
                        <Textarea
                            name={field.name}
                            placeholder={field.placeholder}
                            required={field.required}
                            disabled={disabled}
                        />
                    ) : field.type === 'select' ? (
                        <Select name={field.name} required={field.required} disabled={disabled} defaultValue=''>
                            {(field.options ?? []).map((option) => (
                                <option key={option} value={option}>
                                    {option}
                                </option>
                            ))}
                        </Select>
                    ) : (
                        <Input
                            name={field.name}
                            type={field.type === 'toggle' ? 'checkbox' : field.type}
                            placeholder={field.placeholder}
                            required={field.required}
                            disabled={disabled}
                        />
                    )}
                </label>
            ))}
            <Button type='submit' disabled={disabled}>
                {str(block.props.submit) || t('plugins.surface.save')}
            </Button>
        </form>
    );
}

function flattenBlocks(blocks: BuilderBlock[]): BuilderBlock[] {
    const out: BuilderBlock[] = [];
    const walk = (items: BuilderBlock[]) => {
        items.forEach((block) => {
            out.push(block);
            block.children.forEach((column) => walk(column));
        });
    };
    walk(blocks);
    return out;
}

/**
 * Blocks that run their route only when the user acts on them, or that load their own data
 * (a data table owns its query, pagination and refresh requests).
 */
const ACTION_BLOCKS = new Set(['button', 'form', 'toggle', 'select', 'file', 'modal', 'data_table']);

function hasBinding(block: BuilderBlock): boolean {
    if (ACTION_BLOCKS.has(block.type)) return false;
    const source = String(block.props.source ?? '');
    return (
        source === 'route' ||
        source === 'graph' ||
        (Boolean(block.props.route) && source !== 'static') ||
        Boolean(block.props.graph_id && source === 'graph')
    );
}

function str(value: unknown): string {
    return typeof value === 'string' ? value : value == null ? '' : String(value);
}

async function fetchBoundData({
    plugin,
    block,
    source,
    routes,
    spec,
    context,
    extra,
}: {
    plugin: string;
    block: BuilderBlock;
    source: string;
    routes: Record<string, SurfaceRoute>;
    spec: PluginSpec | null;
    context: SurfaceContext;
    extra?: Record<string, unknown>;
}): Promise<unknown> {
    if (source === 'graph') {
        return runGraph({ plugin, graphId: str(block.props.graph_id), routes, spec, context, extra });
    }
    const route = routes[str(block.props.route)];
    if (!route) return null;
    const url = resolvePluginRouteUrl(plugin, route, context);
    if (!url || url.includes('{uuidShort}')) return null;
    const response = await axios({
        method: (route.method || 'GET').toLowerCase(),
        url,
        data: extra,
        withCredentials: true,
    });
    return unwrapData(response.data);
}

async function runGraph({
    plugin,
    graphId,
    routes,
    spec,
    context,
    extra,
}: {
    plugin: string;
    graphId: string;
    routes: Record<string, SurfaceRoute>;
    spec: PluginSpec | null;
    context: SurfaceContext;
    extra?: Record<string, unknown>;
}): Promise<unknown> {
    if (!graphId) return null;
    if (spec) {
        const response = await axios.post(
            '/api/admin/plugin-builder/dry-run',
            { spec, graph_id: graphId, input: extra ?? {} },
            { withCredentials: true },
        );
        const payload = response.data?.data ?? response.data;
        if (payload?.error) throw new Error(String(payload.error));
        return payload?.result ?? payload;
    }
    const match = Object.entries(routes).find(
        ([, route]) => route.path === `_graph/${graphId}` || route.handler === 'graph',
    );
    const route = match?.[1] ?? { area: 'admin', method: 'POST', path: `_graph/${graphId}` };
    const url = resolvePluginRouteUrl(plugin, route, context);
    if (!url || url.includes('{uuidShort}')) return null;
    const response = await axios.post(url, extra ?? {}, { withCredentials: true });
    return unwrapData(response.data);
}

function unwrapData(payload: unknown): unknown {
    if (payload && typeof payload === 'object' && 'data' in (payload as Record<string, unknown>)) {
        return (payload as Record<string, unknown>).data;
    }
    return payload;
}

async function runButton({
    block,
    plugin,
    routes,
    spec,
    context,
    t,
    refreshTable,
}: {
    block: BuilderBlock;
    plugin: string;
    routes: Record<string, SurfaceRoute>;
    spec: PluginSpec | null;
    context: SurfaceContext;
    t: (key: string, params?: Record<string, string>) => string;
    refreshTable?: (tableId: string) => void;
}) {
    const action = str(block.props.action) || 'toast';
    if (action === 'toast') {
        toast.success(str(block.props.message) || t('plugins.surface.done'));
        return;
    }
    if (action === 'confirm' && str(block.props.confirm) && !window.confirm(str(block.props.confirm))) {
        return;
    }
    if (action === 'navigate' && str(block.props.url)) {
        window.location.assign(str(block.props.url));
        return;
    }
    try {
        if (action === 'graph') {
            await runGraph({ plugin, graphId: str(block.props.graph_id), routes, spec, context });
        } else if (action === 'route') {
            await fetchBoundData({
                plugin,
                block: { ...block, props: { ...block.props, source: 'route' } },
                source: 'route',
                routes,
                spec,
                context,
            });
        }
        toast.success(str(block.props.message) || t('plugins.surface.done'));
        refreshTable?.(str(block.props.refresh_table));
    } catch (error) {
        toast.error(getApiErrorMessage(error, t, 'plugins.surface.load_failed'));
    }
}

async function submitForm({
    block,
    plugin,
    routes,
    context,
    t,
    payload,
}: {
    block: BuilderBlock;
    plugin: string;
    routes: Record<string, SurfaceRoute>;
    context: SurfaceContext;
    t: (key: string, params?: Record<string, string>) => string;
    payload: Record<string, unknown>;
}) {
    try {
        const route = routes[str(block.props.route)];
        if (route) {
            const url = resolvePluginRouteUrl(plugin, route, context);
            if (url && !url.includes('{uuidShort}')) {
                await axios({
                    method: (route.method || 'POST').toLowerCase(),
                    url,
                    data: payload,
                    withCredentials: true,
                });
            }
        }
        toast.success(t('plugins.surface.saved'));
    } catch (error) {
        toast.error(getApiErrorMessage(error, t, 'plugins.surface.load_failed'));
    }
}
