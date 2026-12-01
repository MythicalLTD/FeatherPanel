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

export const BLOCK_TYPES = [
    'section',
    'grid',
    'stack',
    'tabs',
    'heading',
    'text',
    'stat',
    'badges',
    'table',
    'data_table',
    'filter_bar',
    'detail_panel',
    'list',
    'keyvalue',
    'alert',
    'divider',
    'spacer',
    'code',
    'embed',
    'image',
    'chart',
    'button',
    'form',
    'toggle',
    'select',
    'modal',
    'file',
] as const;

export type BlockType = (typeof BLOCK_TYPES)[number];

export const CONTAINER_BLOCKS: BlockType[] = ['section', 'grid', 'stack', 'tabs', 'modal'];
export const MAX_BLOCK_DEPTH = 3;
export const DEFAULT_PLUGIN_ICON = 'https://github.com/featherpanel-com.png';

export interface BuilderBlock {
    id: string;
    type: BlockType;
    props: Record<string, unknown>;
    children: BuilderBlock[][];
}

export interface NamedOption {
    value: string;
    label?: string;
}

export interface SettingField {
    name: string;
    display_name: string;
    type: string;
    description: string;
    required: boolean;
    default: string;
    scope: 'global' | 'server';
    options: NamedOption[];
}

export interface PermissionField {
    name: string;
    display_name: string;
    description: string;
    group?: string;
}

export interface PageSurface {
    id: string;
    title: string;
    area: string;
    path: string;
    icon: string;
    description: string;
    group: string;
    permission: string;
    allowed_spells: number[];
    blocks: BuilderBlock[];
}

export interface WidgetSurface {
    id: string;
    title: string;
    page: string;
    location: string;
    size: string;
    card: boolean;
    min_height: number;
    priority: number;
    blocks: BuilderBlock[];
}

export interface RouteField {
    id: string;
    area: string;
    method: string;
    path: string;
    permission: string;
    subuser_permission: string;
    handler: string;
    config: Record<string, unknown>;
}

export interface EventField {
    id: string;
    event: string;
    mode: string;
    action: string;
    message: string;
    code: string;
    graph_id?: string;
}

export interface CustomEventField {
    id: string;
    label: string;
    description: string;
}

export interface CronField {
    id: string;
    interval: string;
    description: string;
    action: string;
    message: string;
    code: string;
    graph_id?: string;
}

export interface LogicGraphNode {
    id: string;
    type: string;
    position: { x: number; y: number };
    data: Record<string, unknown>;
}

export interface LogicGraphEdge {
    id: string;
    source: string;
    sourceHandle: string;
    target: string;
    targetHandle: string;
}

export interface LogicGraph {
    id: string;
    name: string;
    nodes: LogicGraphNode[];
    edges: LogicGraphEdge[];
    viewport?: { x: number; y: number; zoom: number };
}

export interface GraphNodeCatalogItem {
    id: string;
    name: string;
    group: string;
    description: string;
    exec_in: boolean;
    exec_out: string[];
    data_in: string[];
    data_out: string[];
    fields: string[];
}

export interface TableColumn {
    name: string;
    type: string;
    length?: number;
    nullable?: boolean;
}

export interface TableField {
    name: string;
    columns: TableColumn[];
}

export interface DependencyField {
    type: string;
    value: string;
}

export interface PluginMeta {
    identifier: string;
    name: string;
    version: string;
    description: string;
    authors: string[];
    website: string;
    icon: string;
    min_panel_version: string;
    max_panel_version: string;
    flags: string[];
    dependencies: DependencyField[];
}

export interface HookField {
    id: string;
    kind: 'slot' | 'action';
    target: string;
    label: string;
    graph_id: string;
    route_id: string;
    widget_id: string;
}

export interface MailTemplateField {
    name: string;
    subject: string;
    body: string;
    locked: boolean;
}

export interface AssetField {
    css: string;
    js: string;
}

export interface ThemeField {
    enabled: boolean;
    id: string;
    name: string;
    css: string;
    tokens_json: string;
}

export interface UiPackField {
    enabled: boolean;
    id: string;
    name: string;
    overrides_json: string;
}

export interface MiddlewareField {
    id: string;
    class_name: string;
    code: string;
}

export interface CommandField {
    id: string;
    name: string;
    description: string;
    action: string;
    code: string;
    graph_id?: string;
}

export interface PowerActionField {
    id: string;
    target: string;
    cancel_message: string;
    when: string;
}

