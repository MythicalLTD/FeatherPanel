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

import { useMemo, useState } from 'react';
import {
    AlertTriangle,
    Columns2,
    GripVertical,
    Heading,
    Minus,
    Monitor,
    Plus,
    Smartphone,
    Square,
    Tablet,
    Trash2,
    Type,
} from 'lucide-react';
import { Button } from '@/components/featherui/Button';
import { Input } from '@/components/featherui/Input';
import { Textarea } from '@/components/featherui/Textarea';
import { Label } from '@/components/ui/label';
import { Select } from '@/components/ui/select-native';
import { Switch } from '@/components/ui/switch';
import { useTranslation } from '@/contexts/TranslationContext';
import { cn } from '@/lib/utils';
import {
    type BlockType,
    type BuilderBlock,
    type BuilderCatalog,
    type PageSurface,
    type PluginSpec,
    type SurfaceRef,
    type WidgetSurface,
    canDropAt,
    childSlotCount,
    createBlock,
    findBlock,
    insertBlock,
    isContainer,
    moveBlock,
    removeBlock,
    strProp,
    uniqueId,
    updateBlockProps,
} from '@/lib/plugin-builder';
import { PluginSurfaceRenderer } from '@/components/plugins/PluginSurfaceRenderer';

const DND_MIME = 'application/x-fp-plugin-builder';

type DragPayload = { kind: 'new'; type: BlockType } | { kind: 'move'; id: string };

function readPayload(event: React.DragEvent): DragPayload | null {
    const raw = event.dataTransfer.getData(DND_MIME) || event.dataTransfer.getData('text/plain');
    if (!raw) return null;
    try {
        const parsed = JSON.parse(raw) as DragPayload;
        if (parsed.kind === 'new' || parsed.kind === 'move') return parsed;
    } catch {
        return null;
    }
    return null;
}

function setPayload(event: React.DragEvent, payload: DragPayload, effect: 'copy' | 'move'): void {
    const raw = JSON.stringify(payload);
    event.dataTransfer.setData(DND_MIME, raw);
    event.dataTransfer.setData('text/plain', raw);
    event.dataTransfer.effectAllowed = effect;
}

interface BuilderCanvasProps {
    spec: PluginSpec;
    catalog: BuilderCatalog | null;
    surface: SurfaceRef | null;
    selectedBlockId: string | null;
    onSpecChange: (spec: PluginSpec) => void;
    onSurfaceChange: (surface: SurfaceRef | null) => void;
    onSelectBlock: (id: string | null) => void;
}

export function BuilderCanvas({
    spec,
    catalog,
    surface,
    selectedBlockId,
    onSpecChange,
    onSurfaceChange,
    onSelectBlock,
}: BuilderCanvasProps) {
    const { t } = useTranslation();
    const current = useMemo(() => {
        if (!surface) return null;
        return surface.kind === 'page'
            ? (spec.pages.find((item) => item.id === surface.id) ?? null)
            : (spec.widgets.find((item) => item.id === surface.id) ?? null);
    }, [spec, surface]);

    const blocks = current?.blocks ?? [];

    const patchSurface = (patch: Partial<PageSurface & WidgetSurface>, nextBlocks?: BuilderBlock[]) => {
        if (!surface) return;
        const apply = <T extends { id: string; blocks: BuilderBlock[] }>(items: T[]): T[] =>
            items.map((item) =>
                item.id === surface.id ? { ...item, ...patch, blocks: nextBlocks ?? item.blocks } : item,
            );
        onSpecChange(
            surface.kind === 'page' ? { ...spec, pages: apply(spec.pages) } : { ...spec, widgets: apply(spec.widgets) },
        );
    };

    const setBlocks = (next: BuilderBlock[]) => patchSurface({}, next);

    const applyDrop = (payload: DragPayload, targetId: string | null, column: number, depthOfTarget: number) => {
        const moving = payload.kind === 'move' ? findBlock(blocks, payload.id) : null;
        if (!canDropAt(blocks, moving, targetId, depthOfTarget)) return;
        if (payload.kind === 'new') {
            setBlocks(insertBlock(blocks, createBlock(payload.type), targetId, column));
            return;
        }
        if (moving) setBlocks(moveBlock(blocks, moving.id, targetId, column));
    };

    const addFromPalette = (type: BlockType) => {
        if (!surface) return;
        const selected = selectedBlockId ? findBlock(blocks, selectedBlockId) : null;
        if (selected && isContainer(selected.type) && canDropAt(blocks, null, selected.id, 0)) {
            setBlocks(insertBlock(blocks, createBlock(type), selected.id, 0));
            return;
        }
        setBlocks(insertBlock(blocks, createBlock(type), null, 0));
    };

    const [device, setDevice] = useState<'desktop' | 'tablet' | 'mobile'>('desktop');
    const frameClass = device === 'mobile' ? 'max-w-[390px]' : device === 'tablet' ? 'max-w-[768px]' : 'max-w-none';
    const routeMap = useMemo(
        () =>
            Object.fromEntries(
                spec.routes.map((route) => [
                    route.id,
                    { area: route.area, method: route.method, path: route.path, handler: route.handler },
                ]),
            ),
        [spec.routes],
    );

    return (
        <div className='grid gap-4 xl:grid-cols-[220px_minmax(0,1fr)_280px]' data-testid='plugin-builder-canvas-layout'>
            <div className='space-y-4'>
                <SurfaceList
                    spec={spec}
                    surface={surface}
                    onSpecChange={onSpecChange}
                    onSurfaceChange={onSurfaceChange}
                    onSelectBlock={onSelectBlock}
                />
                <BlockPalette catalog={catalog} disabled={!surface} onAdd={addFromPalette} />
            </div>
            <div className='space-y-4'>
                <div className='flex flex-wrap gap-2'>
                    <Button
                        type='button'
                        size='sm'
                        variant={device === 'desktop' ? 'selected' : 'outline'}
                        data-testid='plugin-builder-device-desktop'
                        onClick={() => setDevice('desktop')}
                    >
                        <Monitor className='mr-2 h-4 w-4' />
                        {t('admin.dev.plugin_builder.preview.desktop')}
                    </Button>
                    <Button
                        type='button'
                        size='sm'
                        variant={device === 'tablet' ? 'selected' : 'outline'}
                        data-testid='plugin-builder-device-tablet'
                        onClick={() => setDevice('tablet')}
                    >
                        <Tablet className='mr-2 h-4 w-4' />
                        {t('admin.dev.plugin_builder.preview.tablet')}
                    </Button>
                    <Button
                        type='button'
                        size='sm'
                        variant={device === 'mobile' ? 'selected' : 'outline'}
                        data-testid='plugin-builder-device-mobile'
                        onClick={() => setDevice('mobile')}
                    >
                        <Smartphone className='mr-2 h-4 w-4' />
                        {t('admin.dev.plugin_builder.preview.mobile')}
                    </Button>
                </div>
                <div className={cn('mx-auto w-full', frameClass)}>
                    <DropZone
                        disabled={!surface}
                        emptyLabel={
                            surface
                                ? t('admin.dev.plugin_builder.canvas.empty')
                                : t('admin.dev.plugin_builder.canvas.no_surface')
                        }
                        onDropPayload={(payload) => applyDrop(payload, null, 0, -1)}
                        className='fp-surface min-h-[480px] rounded-lg border p-4'
                        testId='plugin-builder-canvas'
                    >
                        {blocks.map((block) => (
                            <CanvasBlock
                                key={block.id}
                                block={block}
                                depth={0}
                                selectedId={selectedBlockId}
                                onSelect={onSelectBlock}
                                onDropAt={applyDrop}
                                onRemove={(id) => {
                                    setBlocks(removeBlock(blocks, id));
                                    if (selectedBlockId === id) onSelectBlock(null);
                                }}
                            />
                        ))}
                    </DropZone>
                </div>
                {surface && blocks.length > 0 && (
                    <div
                        className={cn('fp-surface mx-auto w-full rounded-lg border p-4', frameClass)}
                        data-testid='plugin-builder-native-preview'
                    >
                        <PluginSurfaceRenderer
                            plugin={spec.meta.identifier}
                            blocks={blocks}
                            routes={routeMap}
                            graphs={spec.graphs ?? []}
                            spec={spec}
                            mode='preview'
                            selectedId={selectedBlockId}
                            onSelect={onSelectBlock}
                            testId={false}
                        />
                    </div>
                )}
            </div>
            <Inspector
                spec={spec}
                catalog={catalog}
                surface={surface}
                current={current}
                selectedBlockId={selectedBlockId}
                onPatchSurface={patchSurface}
                onUpdateProps={(id, props) => setBlocks(updateBlockProps(blocks, id, props))}
            />
        </div>
    );
}

