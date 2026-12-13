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

import { useCallback, useEffect, useMemo, useState } from 'react';
import { useParams, useRouter } from 'next/navigation';
import axios from 'axios';
import { toast } from 'sonner';
import {
    ArrowDown,
    ArrowLeft,
    ArrowUp,
    ChevronLeft,
    ChevronRight,
    Eye,
    KeyRound,
    Loader2,
    Lock,
    Pencil,
    Plus,
    RefreshCw,
    Search,
    Table2,
    Trash2,
} from 'lucide-react';
import { useTranslation } from '@/contexts/TranslationContext';
import { useServerPermissions } from '@/hooks/useServerPermissions';
import { ServerPageHeader } from '@/components/server/ServerPageHeader';
import { PageLoading } from '@/components/featherui/PageLoading';
import { Button } from '@/components/featherui/Button';
import { Input } from '@/components/featherui/Input';
import { Dialog, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { cn, isEnabledUnlessExplicitlyFalse } from '@/lib/utils';
import { useSettings } from '@/contexts/SettingsContext';
import { getApiErrorMessage } from '@/lib/api-errors';

interface BrowserTable {
    name: string;
    type: 'table' | 'view';
    engine: string | null;
    rows_estimate: number;
    size_bytes: number;
}

interface BrowserColumn {
    name: string;
    data_type: string;
    column_type: string;
    nullable: boolean;
    default: string | null;
    key: string;
    auto_increment: boolean;
    generated: boolean;
    primary: boolean;
}

type CellValue =
    | string
    | number
    | boolean
    | null
    | { __binary: true; length: number; hex: string }
    | { __truncated: true; length: number; preview: string };

type Row = Record<string, CellValue>;

interface TableData {
    table: { name: string; type: 'table' | 'view'; rows_estimate: number };
    columns: BrowserColumn[];
    primary_key: string[];
    rows: Row[];
    total: number;
    total_is_estimate: boolean;
    page: number;
    per_page: number;
    total_pages: number;
    sort_col: string | null;
    sort_dir: 'asc' | 'desc';
}

interface FieldState {
    value: string;
    isNull: boolean;
    touched: boolean;
    locked: boolean;
}

const PER_PAGE = 25;

function isSpecial(value: CellValue): value is Exclude<CellValue, string | number | boolean | null> {
    return typeof value === 'object' && value !== null;
}

function plainValue(value: CellValue): string {
    if (value === null || isSpecial(value)) return '';
    if (typeof value === 'boolean') return value ? '1' : '0';
    return String(value);
}

function formatBytes(bytes: number): string {
    if (bytes < 1024) return `${bytes} B`;
    const units = ['KiB', 'MiB', 'GiB', 'TiB'];
    let value = bytes / 1024;
    let unit = 0;
    while (value >= 1024 && unit < units.length - 1) {
        value /= 1024;
        unit++;
    }
    return `${value.toFixed(1)} ${units[unit]}`;
}

export default function DatabaseBrowserPage() {
    const { uuidShort, databaseId } = useParams() as { uuidShort: string; databaseId: string };
    const router = useRouter();
    const { t } = useTranslation();
    const { hasPermission, loading: permissionsLoading } = useServerPermissions(uuidShort);
    const canRead = hasPermission('database.read');
    const canUpdate = hasPermission('database.update');
    const { settings } = useSettings();
    const browserEnabled = isEnabledUnlessExplicitlyFalse(settings?.server_database_browser_enabled);

    // The table browser can be switched off by an admin: go back to the database list.
    useEffect(() => {
        if (settings && !browserEnabled) router.replace(`/server/${uuidShort}/databases`);
    }, [settings, browserEnabled, router, uuidShort]);

    const base = `/api/user/servers/${uuidShort}/databases/${databaseId}/browser`;

    const [databaseName, setDatabaseName] = useState<string>('');
    const [tables, setTables] = useState<BrowserTable[]>([]);
    const [tablesLoading, setTablesLoading] = useState(true);
    const [tablesError, setTablesError] = useState<string | null>(null);
    const [tableFilter, setTableFilter] = useState('');
    const [activeTable, setActiveTable] = useState<string | null>(null);

    const [data, setData] = useState<TableData | null>(null);
    const [dataLoading, setDataLoading] = useState(false);
    const [page, setPage] = useState(1);
    const [searchInput, setSearchInput] = useState('');
    const [search, setSearch] = useState('');
    const [sort, setSort] = useState<{ col: string | null; dir: 'asc' | 'desc' }>({ col: null, dir: 'asc' });

    const [editor, setEditor] = useState<{ mode: 'insert' | 'edit'; row: Row | null } | null>(null);
    const [fields, setFields] = useState<Record<string, FieldState>>({});
    const [saving, setSaving] = useState(false);
    const [rowToDelete, setRowToDelete] = useState<Row | null>(null);
    const [deleting, setDeleting] = useState(false);
    const [cellPreview, setCellPreview] = useState<{ column: string; value: CellValue } | null>(null);

    const loadTables = useCallback(async () => {
        setTablesLoading(true);
        setTablesError(null);
        try {
            const { data: res } = await axios.get(`${base}/tables`);
            const list: BrowserTable[] = Array.isArray(res?.data?.tables) ? res.data.tables : [];
            setDatabaseName(String(res?.data?.database?.name ?? ''));
            setTables(list);
            setActiveTable((current) =>
                current && list.some((table) => table.name === current) ? current : (list[0]?.name ?? null),
            );
        } catch (error) {
            setTablesError(getApiErrorMessage(error, t, 'serverDatabases.browser.loadTablesFailed'));
        } finally {
            setTablesLoading(false);
        }
    }, [base, t]);

    const loadRows = useCallback(async () => {
        if (!activeTable) {
            setData(null);
            return;
        }
        setDataLoading(true);
        try {
            const { data: res } = await axios.get(`${base}/tables/${encodeURIComponent(activeTable)}`, {
                params: {
                    page,
                    per_page: PER_PAGE,
                    search: search || undefined,
                    sort_col: sort.col || undefined,
                    sort_dir: sort.dir,
                },
            });
            setData(res?.data ?? null);
        } catch (error) {
            setData(null);
            toast.error(getApiErrorMessage(error, t, 'serverDatabases.browser.loadRowsFailed'));
        } finally {
            setDataLoading(false);
        }
    }, [activeTable, base, page, search, sort, t]);

    useEffect(() => {
        if (!permissionsLoading && canRead) void loadTables();
    }, [permissionsLoading, canRead, loadTables]);

    useEffect(() => {
        if (canRead) void loadRows();
    }, [canRead, loadRows]);

    useEffect(() => {
        const handle = setTimeout(() => {
            setSearch(searchInput.trim());
            setPage(1);
        }, 350);
        return () => clearTimeout(handle);
    }, [searchInput]);

    const selectTable = (name: string) => {
        if (name === activeTable) return;
        setActiveTable(name);
        setPage(1);
        setSearchInput('');
        setSearch('');
        setSort({ col: null, dir: 'asc' });
    };

    const visibleTables = useMemo(() => {
        const query = tableFilter.trim().toLowerCase();
        return query === '' ? tables : tables.filter((table) => table.name.toLowerCase().includes(query));
    }, [tables, tableFilter]);

    const writable = !!data && data.table.type === 'table' && canUpdate;
    const rowsEditable = writable && data.primary_key.length > 0;

    const rowKey = (row: Row): Record<string, string | number> | null => {
        if (!data || data.primary_key.length === 0) return null;
        const key: Record<string, string | number> = {};
        for (const column of data.primary_key) {
            const value = row[column];
            if (value === null || isSpecial(value) || typeof value === 'boolean') return null;
            key[column] = value;
        }
        return key;
    };

    const toggleSort = (column: string) => {
        setPage(1);
        setSort((prev) =>
            prev.col !== column
                ? { col: column, dir: 'asc' }
                : prev.dir === 'asc'
                  ? { col: column, dir: 'desc' }
                  : { col: null, dir: 'asc' },
        );
    };

    const openEditor = (mode: 'insert' | 'edit', row: Row | null) => {
        if (!data) return;
        const next: Record<string, FieldState> = {};
        for (const column of data.columns) {
            const value = row ? row[column.name] : null;
            next[column.name] = {
                value: row ? plainValue(value ?? null) : '',
                isNull: row ? value === null : false,
                touched: false,
                locked: column.generated || (row !== null && value !== null && value !== undefined && isSpecial(value)),
            };
        }
        setFields(next);
        setEditor({ mode, row });
    };

    const setField = (name: string, patch: Partial<FieldState>) =>
        setFields((prev) => ({ ...prev, [name]: { ...prev[name], ...patch, touched: true } }));

    const saveRow = async () => {
        if (!data || !editor || !activeTable) return;
        const values: Record<string, string | null> = {};
        for (const column of data.columns) {
            const field = fields[column.name];
            if (!field || field.locked || !field.touched) continue;
            values[column.name] = field.isNull ? null : field.value;
        }
        const url = `${base}/tables/${encodeURIComponent(activeTable)}/rows`;
        setSaving(true);
        try {
            if (editor.mode === 'insert') {
                await axios.post(url, { values });
                toast.success(t('serverDatabases.browser.rowInserted'));
            } else {
                const key = editor.row ? rowKey(editor.row) : null;
                if (!key) return;
                if (Object.keys(values).length === 0) {
                    setEditor(null);
                    return;
                }
                await axios.patch(url, { key, values });
                toast.success(t('serverDatabases.browser.rowUpdated'));
            }
            setEditor(null);
            void loadRows();
        } catch (error) {
            toast.error(getApiErrorMessage(error, t, 'serverDatabases.browser.saveFailed'));
        } finally {
            setSaving(false);
        }
    };

    const deleteRow = async () => {
        if (!rowToDelete || !activeTable) return;
        const key = rowKey(rowToDelete);
        if (!key) return;
        setDeleting(true);
        try {
            await axios.delete(`${base}/tables/${encodeURIComponent(activeTable)}/rows`, { data: { key } });
            toast.success(t('serverDatabases.browser.rowDeleted'));
            setRowToDelete(null);
            void loadRows();
        } catch (error) {
            toast.error(getApiErrorMessage(error, t, 'serverDatabases.browser.deleteFailed'));
        } finally {
            setDeleting(false);
        }
    };

    const renderCell = (column: string, value: CellValue | undefined) => {
        if (value === null || value === undefined) {
            return <span className='text-muted-foreground/70 italic'>{t('serverDatabases.browser.null')}</span>;
        }
        if (isSpecial(value)) {
            return (
                <button
                    type='button'
                    onClick={() => setCellPreview({ column, value })}
                    className='text-primary inline-flex items-center gap-1 underline-offset-2 hover:underline'
                >
                    <Eye className='h-3 w-3' />
                    {'__binary' in value
                        ? t('serverDatabases.browser.binaryValue', { size: formatBytes(value.length) })
                        : t('serverDatabases.browser.longText', { length: String(value.length) })}
                </button>
            );
        }
        const text = plainValue(value);
        return text.length > 120 ? (
            <button
                type='button'
                onClick={() => setCellPreview({ column, value })}
                className='text-left'
                title={t('serverDatabases.browser.showFull')}
            >
                {text.slice(0, 120)}…
            </button>
        ) : (
            text
        );
    };

    if (permissionsLoading) return <PageLoading />;

    if (!canRead) {
        return (
            <div className='flex flex-col items-center justify-center py-24 text-center'>
                <div className='mb-6 flex h-20 w-20 items-center justify-center rounded-xl bg-red-500/10'>
                    <Lock className='h-10 w-10 text-red-500' />
                </div>
                <h1 className='text-lg font-semibold tracking-tight'>{t('common.accessDenied')}</h1>
                <p className='text-muted-foreground mt-2'>{t('serverDatabases.noDatabasePermission')}</p>
            </div>
        );
    }

    const firstRow = data && data.rows.length > 0 ? (data.page - 1) * data.per_page + 1 : 0;
    const lastRow = data ? firstRow + data.rows.length - (data.rows.length > 0 ? 1 : 0) : 0;

    return (
        <div className='space-y-6 pb-12'>
            <ServerPageHeader
                title={
                    databaseName
                        ? t('serverDatabases.browser.titleWithName', { name: databaseName })
                        : t('serverDatabases.browser.title')
                }
                description={t('serverDatabases.browser.description')}
                actions={
                    <Button variant='outline' onClick={() => router.push(`/server/${uuidShort}/databases`)}>
                        <ArrowLeft className='mr-2 h-4 w-4' />
                        {t('serverDatabases.browser.back')}
                    </Button>
                }
            />

            {tablesError ? (
                <div className='border-destructive/30 bg-destructive/5 text-destructive rounded-xl border p-6 text-sm'>
                    <p className='font-medium'>{tablesError}</p>
                    <Button variant='outline' size='sm' className='mt-4' onClick={() => void loadTables()}>
                        <RefreshCw className='mr-2 h-4 w-4' />
                        {t('common.retry')}
                    </Button>
                </div>
            ) : (
                <div className='grid gap-4 lg:grid-cols-[16rem_minmax(0,1fr)]'>
                    <aside
                        className='fp-surface flex max-h-[70vh] flex-col rounded-lg border'
                        data-testid='db-browser-tables'
                    >
                        <div className='border-border/60 border-b p-3'>
                            <Input
                                value={tableFilter}
                                onChange={(e) => setTableFilter(e.target.value)}
                                placeholder={t('serverDatabases.browser.filterTables')}
                                icon={<Search className='h-4 w-4' />}
                            />
                        </div>
                        <div className='flex-1 space-y-0.5 overflow-y-auto p-2'>
                            {tablesLoading ? (
                                <div className='flex justify-center py-8'>
                                    <Loader2 className='text-muted-foreground h-5 w-5 animate-spin' />
                                </div>
                            ) : visibleTables.length === 0 ? (
                                <p className='text-muted-foreground px-2 py-6 text-center text-sm'>
                                    {t('serverDatabases.browser.noTables')}
                                </p>
                            ) : (
                                visibleTables.map((table) => (
                                    <button
                                        key={table.name}
                                        type='button'
                                        onClick={() => selectTable(table.name)}
                                        className={cn(
                                            'flex w-full items-center gap-2 rounded-lg px-2.5 py-2 text-left text-sm transition-colors',
                                            activeTable === table.name
                                                ? 'bg-primary/10 text-primary font-semibold'
                                                : 'text-foreground hover:bg-muted',
                                        )}
                                        data-testid='db-browser-table'
                                    >
                                        {table.type === 'view' ? (
                                            <Eye className='h-4 w-4 shrink-0 opacity-70' />
                                        ) : (
                                            <Table2 className='h-4 w-4 shrink-0 opacity-70' />
                                        )}
                                        <span className='min-w-0 flex-1 truncate font-mono text-xs'>{table.name}</span>
                                        <span className='text-muted-foreground text-[11px] tabular-nums'>
                                            {table.type === 'view'
                                                ? t('serverDatabases.browser.view')
                                                : table.rows_estimate}
                                        </span>
                                    </button>
                                ))
                            )}
                        </div>
                    </aside>

                    <section className='fp-surface min-w-0 rounded-lg border' data-testid='db-browser-rows'>
                        {!activeTable ? (
                            <div className='text-muted-foreground flex min-h-[20rem] items-center justify-center p-6 text-sm'>
                                {tablesLoading ? null : t('serverDatabases.browser.pickTable')}
                            </div>
                        ) : (
                            <>
                                <div className='border-border/60 flex flex-col gap-3 border-b p-3 md:flex-row md:items-center'>
                                    <div className='flex min-w-0 flex-1 flex-wrap items-center gap-2'>
                                        <h2 className='truncate font-mono text-sm font-semibold'>{activeTable}</h2>
                                        {data && (
                                            <>
                                                <span className='bg-muted text-muted-foreground rounded-md px-2 py-0.5 text-[11px] font-medium'>
                                                    {data.table.type === 'view'
                                                        ? t('serverDatabases.browser.view')
                                                        : t('serverDatabases.browser.table')}
                                                </span>
                                                <span className='bg-muted text-muted-foreground rounded-md px-2 py-0.5 text-[11px] font-medium'>
                                                    {data.total_is_estimate
                                                        ? t('serverDatabases.browser.rowsEstimate', {
                                                              count: String(data.total),
                                                          })
                                                        : t('serverDatabases.browser.rowsCount', {
                                                              count: String(data.total),
                                                          })}
                                                </span>
                                                {data.primary_key.length > 0 ? (
                                                    <span className='inline-flex items-center gap-1 rounded-md bg-amber-500/10 px-2 py-0.5 text-[11px] font-medium text-amber-700 dark:text-amber-400'>
                                                        <KeyRound className='h-3 w-3' />
                                                        {data.primary_key.join(', ')}
                                                    </span>
                                                ) : (
                                                    data.table.type === 'table' && (
                                                        <span className='text-muted-foreground text-[11px]'>
                                                            {t('serverDatabases.browser.noPrimaryKey')}
                                                        </span>
                                                    )
                                                )}
                                            </>
                                        )}
                                    </div>
                                    <div className='flex items-center gap-2'>
                                        <div className='w-full md:w-64'>
                                            <Input
                                                value={searchInput}
                                                onChange={(e) => setSearchInput(e.target.value)}
                                                placeholder={t('serverDatabases.browser.searchRows')}
                                                icon={<Search className='h-4 w-4' />}
                                                data-testid='db-browser-search'
                                            />
                                        </div>
                                        <Button
                                            variant='outline'
                                            size='icon'
                                            onClick={() => void loadRows()}
                                            disabled={dataLoading}
                                            title={t('common.refresh')}
                                            aria-label={t('common.refresh')}
                                        >
                                            <RefreshCw className={cn('h-4 w-4', dataLoading && 'animate-spin')} />
                                        </Button>
                                        {writable && (
                                            <Button
                                                onClick={() => openEditor('insert', null)}
                                                data-testid='db-browser-add'
                                            >
                                                <Plus className='mr-1.5 h-4 w-4' />
                                                {t('serverDatabases.browser.addRow')}
                                            </Button>
                                        )}
                                    </div>
                                </div>

                                <div className='relative overflow-x-auto'>
                                    {dataLoading && !data ? (
                                        <div className='flex justify-center py-16'>
                                            <Loader2 className='text-muted-foreground h-6 w-6 animate-spin' />
                                        </div>
                                    ) : data ? (
                                        <table className='w-full text-left text-xs'>
                                            <thead className='bg-muted/40 text-muted-foreground'>
                                                <tr>
                                                    {data.columns.map((column) => (
                                                        <th
                                                            key={column.name}
                                                            className='px-3 py-2 align-bottom font-medium whitespace-nowrap'
                                                        >
                                                            <button
                                                                type='button'
                                                                onClick={() => toggleSort(column.name)}
                                                                className='hover:text-foreground inline-flex items-center gap-1'
                                                                title={t('serverDatabases.browser.sortBy', {
                                                                    column: column.name,
                                                                })}
                                                            >
                                                                {column.primary && (
                                                                    <KeyRound className='h-3 w-3 text-amber-500' />
                                                                )}
                                                                <span className='text-foreground font-mono font-semibold'>
                                                                    {column.name}
                                                                </span>
                                                                {sort.col === column.name &&
                                                                    (sort.dir === 'asc' ? (
                                                                        <ArrowUp className='h-3 w-3' />
                                                                    ) : (
                                                                        <ArrowDown className='h-3 w-3' />
                                                                    ))}
                                                            </button>
                                                            <div className='font-mono text-[10px] font-normal opacity-70'>
                                                                {column.column_type}
                                                                {column.nullable
                                                                    ? ''
                                                                    : ` · ${t('serverDatabases.browser.notNull')}`}
                                                            </div>
                                                        </th>
                                                    ))}
                                                    {rowsEditable && <th className='w-20 px-3 py-2' />}
                                                </tr>
                                            </thead>
                                            <tbody className={cn(dataLoading && 'opacity-60')}>
                                                {data.rows.length === 0 ? (
                                                    <tr>
                                                        <td
                                                            colSpan={data.columns.length + (rowsEditable ? 1 : 0)}
                                                            className='text-muted-foreground px-3 py-12 text-center text-sm'
                                                        >
                                                            {search
                                                                ? t('serverDatabases.browser.noMatches')
                                                                : t('serverDatabases.browser.noRows')}
                                                        </td>
                                                    </tr>
                                                ) : (
                                                    data.rows.map((row, index) => {
                                                        const key = rowKey(row);
                                                        return (
                                                            <tr
                                                                key={key ? JSON.stringify(key) : index}
                                                                className='border-border/50 hover:bg-muted/30 border-t'
                                                                data-testid='db-browser-row'
                                                            >
                                                                {data.columns.map((column) => (
                                                                    <td
                                                                        key={column.name}
                                                                        className='max-w-xs truncate px-3 py-2 font-mono'
                                                                    >
                                                                        {renderCell(column.name, row[column.name])}
                                                                    </td>
                                                                ))}
                                                                {rowsEditable && (
                                                                    <td className='px-2 py-1 text-right whitespace-nowrap'>
                                                                        {key && (
                                                                            <>
                                                                                <button
                                                                                    type='button'
                                                                                    onClick={() =>
                                                                                        openEditor('edit', row)
                                                                                    }
                                                                                    className='text-muted-foreground hover:text-foreground hover:bg-muted rounded-md p-1.5'
                                                                                    aria-label={t(
                                                                                        'serverDatabases.browser.editRow',
                                                                                    )}
                                                                                    title={t(
                                                                                        'serverDatabases.browser.editRow',
                                                                                    )}
                                                                                    data-testid='db-browser-edit'
                                                                                >
                                                                                    <Pencil className='h-3.5 w-3.5' />
                                                                                </button>
                                                                                <button
                                                                                    type='button'
                                                                                    onClick={() => setRowToDelete(row)}
                                                                                    className='text-destructive hover:bg-destructive/10 rounded-md p-1.5'
                                                                                    aria-label={t(
                                                                                        'serverDatabases.browser.deleteRow',
                                                                                    )}
                                                                                    title={t(
                                                                                        'serverDatabases.browser.deleteRow',
                                                                                    )}
                                                                                    data-testid='db-browser-delete'
                                                                                >
                                                                                    <Trash2 className='h-3.5 w-3.5' />
                                                                                </button>
                                                                            </>
                                                                        )}
                                                                    </td>
                                                                )}
                                                            </tr>
                                                        );
                                                    })
                                                )}
                                            </tbody>
                                        </table>
                                    ) : null}
                                </div>

                                {data && data.total > 0 && (
                                    <div className='border-border/60 flex flex-col items-center justify-between gap-2 border-t px-3 py-3 text-xs sm:flex-row'>
                                        <span className='text-muted-foreground'>
                                            {t('serverDatabases.browser.showing', {
                                                from: String(firstRow),
                                                to: String(lastRow),
                                                total: String(data.total),
                                            })}
                                        </span>
                                        <div className='flex items-center gap-2'>
                                            <Button
                                                variant='outline'
                                                size='sm'
                                                onClick={() => setPage((p) => Math.max(1, p - 1))}
                                                disabled={data.page <= 1 || dataLoading}
                                                aria-label={t('common.previous')}
                                            >
                                                <ChevronLeft className='h-4 w-4' />
                                            </Button>
                                            <span className='tabular-nums'>
                                                {t('serverDatabases.browser.page', {
                                                    current: String(data.page),
                                                    total: String(data.total_pages),
                                                })}
                                            </span>
                                            <Button
                                                variant='outline'
                                                size='sm'
                                                onClick={() => setPage((p) => p + 1)}
                                                disabled={data.page >= data.total_pages || dataLoading}
                                                aria-label={t('common.next')}
                                            >
                                                <ChevronRight className='h-4 w-4' />
                                            </Button>
                                        </div>
                                    </div>
                                )}
                            </>
                        )}
                    </section>
                </div>
            )}

            <Dialog open={editor !== null} onClose={() => !saving && setEditor(null)} className='max-w-2xl'>
                {editor && data && (
                    <form
                        className='space-y-5 p-2'
                        data-fp-save-shortcut
                        data-testid='db-browser-editor'
                        onSubmit={(e) => {
                            e.preventDefault();
                            void saveRow();
                        }}
                    >
                        <DialogHeader>
                            <DialogTitle>
                                {editor.mode === 'insert'
                                    ? t('serverDatabases.browser.addRowTitle', { table: data.table.name })
                                    : t('serverDatabases.browser.editRowTitle', { table: data.table.name })}
                            </DialogTitle>
                            <DialogDescription>
                                {editor.mode === 'insert'
                                    ? t('serverDatabases.browser.addRowHint')
                                    : t('serverDatabases.browser.editRowHint')}
                            </DialogDescription>
                        </DialogHeader>
                        <div className='max-h-[55vh] space-y-3 overflow-y-auto pr-1'>
                            {data.columns.map((column) => {
                                const field = fields[column.name];
                                if (!field) return null;
                                const disabled = field.locked || field.isNull;
                                return (
                                    <div key={column.name} className='space-y-1.5'>
                                        <div className='flex items-center justify-between gap-2'>
                                            <label
                                                htmlFor={`col-${column.name}`}
                                                className='flex items-center gap-1.5 font-mono text-xs font-semibold'
                                            >
                                                {column.primary && <KeyRound className='h-3 w-3 text-amber-500' />}
                                                {column.name}
                                                <span className='text-muted-foreground font-normal'>
                                                    {column.column_type}
                                                </span>
                                            </label>
                                            {column.nullable && !field.locked && (
                                                <label className='text-muted-foreground flex items-center gap-1.5 text-xs'>
                                                    <input
                                                        type='checkbox'
                                                        className='accent-primary h-3.5 w-3.5'
                                                        checked={field.isNull}
                                                        onChange={(e) =>
                                                            setField(column.name, { isNull: e.target.checked })
                                                        }
                                                    />
                                                    {t('serverDatabases.browser.null')}
                                                </label>
                                            )}
                                        </div>
                                        <Input
                                            id={`col-${column.name}`}
                                            value={field.isNull ? '' : field.value}
                                            onChange={(e) => setField(column.name, { value: e.target.value })}
                                            disabled={disabled}
                                            data-column={column.name}
                                            placeholder={
                                                field.locked
                                                    ? column.generated
                                                        ? t('serverDatabases.browser.generatedColumn')
                                                        : t('serverDatabases.browser.notEditable')
                                                    : editor.mode === 'insert' &&
                                                        (column.auto_increment || column.default !== null)
                                                      ? column.auto_increment
                                                          ? t('serverDatabases.browser.autoValue')
                                                          : t('serverDatabases.browser.defaultValue', {
                                                                value: column.default ?? '',
                                                            })
                                                      : ''
                                            }
                                        />
                                    </div>
                                );
                            })}
                        </div>
                        <DialogFooter className='gap-2'>
                            <Button type='button' variant='ghost' onClick={() => setEditor(null)} disabled={saving}>
                                {t('common.cancel')}
                            </Button>
                            <Button type='submit' disabled={saving} data-testid='db-browser-save'>
                                {saving && <Loader2 className='mr-2 h-4 w-4 animate-spin' />}
                                {editor.mode === 'insert' ? t('serverDatabases.browser.insert') : t('common.save')}
                            </Button>
                        </DialogFooter>
                    </form>
                )}
            </Dialog>

            <Dialog open={rowToDelete !== null} onClose={() => !deleting && setRowToDelete(null)} className='max-w-md'>
                <div className='space-y-5 p-2' data-testid='db-browser-delete-dialog'>
                    <DialogHeader>
                        <DialogTitle>{t('serverDatabases.browser.deleteRowTitle')}</DialogTitle>
                        <DialogDescription>{t('serverDatabases.browser.deleteRowHint')}</DialogDescription>
                    </DialogHeader>
                    {rowToDelete && (
                        <pre className='bg-muted/50 max-h-40 overflow-auto rounded-lg p-3 font-mono text-xs'>
                            {JSON.stringify(rowKey(rowToDelete), null, 2)}
                        </pre>
                    )}
                    <DialogFooter className='gap-2'>
                        <Button variant='ghost' onClick={() => setRowToDelete(null)} disabled={deleting}>
                            {t('common.cancel')}
                        </Button>
                        <Button
                            variant='destructive'
                            onClick={() => void deleteRow()}
                            disabled={deleting}
                            data-testid='db-browser-delete-confirm'
                        >
                            {deleting && <Loader2 className='mr-2 h-4 w-4 animate-spin' />}
                            {t('common.delete')}
                        </Button>
                    </DialogFooter>
                </div>
            </Dialog>

            <Dialog open={cellPreview !== null} onClose={() => setCellPreview(null)} className='max-w-2xl'>
                {cellPreview && (
                    <div className='space-y-4 p-2'>
                        <DialogHeader>
                            <DialogTitle className='font-mono'>{cellPreview.column}</DialogTitle>
                            <DialogDescription>
                                {isSpecial(cellPreview.value)
                                    ? '__binary' in cellPreview.value
                                        ? t('serverDatabases.browser.binaryHint', {
                                              size: formatBytes(cellPreview.value.length),
                                          })
                                        : t('serverDatabases.browser.truncatedHint', {
                                              length: String(cellPreview.value.length),
                                          })
                                    : t('serverDatabases.browser.fullValue')}
                            </DialogDescription>
                        </DialogHeader>
                        <pre className='bg-muted/50 max-h-[50vh] overflow-auto rounded-lg p-3 font-mono text-xs break-all whitespace-pre-wrap'>
                            {isSpecial(cellPreview.value)
                                ? '__binary' in cellPreview.value
                                    ? cellPreview.value.hex
                                    : cellPreview.value.preview
                                : plainValue(cellPreview.value)}
                        </pre>
                    </div>
                )}
            </Dialog>
        </div>
    );
}