export interface PluginSpec {
    builder_version?: number;
    meta: PluginMeta;
    settings: SettingField[];
    permissions: PermissionField[];
    subuser_permissions: PermissionField[];
    pages: PageSurface[];
    widgets: WidgetSurface[];
    routes: RouteField[];
    events: EventField[];
    custom_events: CustomEventField[];
    crons: CronField[];
    graphs: LogicGraph[];
    tables: TableField[];
    hooks: HookField[];
    mail_templates: MailTemplateField[];
    assets: AssetField;
    frontend: { mode: 'html' | 'react' };
    theme: ThemeField;
    ui_pack: UiPackField;
    middleware: MiddlewareField[];
    commands: CommandField[];
    power_actions: PowerActionField[];
}

export interface CatalogComponent {
    id: BlockType | string;
    name: string;
    group: string;
    description: string;
    has_children: boolean;
}

export interface CatalogItem {
    id: string;
    name: string;
    description?: string;
    group?: string;
    label?: string;
    mode?: string;
    kind?: string;
    featured?: boolean;
    icon?: string;
}

export interface BuilderCatalog {
    version: number;
    components: CatalogComponent[];
    page_areas: CatalogItem[];
    widget_pages: CatalogItem[];
    widget_locations: CatalogItem[];
    widget_sizes: string[];
    setting_types: string[];
    column_types: string[];
    route_areas: string[];
    route_methods: string[];
    route_handlers: CatalogItem[];
    graph_nodes?: GraphNodeCatalogItem[];
    flags: CatalogItem[];
    dependency_types: string[];
    events: CatalogItem[];
    cron_intervals: CatalogItem[];
    icons: string[];
    hook_kinds?: string[];
    hook_targets?: CatalogItem[];
    presets: CatalogItem[];
}

export interface GeneratedFile {
    path: string;
    language: string;
    bytes: number;
    content: string;
}

export interface SurfaceRef {
    kind: 'page' | 'widget';
    id: string;
}

export function newBlockId(): string {
    const bytes = new Uint8Array(5);
    crypto.getRandomValues(bytes);
    return `b${Array.from(bytes, (b) => b.toString(16).padStart(2, '0')).join('')}`;
}

export function defaultProps(type: BlockType): Record<string, unknown> {
    switch (type) {
        case 'section':
            return { title: 'Section', description: '' };
        case 'grid':
            return { columns: 2 };
        case 'stack':
            return { direction: 'vertical', gap: 'md' };
        case 'tabs':
            return {
                tabs: [
                    { id: 'tab_one', label: 'Tab 1' },
                    { id: 'tab_two', label: 'Tab 2' },
                ],
            };
        case 'heading':
            return { text: 'Heading', level: 2 };
        case 'text':
            return { text: 'Write something here.' };
        case 'stat':
            return { label: 'Metric', value: '0', hint: '', source: 'static', route: '', graph_id: '', field: '' };
        case 'badges':
            return { items: [{ label: 'Ready', tone: 'success' }] };
        case 'table':
            return {
                source: 'route',
                route: '',
                graph_id: '',
                field: '',
                columns: [{ key: 'name', label: 'Name' }],
                empty: 'Nothing here yet.',
                search: { enabled: false, param: 'query', placeholder: 'Search…' },
                row_actions: [],
            };
        case 'data_table':
            return {
                source: 'route',
                route: '',
                graph_id: '',
                field: '',
                columns: [
                    { key: 'name', label: 'Name' },
                    { key: 'description', label: 'Description' },
                ],
                empty: 'Nothing here yet.',
                icon_key: 'icon_url',
                pagination: true,
                detail_panel: '',
                row_actions: [],
            };
        case 'filter_bar':
            return {
                target_table: '',
                submit: 'Search',
                fields: [
                    {
                        name: 'query',
                        label: 'Search',
                        type: 'text',
                        placeholder: 'Search…',
                        required: false,
                        options: [],
                    },
                ],
            };
        case 'detail_panel':
            return {
                title: 'Details',
                versions_route: '',
                install_route: '',
                map: { project_id: 'id' },
                version_id_key: 'id',
                version_label_key: 'name',
                install_map: { version_id: 'id' },
                install_label: 'Install',
                empty: 'Select a row to see versions.',
            };
        case 'keyvalue':
            return { items: [{ key: 'Label', value: 'Value' }] };
        case 'alert':
            return { tone: 'info', title: 'Notice', text: '' };
        case 'divider':
            return {};
        case 'spacer':
            return { size: 'md' };
        case 'code':
            return { text: '', source: 'static', route: '', graph_id: '', field: '', title: '' };
        case 'embed':
            return { url: '', height: 320, title: 'Embedded content' };
        case 'list':
            return {
                source: 'route',
                route: '',
                graph_id: '',
                field: '',
                title_key: 'name',
                subtitle_key: '',
                empty: 'Nothing here yet.',
            };
        case 'chart':
            return {
                chart: 'bar',
                source: 'route',
                route: '',
                graph_id: '',
                field: '',
                label_key: 'label',
                value_key: 'value',
                empty: 'No data yet.',
            };
        case 'image':
            return { src: '', alt: '', fit: 'contain', height: 180 };
        case 'modal':
            return { label: 'Open', title: '', variant: 'outline' };
        case 'file':
            return {
                label: 'Choose file',
                accept: '',
                multiple: false,
                target: 'route',
                source: 'route',
                route: '',
                graph_id: '',
                setting: '',
                field: '',
            };
        case 'button':
            return {
                label: 'Run',
                variant: 'primary',
                action: 'toast',
                route: '',
                graph_id: '',
                command: '',
                url: '',
                message: 'Done.',
                confirm: '',
                output: '',
                refresh_table: '',
            };
        case 'form':
            return { title: '', submit: 'Save', target: 'route', route: '', refresh_table: '', fields: [] };
        case 'toggle':
        case 'select':
            return { label: 'Option', description: '', target: 'setting', setting: '', route: '', options: [] };
        default:
            return {};
    }
}