function SurfaceList({
    spec,
    surface,
    onSpecChange,
    onSurfaceChange,
    onSelectBlock,
}: {
    spec: PluginSpec;
    surface: SurfaceRef | null;
    onSpecChange: (spec: PluginSpec) => void;
    onSurfaceChange: (surface: SurfaceRef | null) => void;
    onSelectBlock: (id: string | null) => void;
}) {
    const { t } = useTranslation();

    const addPage = () => {
        const id = uniqueId(
            'page',
            spec.pages.map((item) => item.id),
        );
        const page = { ...{ ...spec, pages: [] }.pages, ...defaultPage(id) };
        onSpecChange({ ...spec, pages: [...spec.pages, page] });
        onSurfaceChange({ kind: 'page', id });
        onSelectBlock(null);
    };

    const addWidget = () => {
        const id = uniqueId(
            'widget',
            spec.widgets.map((item) => item.id),
        );
        const widget = defaultWidget(id);
        onSpecChange({ ...spec, widgets: [...spec.widgets, widget] });
        onSurfaceChange({ kind: 'widget', id });
        onSelectBlock(null);
    };

    const removeSurface = (kind: 'page' | 'widget', id: string) => {
        const next =
            kind === 'page'
                ? { ...spec, pages: spec.pages.filter((item) => item.id !== id) }
                : { ...spec, widgets: spec.widgets.filter((item) => item.id !== id) };
        onSpecChange(next);
        if (surface?.kind === kind && surface.id === id) {
            const fallback = next.pages[0]
                ? ({ kind: 'page', id: next.pages[0].id } as SurfaceRef)
                : next.widgets[0]
                  ? ({ kind: 'widget', id: next.widgets[0].id } as SurfaceRef)
                  : null;
            onSurfaceChange(fallback);
            onSelectBlock(null);
        }
    };

    return (
        <div className='fp-surface space-y-3 rounded-lg border p-3'>
            <div className='flex items-center justify-between'>
                <h3 className='text-sm font-semibold'>{t('admin.dev.plugin_builder.surfaces.pages')}</h3>
                <Button
                    aria-label={t('common.add')}
                    type='button'
                    size='sm'
                    variant='outline'
                    onClick={addPage}
                    data-testid='plugin-builder-add-page'
                >
                    <Plus className='h-3.5 w-3.5' />
                </Button>
            </div>
            <ul className='space-y-1'>
                {spec.pages.map((page) => (
                    <SurfaceButton
                        key={page.id}
                        label={page.title || page.id}
                        hint={page.area}
                        active={surface?.kind === 'page' && surface.id === page.id}
                        onClick={() => {
                            onSurfaceChange({ kind: 'page', id: page.id });
                            onSelectBlock(null);
                        }}
                        onRemove={() => removeSurface('page', page.id)}
                    />
                ))}
            </ul>
            <div className='flex items-center justify-between pt-2'>
                <h3 className='text-sm font-semibold'>{t('admin.dev.plugin_builder.surfaces.widgets')}</h3>
                <Button
                    aria-label={t('common.add')}
                    type='button'
                    size='sm'
                    variant='outline'
                    onClick={addWidget}
                    data-testid='plugin-builder-add-widget'
                >
                    <Plus className='h-3.5 w-3.5' />
                </Button>
            </div>
            <ul className='space-y-1'>
                {spec.widgets.map((widget) => (
                    <SurfaceButton
                        key={widget.id}
                        label={widget.title || widget.id}
                        hint={widget.page}
                        active={surface?.kind === 'widget' && surface.id === widget.id}
                        onClick={() => {
                            onSurfaceChange({ kind: 'widget', id: widget.id });
                            onSelectBlock(null);
                        }}
                        onRemove={() => removeSurface('widget', widget.id)}
                    />
                ))}
            </ul>
        </div>
    );
}

function defaultPage(id: string): PageSurface {
    return {
        id,
        title: 'Overview',
        area: 'admin',
        path: `/${id}`,
        icon: 'puzzle',
        description: '',
        group: '',
        permission: '',
        allowed_spells: [],
        blocks: [],
    };
}

function defaultWidget(id: string): WidgetSurface {
    return {
        id,
        title: 'Widget',
        page: 'dashboard',
        location: 'after-header',
        size: 'full',
        card: true,
        min_height: 120,
        priority: 100,
        blocks: [],
    };
}

function SurfaceButton({
    label,
    hint,
    active,
    onClick,
    onRemove,
}: {
    label: string;
    hint: string;
    active: boolean;
    onClick: () => void;
    onRemove: () => void;
}) {
    const { t } = useTranslation();
    return (
        <li>
            <div
                className={cn(
                    'flex items-center gap-1 rounded-lg border px-2 py-1.5 text-left text-sm',
                    active ? 'border-primary/40 bg-primary/5' : 'bg-muted/40 border-transparent',
                )}
            >
                <button type='button' className='min-w-0 flex-1 text-left' onClick={onClick}>
                    <div className='truncate font-medium'>{label}</div>
                    <div className='text-muted-foreground truncate text-xs'>{hint}</div>
                </button>
                <Button
                    aria-label={t('common.remove')}
                    type='button'
                    size='sm'
                    variant='ghost'
                    className='h-7 w-7 p-0'
                    onClick={onRemove}
                >
                    <Trash2 className='h-3.5 w-3.5' />
                </Button>
            </div>
        </li>
    );
}

function BlockPalette({
    catalog,
    disabled,
    onAdd,
}: {
    catalog: BuilderCatalog | null;
    disabled: boolean;
    onAdd: (type: BlockType) => void;
}) {
    const { t } = useTranslation();
    const groups = useMemo(() => {
        const items = catalog?.components ?? [];
        const map = new Map<string, typeof items>();
        for (const item of items) {
            const list = map.get(item.group) ?? [];
            list.push(item);
            map.set(item.group, list);
        }
        return Array.from(map.entries());
    }, [catalog]);

    return (
        <div className='fp-surface space-y-3 rounded-lg border p-3' data-testid='plugin-builder-palette'>
            <h3 className='text-sm font-semibold'>{t('admin.dev.plugin_builder.palette.title')}</h3>
            <p className='text-muted-foreground text-xs'>{t('admin.dev.plugin_builder.palette.hint')}</p>
            {groups.map(([group, items]) => (
                <div key={group} className='space-y-1'>
                    <div className='text-muted-foreground text-xs font-medium'>{group}</div>
                    {items.map((item) => (
                        <button
                            key={item.id}
                            type='button'
                            disabled={disabled}
                            draggable={!disabled}
                            onDragStart={(event) =>
                                setPayload(event, { kind: 'new', type: item.id as BlockType }, 'copy')
                            }
                            onClick={() => onAdd(item.id as BlockType)}
                            className='hover:bg-muted/70 flex w-full items-start gap-2 rounded-lg border border-transparent px-2 py-1.5 text-left text-sm disabled:opacity-50'
                            data-testid={`plugin-builder-palette-${item.id}`}
                        >
                            <GripVertical className='text-muted-foreground mt-0.5 h-3.5 w-3.5 shrink-0' />
                            <span className='min-w-0'>
                                <span className='block font-medium'>{item.name}</span>
                                <span className='text-muted-foreground block text-xs'>{item.description}</span>
                            </span>
                        </button>
                    ))}
                </div>
            ))}
        </div>
    );
}

function DropZone({
    children,
    onDropPayload,
    className,
    emptyLabel,
    disabled,
    testId,
}: {
    children: React.ReactNode;
    onDropPayload: (payload: DragPayload) => void;
    className?: string;
    emptyLabel?: string;
    disabled?: boolean;
    testId?: string;
}) {
    const [over, setOver] = useState(false);
    const hasChildren = Array.isArray(children) ? children.length > 0 : Boolean(children);

    return (
        <div
            data-testid={testId}
            className={cn(className, over && !disabled && 'border-primary/50 bg-primary/5', 'space-y-2')}
            onDragOver={(event) => {
                if (disabled) return;
                event.preventDefault();
                event.stopPropagation();
                setOver(true);
            }}
            onDragLeave={() => setOver(false)}
            onDrop={(event) => {
                if (disabled) return;
                event.preventDefault();
                event.stopPropagation();
                setOver(false);
                const payload = readPayload(event);
                if (payload) onDropPayload(payload);
            }}
        >
            {!hasChildren && emptyLabel && (
                <div className='text-muted-foreground flex min-h-[120px] items-center justify-center text-sm'>
                    {emptyLabel}
                </div>
            )}
            {children}
        </div>
    );
}

function CanvasBlock({
    block,
    depth,
    selectedId,
    onSelect,
    onDropAt,
    onRemove,
}: {
    block: BuilderBlock;
    depth: number;
    selectedId: string | null;
    onSelect: (id: string) => void;
    onDropAt: (payload: DragPayload, targetId: string | null, column: number, depthOfTarget: number) => void;
    onRemove: (id: string) => void;
}) {
    const { t } = useTranslation();
    const selected = selectedId === block.id;
    const label = blockPreview(block);

    return (
        <div
            className={cn(
                'bg-background/80 rounded-lg border p-2',
                selected ? 'border-primary/50' : 'border-border/70',
            )}
            onClick={(event) => {
                event.stopPropagation();
                onSelect(block.id);
            }}
            draggable
            onDragStart={(event) => {
                event.stopPropagation();
                setPayload(event, { kind: 'move', id: block.id }, 'move');
            }}
            data-testid={`plugin-builder-block-${block.type}`}
        >
            <div className='flex items-center gap-2'>
                <GripVertical className='text-muted-foreground h-3.5 w-3.5 shrink-0' />
                <BlockGlyph type={block.type} />
                <div className='min-w-0 flex-1'>
                    <div className='text-muted-foreground text-xs font-medium'>
                        {t(`admin.dev.plugin_builder.blocks.${block.type}`)}
                    </div>
                    {label && <div className='truncate text-sm'>{label}</div>}
                </div>
                <Button
                    aria-label={t('common.delete')}
                    type='button'
                    size='sm'
                    variant='ghost'
                    className='h-7 w-7 p-0'
                    onClick={(event) => {
                        event.stopPropagation();
                        onRemove(block.id);
                    }}
                >
                    <Trash2 className='h-3.5 w-3.5' />
                </Button>
            </div>
            {isContainer(block.type) && (
                <div
                    className={cn(
                        'mt-2 grid gap-2',
                        block.type === 'grid' && childSlotCount(block.type, block.props) === 3
                            ? 'grid-cols-3'
                            : block.type === 'grid' && childSlotCount(block.type, block.props) >= 4
                              ? 'grid-cols-4'
                              : block.type === 'grid'
                                ? 'grid-cols-2'
                                : 'grid-cols-1',
                    )}
                >
                    {(block.children.length
                        ? block.children
                        : Array.from({ length: childSlotCount(block.type, block.props) || 1 }, () => [])
                    ).map((column, columnIndex) => (
                        <DropZone
                            key={`${block.id}-${columnIndex}`}
                            className='min-h-[72px] rounded-lg border border-dashed p-2'
                            emptyLabel={t('admin.dev.plugin_builder.canvas.drop_here')}
                            onDropPayload={(payload) => onDropAt(payload, block.id, columnIndex, depth)}
                        >
                            {column.map((child) => (
                                <CanvasBlock
                                    key={child.id}
                                    block={child}
                                    depth={depth + 1}
                                    selectedId={selectedId}
                                    onSelect={onSelect}
                                    onDropAt={onDropAt}
                                    onRemove={onRemove}
                                />
                            ))}
                        </DropZone>
                    ))}
                </div>
            )}
        </div>
    );
}

function BlockGlyph({ type }: { type: string }) {
    const className = 'text-muted-foreground h-3.5 w-3.5 shrink-0';
    if (type === 'heading') return <Heading className={className} />;
    if (type === 'text') return <Type className={className} />;
    if (type === 'grid') return <Columns2 className={className} />;
    if (type === 'alert') return <AlertTriangle className={className} />;
    if (type === 'divider') return <Minus className={className} />;
    return <Square className={className} />;
}

function blockPreview(block: BuilderBlock): string {
    return (
        strProp(block.props, 'title') ||
        strProp(block.props, 'text') ||
        strProp(block.props, 'label') ||
        strProp(block.props, 'value') ||
        ''
    );
}