export function childSlotCount(type: BlockType, props: Record<string, unknown> = {}): number {
    if (type === 'grid') return Math.max(2, Math.min(4, Number(props.columns ?? 2) || 2));
    if (type === 'tabs') {
        const tabs = Array.isArray(props.tabs) ? props.tabs : [];
        return Math.max(1, Math.min(8, tabs.length || 2));
    }
    if (type === 'section' || type === 'stack' || type === 'modal') return 1;
    return 0;
}

export function resizeChildren(block: BuilderBlock, props: Record<string, unknown> = block.props): BuilderBlock[][] {
    const count = childSlotCount(block.type, props);
    return Array.from({ length: count }, (_, index) => block.children[index] ?? []);
}

export function createBlock(type: BlockType): BuilderBlock {
    const props = defaultProps(type);
    const children: BuilderBlock[][] = Array.from({ length: childSlotCount(type, props) }, () => []);
    return { id: newBlockId(), type, props, children };
}

export function emptySpec(): PluginSpec {
    return {
        meta: {
            identifier: 'myplugin',
            name: 'My Plugin',
            version: '1.0.0',
            description: '',
            authors: [],
            website: '',
            icon: DEFAULT_PLUGIN_ICON,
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
        custom_events: [],
        crons: [],
        graphs: [],
        tables: [],
        hooks: [],
        mail_templates: [],
        assets: { css: '', js: '' },
        frontend: { mode: 'html' },
        theme: { enabled: false, id: 'default', name: 'Studio Theme', css: '', tokens_json: '' },
        ui_pack: { enabled: false, id: 'default', name: 'Studio UI Pack', overrides_json: '' },
        middleware: [],
        commands: [],
        power_actions: [],
    };
}

export function hydrateSpec(spec: PluginSpec): PluginSpec {
    const fallback = emptySpec();
    return {
        ...fallback,
        ...spec,
        meta: { ...fallback.meta, ...spec.meta },
        settings: spec.settings ?? [],
        permissions: spec.permissions ?? [],
        subuser_permissions: spec.subuser_permissions ?? [],
        pages: spec.pages ?? [],
        widgets: spec.widgets ?? [],
        routes: spec.routes ?? [],
        events: spec.events ?? [],
        custom_events: spec.custom_events ?? [],
        crons: spec.crons ?? [],
        graphs: spec.graphs ?? [],
        tables: spec.tables ?? [],
        hooks: spec.hooks ?? [],
        mail_templates: spec.mail_templates ?? [],
        assets: {
            css: spec.assets?.css ?? '',
            js: spec.assets?.js ?? '',
        },
        frontend: { mode: spec.frontend?.mode === 'react' ? 'react' : 'html' },
        theme: { ...fallback.theme, ...(spec.theme ?? {}) },
        ui_pack: { ...fallback.ui_pack, ...(spec.ui_pack ?? {}) },
        middleware: spec.middleware ?? [],
        commands: spec.commands ?? [],
        power_actions: spec.power_actions ?? [],
    };
}

export function emptyPage(): PageSurface {
    return {
        id: 'overview',
        title: 'Overview',
        area: 'admin',
        path: '/overview',
        icon: 'puzzle',
        description: '',
        group: '',
        permission: '',
        allowed_spells: [],
        blocks: [],
    };
}

export function emptyWidget(): WidgetSurface {
    return {
        id: 'widget',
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

export function isContainer(type: string): boolean {
    return CONTAINER_BLOCKS.includes(type as BlockType);
}

export function walkBlocks(
    blocks: BuilderBlock[],
    visit: (block: BuilderBlock, depth: number) => void,
    depth = 0,
): void {
    for (const block of blocks) {
        visit(block, depth);
        for (const column of block.children) {
            walkBlocks(column, visit, depth + 1);
        }
    }
}

export function findBlock(blocks: BuilderBlock[], id: string): BuilderBlock | null {
    let found: BuilderBlock | null = null;
    walkBlocks(blocks, (block) => {
        if (block.id === id) found = block;
    });
    return found;
}

export function containsBlock(blocks: BuilderBlock[], id: string): boolean {
    return findBlock(blocks, id) !== null;
}

export function subtreeDepth(block: BuilderBlock): number {
    if (!block.children.length) return 1;
    const childDepths = block.children.map((column) =>
        column.length === 0 ? 0 : Math.max(...column.map(subtreeDepth)),
    );
    return 1 + Math.max(0, ...childDepths);
}

export function updateBlocks(blocks: BuilderBlock[], fn: (block: BuilderBlock) => BuilderBlock): BuilderBlock[] {
    return blocks.map((block) => {
        const next = fn(block);
        return {
            ...next,
            children: next.children.map((column) => updateBlocks(column, fn)),
        };
    });
}

export function updateBlockProps(blocks: BuilderBlock[], id: string, props: Record<string, unknown>): BuilderBlock[] {
    return updateBlocks(blocks, (block) => {
        if (block.id !== id) return block;
        const nextProps = { ...block.props, ...props };
        return { ...block, props: nextProps, children: resizeChildren({ ...block, props: nextProps }, nextProps) };
    });
}

export function removeBlock(blocks: BuilderBlock[], id: string): BuilderBlock[] {
    return blocks
        .filter((block) => block.id !== id)
        .map((block) => ({
            ...block,
            children: block.children.map((column) => removeBlock(column, id)),
        }));
}

export function insertBlock(
    blocks: BuilderBlock[],
    block: BuilderBlock,
    targetId: string | null,
    column: number,
    index?: number,
): BuilderBlock[] {
    if (targetId === null) {
        const next = [...blocks];
        const at = index === undefined || index < 0 || index > next.length ? next.length : index;
        next.splice(at, 0, block);
        return next;
    }
    return blocks.map((item) => {
        if (item.id === targetId) {
            const children = item.children.map((col) => [...col]);
            if (!children[column]) children[column] = [];
            const col = children[column];
            const at = index === undefined || index < 0 || index > col.length ? col.length : index;
            col.splice(at, 0, block);
            return { ...item, children };
        }
        return {
            ...item,
            children: item.children.map((col) => insertBlock(col, block, targetId, column, index)),
        };
    });
}

export function moveBlock(
    blocks: BuilderBlock[],
    id: string,
    targetId: string | null,
    column: number,
    index?: number,
): BuilderBlock[] {
    const moving = findBlock(blocks, id);
    if (!moving) return blocks;
    if (targetId && (targetId === id || containsBlock(moving.children.flat(), targetId))) return blocks;
    const without = removeBlock(blocks, id);
    return insertBlock(without, moving, targetId, column, index);
}

export function canDropAt(
    blocks: BuilderBlock[],
    moving: BuilderBlock | null,
    targetId: string | null,
    depthOfTarget: number,
): boolean {
    const incoming = moving ? subtreeDepth(moving) : 1;
    const parentDepth = targetId === null ? 0 : depthOfTarget + 1;
    if (parentDepth + incoming > MAX_BLOCK_DEPTH) return false;
    if (moving && targetId && (targetId === moving.id || containsBlock(moving.children.flat(), targetId))) {
        return false;
    }
    if (targetId === null) return true;
    return findBlock(blocks, targetId) !== null;
}

export function getSurface(spec: PluginSpec, ref: SurfaceRef | null): PageSurface | WidgetSurface | null {
    if (!ref) return null;
    const list = ref.kind === 'page' ? spec.pages : spec.widgets;
    return list.find((item) => item.id === ref.id) ?? null;
}

export function firstSurface(spec: PluginSpec): SurfaceRef | null {
    if (spec.pages[0]) return { kind: 'page', id: spec.pages[0].id };
    if (spec.widgets[0]) return { kind: 'widget', id: spec.widgets[0].id };
    return null;
}

export function uniqueId(base: string, used: string[]): string {
    const clean = base.replace(/[^a-z0-9_]/gi, '_').toLowerCase() || 'item';
    if (!used.includes(clean)) return clean;
    let i = 2;
    while (used.includes(`${clean}_${i}`)) i += 1;
    return `${clean}_${i}`;
}

export function strProp(props: Record<string, unknown>, key: string, fallback = ''): string {
    const value = props[key];
    return typeof value === 'string' ? value : fallback;
}

export function numProp(props: Record<string, unknown>, key: string, fallback = 0): number {
    const value = props[key];
    return typeof value === 'number' && Number.isFinite(value) ? value : fallback;
}