function Inspector({
    spec,
    catalog,
    surface,
    current,
    selectedBlockId,
    onPatchSurface,
    onUpdateProps,
}: {
    spec: PluginSpec;
    catalog: BuilderCatalog | null;
    surface: SurfaceRef | null;
    current: PageSurface | WidgetSurface | null;
    selectedBlockId: string | null;
    onPatchSurface: (patch: Partial<PageSurface & WidgetSurface>) => void;
    onUpdateProps: (id: string, props: Record<string, unknown>) => void;
}) {
    const { t } = useTranslation();
    const selected = selectedBlockId && current ? findBlock(current.blocks, selectedBlockId) : null;

    return (
        <div className='fp-surface space-y-4 rounded-lg border p-3' data-testid='plugin-builder-inspector'>
            <h3 className='text-sm font-semibold'>
                {selected
                    ? t('admin.dev.plugin_builder.inspector.block')
                    : t('admin.dev.plugin_builder.inspector.surface')}
            </h3>
            {!current && (
                <p className='text-muted-foreground text-sm'>{t('admin.dev.plugin_builder.inspector.empty')}</p>
            )}
            {current && !selected && surface?.kind === 'page' && (
                <PageFields page={current as PageSurface} catalog={catalog} onChange={onPatchSurface} />
            )}
            {current && !selected && surface?.kind === 'widget' && (
                <WidgetFields widget={current as WidgetSurface} catalog={catalog} onChange={onPatchSurface} />
            )}
            {selected && (
                <BlockFields
                    block={selected}
                    spec={spec}
                    catalog={catalog}
                    onChange={(props) => onUpdateProps(selected.id, props)}
                />
            )}
        </div>
    );
}

function GraphSelect({
    spec,
    value,
    onChange,
}: {
    spec: PluginSpec;
    value: string;
    onChange: (value: string) => void;
}) {
    const { t } = useTranslation();
    return (
        <Select value={value} onChange={(e) => onChange(e.target.value)}>
            <option value=''>{t('admin.dev.plugin_builder.fields.choose_graph')}</option>
            {(spec.graphs ?? []).map((graph) => (
                <option key={graph.id} value={graph.id}>
                    {graph.name || graph.id}
                </option>
            ))}
        </Select>
    );
}

function BindingFields({
    spec,
    props,
    set,
}: {
    spec: PluginSpec;
    props: Record<string, unknown>;
    set: (key: string, value: unknown) => void;
}) {
    const { t } = useTranslation();
    const source = strProp(
        props,
        'source',
        strProp(props, 'graph_id') ? 'graph' : strProp(props, 'route') ? 'route' : 'static',
    );
    return (
        <>
            <Field label={t('admin.dev.plugin_builder.fields.source')}>
                <Select value={source} onChange={(e) => set('source', e.target.value)}>
                    <option value='static'>{t('admin.dev.plugin_builder.fields.source_static')}</option>
                    <option value='route'>{t('admin.dev.plugin_builder.fields.source_route')}</option>
                    <option value='graph'>{t('admin.dev.plugin_builder.fields.source_graph')}</option>
                </Select>
            </Field>
            {source === 'route' && (
                <Field label={t('admin.dev.plugin_builder.fields.route')}>
                    <Select value={strProp(props, 'route')} onChange={(e) => set('route', e.target.value)}>
                        <option value=''>{t('admin.dev.plugin_builder.fields.no_route')}</option>
                        {spec.routes.map((route) => (
                            <option key={route.id} value={route.id}>
                                {route.id}
                            </option>
                        ))}
                    </Select>
                </Field>
            )}
            {source === 'graph' && (
                <Field label={t('admin.dev.plugin_builder.fields.graph')}>
                    <GraphSelect spec={spec} value={strProp(props, 'graph_id')} onChange={(v) => set('graph_id', v)} />
                </Field>
            )}
            <Field label={t('admin.dev.plugin_builder.fields.field')}>
                <Input value={strProp(props, 'field')} onChange={(e) => set('field', e.target.value)} />
            </Field>
        </>
    );
}

function collectBlocksByType(spec: PluginSpec, types: string[]): string[] {
    const ids: string[] = [];
    const walk = (blocks: BuilderBlock[]) => {
        for (const block of blocks) {
            if (types.includes(block.type)) ids.push(block.id);
            for (const slot of block.children ?? []) walk(slot);
        }
    };
    for (const page of spec.pages ?? []) walk(page.blocks ?? []);
    for (const widget of spec.widgets ?? []) walk(widget.blocks ?? []);
    return ids;
}

function collectTableBlockIds(spec: PluginSpec): string[] {
    return collectBlocksByType(spec, ['table', 'data_table']);
}

function collectDetailPanelIds(spec: PluginSpec): string[] {
    return collectBlocksByType(spec, ['detail_panel']);
}

function Field({ label, hint, children }: { label: string; hint?: string; children: React.ReactNode }) {
    return (
        <div className='space-y-1.5'>
            <Label className='text-xs font-semibold'>{label}</Label>
            {hint ? <p className='text-muted-foreground text-xs leading-snug'>{hint}</p> : null}
            {children}
        </div>
    );
}

function PageFields({
    page,
    catalog,
    onChange,
}: {
    page: PageSurface;
    catalog: BuilderCatalog | null;
    onChange: (patch: Partial<PageSurface>) => void;
}) {
    const { t } = useTranslation();
    return (
        <div className='space-y-3'>
            <Field label={t('admin.dev.plugin_builder.fields.id')}>
                <Input value={page.id} disabled />
            </Field>
            <Field label={t('admin.dev.plugin_builder.fields.title')}>
                <Input value={page.title} onChange={(e) => onChange({ title: e.target.value })} />
            </Field>
            <Field label={t('admin.dev.plugin_builder.fields.area')}>
                <Select value={page.area} onChange={(e) => onChange({ area: e.target.value })}>
                    {(catalog?.page_areas ?? []).map((item) => (
                        <option key={item.id} value={item.id}>
                            {item.name}
                        </option>
                    ))}
                </Select>
            </Field>
            <Field label={t('admin.dev.plugin_builder.fields.path')}>
                <Input value={page.path} onChange={(e) => onChange({ path: e.target.value })} />
            </Field>
            <Field label={t('admin.dev.plugin_builder.fields.icon')}>
                <Select value={page.icon} onChange={(e) => onChange({ icon: e.target.value })}>
                    {(catalog?.icons ?? ['puzzle']).map((icon) => (
                        <option key={icon} value={icon}>
                            {icon}
                        </option>
                    ))}
                </Select>
            </Field>
            <Field label={t('admin.dev.plugin_builder.fields.description')}>
                <Textarea value={page.description} onChange={(e) => onChange({ description: e.target.value })} />
            </Field>
            <Field label={t('admin.dev.plugin_builder.fields.permission')}>
                <Input value={page.permission} onChange={(e) => onChange({ permission: e.target.value })} />
            </Field>
        </div>
    );
}

function WidgetFields({
    widget,
    catalog,
    onChange,
}: {
    widget: WidgetSurface;
    catalog: BuilderCatalog | null;
    onChange: (patch: Partial<WidgetSurface>) => void;
}) {
    const { t } = useTranslation();
    return (
        <div className='space-y-3'>
            <Field label={t('admin.dev.plugin_builder.fields.id')}>
                <Input value={widget.id} disabled />
            </Field>
            <Field label={t('admin.dev.plugin_builder.fields.title')}>
                <Input value={widget.title} onChange={(e) => onChange({ title: e.target.value })} />
            </Field>
            <Field label={t('admin.dev.plugin_builder.fields.page')}>
                <Select value={widget.page} onChange={(e) => onChange({ page: e.target.value })}>
                    {(catalog?.widget_pages ?? []).map((item) => (
                        <option key={item.id} value={item.id}>
                            {item.group ? `${item.group}: ${item.name}` : item.name}
                        </option>
                    ))}
                </Select>
            </Field>
            <Field label={t('admin.dev.plugin_builder.fields.location')}>
                <Select value={widget.location} onChange={(e) => onChange({ location: e.target.value })}>
                    {(catalog?.widget_locations ?? []).map((item) => (
                        <option key={item.id} value={item.id}>
                            {item.name}
                        </option>
                    ))}
                </Select>
            </Field>
            <Field label={t('admin.dev.plugin_builder.fields.size')}>
                <Select value={widget.size} onChange={(e) => onChange({ size: e.target.value })}>
                    {(catalog?.widget_sizes ?? ['full', 'half', 'third', 'quarter']).map((size) => (
                        <option key={size} value={size}>
                            {size}
                        </option>
                    ))}
                </Select>
            </Field>
            <div className='flex items-center justify-between gap-2'>
                <Label className='text-xs font-semibold'>{t('admin.dev.plugin_builder.fields.card')}</Label>
                <Switch checked={widget.card} onCheckedChange={(checked) => onChange({ card: checked })} />
            </div>
        </div>
    );
}

function BlockFields({
    block,
    spec,
    onChange,
}: {
    block: BuilderBlock;
    spec: PluginSpec;
    catalog: BuilderCatalog | null;
    onChange: (props: Record<string, unknown>) => void;
}) {
    const { t } = useTranslation();
    const p = block.props;
    const set = (key: string, value: unknown) => onChange({ [key]: value });
    const routes = spec.routes;
    const settings = spec.settings;
    const tones = ['neutral', 'info', 'success', 'warning', 'danger'];

    const routeSelect = (value: string, onValue: (v: string) => void) => (
        <Select value={value} onChange={(e) => onValue(e.target.value)}>
            <option value=''>{t('admin.dev.plugin_builder.fields.no_route')}</option>
            {routes.map((route) => (
                <option key={route.id} value={route.id}>
                    {route.id}
                </option>
            ))}
        </Select>
    );

    const settingSelect = (value: string, onValue: (v: string) => void) => (
        <Select value={value} onChange={(e) => onValue(e.target.value)}>
            <option value=''>{t('admin.dev.plugin_builder.fields.no_setting')}</option>
            {settings.map((setting) => (
                <option key={setting.name} value={setting.name}>
                    {setting.display_name || setting.name}
                </option>
            ))}
        </Select>
    );

    return (
        <div className='space-y-3'>
            {(block.type === 'section' ||
                block.type === 'alert' ||
                block.type === 'code' ||
                block.type === 'embed' ||
                block.type === 'form') && (
                <Field label={t('admin.dev.plugin_builder.fields.title')}>
                    <Input value={strProp(p, 'title')} onChange={(e) => set('title', e.target.value)} />
                </Field>
            )}
            {block.type === 'section' && (
                <Field label={t('admin.dev.plugin_builder.fields.description')}>
                    <Textarea value={strProp(p, 'description')} onChange={(e) => set('description', e.target.value)} />
                </Field>
            )}
            {(block.type === 'heading' || block.type === 'text' || block.type === 'code') && (
                <Field label={t('admin.dev.plugin_builder.fields.text')}>
                    {block.type === 'heading' ? (
                        <Input value={strProp(p, 'text')} onChange={(e) => set('text', e.target.value)} />
                    ) : (
                        <Textarea value={strProp(p, 'text')} onChange={(e) => set('text', e.target.value)} rows={6} />
                    )}
                </Field>
            )}
            {block.type === 'heading' && (
                <Field label={t('admin.dev.plugin_builder.fields.level')}>
                    <Select value={String(p.level ?? 2)} onChange={(e) => set('level', Number(e.target.value))}>
                        <option value='1'>H1</option>
                        <option value='2'>H2</option>
                        <option value='3'>H3</option>
                    </Select>
                </Field>
            )}
            {block.type === 'grid' && (
                <Field label={t('admin.dev.plugin_builder.fields.columns')}>
                    <Select value={String(p.columns ?? 2)} onChange={(e) => set('columns', Number(e.target.value))}>
                        <option value='2'>2</option>
                        <option value='3'>3</option>
                        <option value='4'>4</option>
                    </Select>
                </Field>
            )}
            {block.type === 'stack' && (
                <>
                    <Field label={t('admin.dev.plugin_builder.fields.direction')}>
                        <Select
                            value={strProp(p, 'direction', 'vertical')}
                            onChange={(e) => set('direction', e.target.value)}
                        >
                            <option value='vertical'>{t('admin.dev.plugin_builder.fields.vertical')}</option>
                            <option value='horizontal'>{t('admin.dev.plugin_builder.fields.horizontal')}</option>
                        </Select>
                    </Field>
                    <Field label={t('admin.dev.plugin_builder.fields.gap')}>
                        <Select value={strProp(p, 'gap', 'md')} onChange={(e) => set('gap', e.target.value)}>
                            <option value='sm'>sm</option>
                            <option value='md'>md</option>
                            <option value='lg'>lg</option>
                        </Select>
                    </Field>
                </>
            )}
            {block.type === 'tabs' && (
                <Field label={t('admin.dev.plugin_builder.fields.tabs')}>
                    <Textarea
                        value={(Array.isArray(p.tabs) ? (p.tabs as { label?: string }[]) : [])
                            .map((tab) => tab.label ?? '')
                            .join('\n')}
                        onChange={(e) =>
                            set(
                                'tabs',
                                e.target.value
                                    .split('\n')
                                    .filter(Boolean)
                                    .map((label, index) => ({
                                        id: `tab_${index + 1}`,
                                        label,
                                    })),
                            )
                        }
                    />
                </Field>
            )}
            {block.type === 'stat' && (
                <>
                    <Field label={t('admin.dev.plugin_builder.fields.label')}>
                        <Input value={strProp(p, 'label')} onChange={(e) => set('label', e.target.value)} />
                    </Field>
                    <Field label={t('admin.dev.plugin_builder.fields.value')}>
                        <Input value={strProp(p, 'value')} onChange={(e) => set('value', e.target.value)} />
                    </Field>
                    <Field label={t('admin.dev.plugin_builder.fields.hint')}>
                        <Input value={strProp(p, 'hint')} onChange={(e) => set('hint', e.target.value)} />
                    </Field>
                </>
            )}
            {(block.type === 'stat' ||
                block.type === 'table' ||
                block.type === 'data_table' ||
                block.type === 'code' ||
                block.type === 'list' ||
                block.type === 'chart') && <BindingFields spec={spec} props={p} set={set} />}
            {block.type === 'list' && (
                <>
                    <Field label={t('admin.dev.plugin_builder.fields.title_key')}>
                        <Input value={strProp(p, 'title_key')} onChange={(e) => set('title_key', e.target.value)} />
                    </Field>
                    <Field label={t('admin.dev.plugin_builder.fields.subtitle_key')}>
                        <Input
                            value={strProp(p, 'subtitle_key')}
                            onChange={(e) => set('subtitle_key', e.target.value)}
                        />
                    </Field>
                </>
            )}
            {block.type === 'chart' && (
                <>
                    <Field label={t('admin.dev.plugin_builder.fields.chart')}>
                        <Select value={strProp(p, 'chart', 'bar')} onChange={(e) => set('chart', e.target.value)}>
                            <option value='bar'>bar</option>
                            <option value='line'>line</option>
                            <option value='pie'>pie</option>
                        </Select>
                    </Field>
                    <Field label={t('admin.dev.plugin_builder.fields.label_key')}>
                        <Input value={strProp(p, 'label_key')} onChange={(e) => set('label_key', e.target.value)} />
                    </Field>
                    <Field label={t('admin.dev.plugin_builder.fields.value_key')}>
                        <Input value={strProp(p, 'value_key')} onChange={(e) => set('value_key', e.target.value)} />
                    </Field>
                </>
            )}
            {block.type === 'image' && (
                <>
                    <Field label={t('admin.dev.plugin_builder.fields.src')}>
                        <Input value={strProp(p, 'src')} onChange={(e) => set('src', e.target.value)} />
                    </Field>
                    <Field label={t('admin.dev.plugin_builder.fields.alt')}>
                        <Input value={strProp(p, 'alt')} onChange={(e) => set('alt', e.target.value)} />
                    </Field>
                    <Field label={t('admin.dev.plugin_builder.fields.fit')}>
                        <Select value={strProp(p, 'fit', 'contain')} onChange={(e) => set('fit', e.target.value)}>
                            <option value='contain'>contain</option>
                            <option value='cover'>cover</option>
                        </Select>
                    </Field>
                </>
            )}
            {block.type === 'modal' && (
                <>
                    <Field label={t('admin.dev.plugin_builder.fields.label')}>
                        <Input value={strProp(p, 'label')} onChange={(e) => set('label', e.target.value)} />
                    </Field>
                    <Field label={t('admin.dev.plugin_builder.fields.title')}>
                        <Input value={strProp(p, 'title')} onChange={(e) => set('title', e.target.value)} />
                    </Field>
                </>
            )}
            {block.type === 'file' && (
                <>
                    <Field label={t('admin.dev.plugin_builder.fields.label')}>
                        <Input value={strProp(p, 'label')} onChange={(e) => set('label', e.target.value)} />
                    </Field>
                    <Field label={t('admin.dev.plugin_builder.fields.accept')}>
                        <Input value={strProp(p, 'accept')} onChange={(e) => set('accept', e.target.value)} />
                    </Field>
                    <BindingFields spec={spec} props={p} set={set} />
                </>
            )}
            {block.type === 'table' && (
                <>
                    <Field label={t('admin.dev.plugin_builder.fields.empty')}>
                        <Input value={strProp(p, 'empty')} onChange={(e) => set('empty', e.target.value)} />
                    </Field>
                    <div className='flex items-center justify-between gap-2'>
                        <Label className='text-xs font-semibold'>
                            {t('admin.dev.plugin_builder.fields.table_search')}
                        </Label>
                        <Switch
                            checked={Boolean((p.search as { enabled?: boolean } | undefined)?.enabled)}
                            onCheckedChange={(checked) =>
                                set('search', {
                                    enabled: checked,
                                    param: (p.search as { param?: string } | undefined)?.param || 'query',
                                    placeholder:
                                        (p.search as { placeholder?: string } | undefined)?.placeholder || 'Search…',
                                })
                            }
                        />
                    </div>
                    {Boolean((p.search as { enabled?: boolean } | undefined)?.enabled) && (
                        <>
                            <Field label={t('admin.dev.plugin_builder.fields.search_param')}>
                                <Input
                                    value={String((p.search as { param?: string } | undefined)?.param || 'query')}
                                    onChange={(e) =>
                                        set('search', {
                                            ...(typeof p.search === 'object' && p.search ? p.search : {}),
                                            enabled: true,
                                            param: e.target.value,
                                        })
                                    }
                                />
                            </Field>
                            <Field label={t('admin.dev.plugin_builder.fields.search_placeholder')}>
                                <Input
                                    value={String(
                                        (p.search as { placeholder?: string } | undefined)?.placeholder || 'Search…',
                                    )}
                                    onChange={(e) =>
                                        set('search', {
                                            ...(typeof p.search === 'object' && p.search ? p.search : {}),
                                            enabled: true,
                                            placeholder: e.target.value,
                                        })
                                    }
                                />
                            </Field>
                        </>
                    )}
                    <Field label={t('admin.dev.plugin_builder.fields.columns')}>
                        <div className='space-y-2'>
                            {(Array.isArray(p.columns) ? (p.columns as { key?: string; label?: string }[]) : []).map(
                                (column, index) => (
                                    <div key={`col-${index}`} className='grid grid-cols-[1fr_1fr_auto] gap-2'>
                                        <Input
                                            placeholder='key'
                                            value={column.key ?? ''}
                                            onChange={(e) => {
                                                const next = [
                                                    ...(Array.isArray(p.columns)
                                                        ? (p.columns as { key?: string; label?: string }[])
                                                        : []),
                                                ];
                                                next[index] = { ...next[index], key: e.target.value };
                                                set('columns', next);
                                            }}
                                        />
                                        <Input
                                            placeholder='label'
                                            value={column.label ?? ''}
                                            onChange={(e) => {
                                                const next = [
                                                    ...(Array.isArray(p.columns)
                                                        ? (p.columns as { key?: string; label?: string }[])
                                                        : []),
                                                ];
                                                next[index] = { ...next[index], label: e.target.value };
                                                set('columns', next);
                                            }}
                                        />
                                        <Button
                                            aria-label={t('common.delete')}
                                            type='button'
                                            size='sm'
                                            variant='ghost'
                                            onClick={() =>
                                                set(
                                                    'columns',
                                                    (Array.isArray(p.columns)
                                                        ? (p.columns as { key?: string; label?: string }[])
                                                        : []
                                                    ).filter((_, i) => i !== index),
                                                )
                                            }
                                        >
                                            <Trash2 className='h-3.5 w-3.5' />
                                        </Button>
                                    </div>
                                ),
                            )}
                            <Button
                                type='button'
                                size='sm'
                                variant='outline'
                                onClick={() =>
                                    set('columns', [
                                        ...(Array.isArray(p.columns)
                                            ? (p.columns as { key?: string; label?: string }[])
                                            : []),
                                        { key: 'field', label: 'Field' },
                                    ])
                                }
                            >
                                <Plus className='mr-1 h-3.5 w-3.5' />
                                {t('admin.dev.plugin_builder.actions.add')}
                            </Button>
                        </div>
                    </Field>
                    <Field
                        label={t('admin.dev.plugin_builder.fields.row_actions')}
                        hint={t('admin.dev.plugin_builder.fields.row_actions_hint')}
                    >
                        <div className='space-y-3'>
                            {(Array.isArray(p.row_actions)
                                ? (p.row_actions as {
                                      id?: string;
                                      label?: string;
                                      route?: string;
                                      confirm?: string;
                                      map?: Record<string, string>;
                                  }[])
                                : []
                            ).map((action, index) => {
                                const mapEntries = Object.entries(action.map ?? {});
                                const mapText = mapEntries.map(([k, v]) => `${k}=${v}`).join(', ');
                                return (
                                    <div key={`ra-${index}`} className='space-y-2 rounded border p-2'>
                                        <div className='grid grid-cols-2 gap-2'>
                                            <Input
                                                placeholder='label'
                                                value={action.label ?? ''}
                                                onChange={(e) => {
                                                    const next = [
                                                        ...(Array.isArray(p.row_actions)
                                                            ? (p.row_actions as Record<string, unknown>[])
                                                            : []),
                                                    ];
                                                    next[index] = { ...next[index], label: e.target.value };
                                                    set('row_actions', next);
                                                }}
                                            />
                                            {routeSelect(action.route ?? '', (v) => {
                                                const next = [
                                                    ...(Array.isArray(p.row_actions)
                                                        ? (p.row_actions as Record<string, unknown>[])
                                                        : []),
                                                ];
                                                next[index] = { ...next[index], route: v };
                                                set('row_actions', next);
                                            })}
                                        </div>
                                        <Input
                                            placeholder='version_id=id, root=path'
                                            value={mapText}
                                            onChange={(e) => {
                                                const map: Record<string, string> = {};
                                                e.target.value.split(',').forEach((part) => {
                                                    const [k, ...rest] = part.split('=');
                                                    const key = k?.trim();
                                                    const val = rest.join('=').trim();
                                                    if (key && val) map[key] = val;
                                                });
                                                const next = [
                                                    ...(Array.isArray(p.row_actions)
                                                        ? (p.row_actions as Record<string, unknown>[])
                                                        : []),
                                                ];
                                                next[index] = { ...next[index], map };
                                                set('row_actions', next);
                                            }}
                                        />
                                        <Input
                                            placeholder={t('admin.dev.plugin_builder.fields.confirm')}
                                            value={action.confirm ?? ''}
                                            onChange={(e) => {
                                                const next = [
                                                    ...(Array.isArray(p.row_actions)
                                                        ? (p.row_actions as Record<string, unknown>[])
                                                        : []),
                                                ];
                                                next[index] = { ...next[index], confirm: e.target.value };
                                                set('row_actions', next);
                                            }}
                                        />
                                        <Button
                                            type='button'
                                            size='sm'
                                            variant='ghost'
                                            onClick={() =>
                                                set(
                                                    'row_actions',
                                                    (Array.isArray(p.row_actions)
                                                        ? (p.row_actions as unknown[])
                                                        : []
                                                    ).filter((_, i) => i !== index),
                                                )
                                            }
                                        >
                                            <Trash2 className='mr-1 h-3.5 w-3.5' />
                                            {t('admin.dev.plugin_builder.actions.remove')}
                                        </Button>
                                    </div>
                                );
                            })}
                            <Button
                                type='button'
                                size='sm'
                                variant='outline'
                                onClick={() =>
                                    set('row_actions', [
                                        ...(Array.isArray(p.row_actions)
                                            ? (p.row_actions as Record<string, unknown>[])
                                            : []),
                                        {
                                            id: `act_${Date.now().toString(36)}`,
                                            label: 'Run',
                                            route: '',
                                            confirm: '',
                                            map: { id: 'id' },
                                        },
                                    ])
                                }
                            >
                                <Plus className='mr-1 h-3.5 w-3.5' />
                                {t('admin.dev.plugin_builder.actions.add')}
                            </Button>
                        </div>
                    </Field>
                </>
            )}
            {block.type === 'alert' && (
                <>
                    <Field label={t('admin.dev.plugin_builder.fields.tone')}>
                        <Select value={strProp(p, 'tone', 'info')} onChange={(e) => set('tone', e.target.value)}>
                            {tones.map((tone) => (
                                <option key={tone} value={tone}>
                                    {tone}
                                </option>
                            ))}
                        </Select>
                    </Field>
                    <Field label={t('admin.dev.plugin_builder.fields.text')}>
                        <Textarea value={strProp(p, 'text')} onChange={(e) => set('text', e.target.value)} />
                    </Field>
                </>
            )}
            {block.type === 'spacer' && (
                <Field label={t('admin.dev.plugin_builder.fields.size')}>
                    <Select value={strProp(p, 'size', 'md')} onChange={(e) => set('size', e.target.value)}>
                        <option value='sm'>sm</option>
                        <option value='md'>md</option>
                        <option value='lg'>lg</option>
                    </Select>
                </Field>
            )}
            {block.type === 'embed' && (
                <>
                    <Field label={t('admin.dev.plugin_builder.fields.url')}>
                        <Input value={strProp(p, 'url')} onChange={(e) => set('url', e.target.value)} />
                    </Field>
                    <Field label={t('admin.dev.plugin_builder.fields.height')}>
                        <Input
                            type='number'
                            value={String(p.height ?? 320)}
                            onChange={(e) => set('height', Number(e.target.value))}
                        />
                    </Field>
                </>
            )}
            {block.type === 'button' && (
                <>
                    <Field label={t('admin.dev.plugin_builder.fields.label')}>
                        <Input value={strProp(p, 'label')} onChange={(e) => set('label', e.target.value)} />
                    </Field>
                    <Field label={t('admin.dev.plugin_builder.fields.variant')}>
                        <Select
                            value={strProp(p, 'variant', 'primary')}
                            onChange={(e) => set('variant', e.target.value)}
                        >
                            <option value='primary'>primary</option>
                            <option value='outline'>outline</option>
                            <option value='danger'>danger</option>
                        </Select>
                    </Field>
                    <Field label={t('admin.dev.plugin_builder.fields.action')}>
                        <Select value={strProp(p, 'action', 'toast')} onChange={(e) => set('action', e.target.value)}>
                            <option value='route'>route</option>
                            <option value='console'>console</option>
                            <option value='confirm'>confirm</option>
                            <option value='navigate'>navigate</option>
                            <option value='toast'>toast</option>
                            <option value='graph'>{t('admin.dev.plugin_builder.fields.action_graph')}</option>
                        </Select>
                    </Field>
                    {strProp(p, 'action') === 'graph' && (
                        <Field label={t('admin.dev.plugin_builder.fields.graph')}>
                            <GraphSelect
                                spec={spec}
                                value={strProp(p, 'graph_id')}
                                onChange={(v) => set('graph_id', v)}
                            />
                        </Field>
                    )}
                    <Field label={t('admin.dev.plugin_builder.fields.route')}>
                        {routeSelect(strProp(p, 'route'), (v) => set('route', v))}
                    </Field>
                    <Field label={t('admin.dev.plugin_builder.fields.command')}>
                        <Input value={strProp(p, 'command')} onChange={(e) => set('command', e.target.value)} />
                    </Field>
                    <Field label={t('admin.dev.plugin_builder.fields.url')}>
                        <Input value={strProp(p, 'url')} onChange={(e) => set('url', e.target.value)} />
                    </Field>
                    <Field label={t('admin.dev.plugin_builder.fields.message')}>
                        <Input value={strProp(p, 'message')} onChange={(e) => set('message', e.target.value)} />
                    </Field>
                    <Field label={t('admin.dev.plugin_builder.fields.confirm')}>
                        <Input value={strProp(p, 'confirm')} onChange={(e) => set('confirm', e.target.value)} />
                    </Field>
                </>
            )}
            {block.type === 'data_table' && (
                <>
                    <Field label={t('admin.dev.plugin_builder.fields.empty')}>
                        <Input value={strProp(p, 'empty')} onChange={(e) => set('empty', e.target.value)} />
                    </Field>
                    <Field label={t('admin.dev.plugin_builder.fields.icon_key')}>
                        <Input value={strProp(p, 'icon_key')} onChange={(e) => set('icon_key', e.target.value)} />
                    </Field>
                    <div className='flex items-center justify-between gap-2'>
                        <Label className='text-xs font-semibold'>
                            {t('admin.dev.plugin_builder.fields.pagination')}
                        </Label>
                        <Switch
                            checked={Boolean(p.pagination ?? true)}
                            onCheckedChange={(checked) => set('pagination', checked)}
                        />
                    </div>
                    <Field label={t('admin.dev.plugin_builder.fields.detail_panel')}>
                        <Select
                            value={strProp(p, 'detail_panel')}
                            onChange={(e) => set('detail_panel', e.target.value)}
                        >
                            <option value=''>{t('admin.dev.plugin_builder.fields.no_detail_panel')}</option>
                            {collectDetailPanelIds(spec).map((id) => (
                                <option key={id} value={id}>
                                    {id}
                                </option>
                            ))}
                        </Select>
                    </Field>
                </>
            )}
            {block.type === 'filter_bar' && (
                <>
                    <Field label={t('admin.dev.plugin_builder.fields.target_table')}>
                        <Select
                            value={strProp(p, 'target_table')}
                            onChange={(e) => set('target_table', e.target.value)}
                        >
                            <option value=''>{t('admin.dev.plugin_builder.fields.no_table')}</option>
                            {collectTableBlockIds(spec).map((id) => (
                                <option key={id} value={id}>
                                    {id}
                                </option>
                            ))}
                        </Select>
                    </Field>
                    <Field label={t('admin.dev.plugin_builder.fields.submit')}>
                        <Input value={strProp(p, 'submit', 'Search')} onChange={(e) => set('submit', e.target.value)} />
                    </Field>
                </>
            )}
            {block.type === 'detail_panel' && (
                <>
                    <Field label={t('admin.dev.plugin_builder.fields.title')}>
                        <Input value={strProp(p, 'title')} onChange={(e) => set('title', e.target.value)} />
                    </Field>
                    <Field label={t('admin.dev.plugin_builder.fields.versions_route')}>
                        {routeSelect(strProp(p, 'versions_route'), (v) => set('versions_route', v))}
                    </Field>
                    <Field label={t('admin.dev.plugin_builder.fields.install_route')}>
                        {routeSelect(strProp(p, 'install_route'), (v) => set('install_route', v))}
                    </Field>
                    <Field label={t('admin.dev.plugin_builder.fields.install_label')}>
                        <Input
                            value={strProp(p, 'install_label', 'Install')}
                            onChange={(e) => set('install_label', e.target.value)}
                        />
                    </Field>
                    <Field label={t('admin.dev.plugin_builder.fields.empty')}>
                        <Input value={strProp(p, 'empty')} onChange={(e) => set('empty', e.target.value)} />
                    </Field>
                </>
            )}
            {(block.type === 'form' || block.type === 'toggle' || block.type === 'select') && (
                <Field label={t('admin.dev.plugin_builder.fields.target')}>
                    <Select
                        value={strProp(p, 'target', block.type === 'form' ? 'route' : 'setting')}
                        onChange={(e) => set('target', e.target.value)}
                    >
                        {block.type === 'form' ? (
                            <>
                                <option value='route'>route</option>
                                <option value='settings'>settings</option>
                            </>
                        ) : (
                            <>
                                <option value='setting'>setting</option>
                                <option value='route'>route</option>
                            </>
                        )}
                    </Select>
                </Field>
            )}
            {block.type === 'form' && (
                <>
                    <Field label={t('admin.dev.plugin_builder.fields.submit')}>
                        <Input value={strProp(p, 'submit')} onChange={(e) => set('submit', e.target.value)} />
                    </Field>
                    <Field label={t('admin.dev.plugin_builder.fields.route')}>
                        {routeSelect(strProp(p, 'route'), (v) => set('route', v))}
                    </Field>
                    <Field
                        label={t('admin.dev.plugin_builder.fields.refresh_table')}
                        hint={t('admin.dev.plugin_builder.fields.refresh_table_hint')}
                    >
                        <Select
                            value={strProp(p, 'refresh_table')}
                            onChange={(e) => set('refresh_table', e.target.value)}
                        >
                            <option value=''>{t('admin.dev.plugin_builder.fields.no_table')}</option>
                            {collectTableBlockIds(spec).map((id) => (
                                <option key={id} value={id}>
                                    {id}
                                </option>
                            ))}
                        </Select>
                    </Field>
                </>
            )}
            {(block.type === 'toggle' || block.type === 'select') && (
                <>
                    <Field label={t('admin.dev.plugin_builder.fields.label')}>
                        <Input value={strProp(p, 'label')} onChange={(e) => set('label', e.target.value)} />
                    </Field>
                    <Field label={t('admin.dev.plugin_builder.fields.description')}>
                        <Textarea
                            value={strProp(p, 'description')}
                            onChange={(e) => set('description', e.target.value)}
                        />
                    </Field>
                    <Field label={t('admin.dev.plugin_builder.fields.setting')}>
                        {settingSelect(strProp(p, 'setting'), (v) => set('setting', v))}
                    </Field>
                    <Field label={t('admin.dev.plugin_builder.fields.route')}>
                        {routeSelect(strProp(p, 'route'), (v) => set('route', v))}
                    </Field>
                </>
            )}
        </div>
    );
}
