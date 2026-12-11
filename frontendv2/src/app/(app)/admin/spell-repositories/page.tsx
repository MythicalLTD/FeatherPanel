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
import axios from 'axios';
import { toast } from 'sonner';
import { FolderGit2, GitBranch, KeyRound, Pencil, Plus, RefreshCw, Trash2, Download, ShieldCheck } from 'lucide-react';
import { useTranslation } from '@/contexts/TranslationContext';
import { getApiErrorMessage } from '@/lib/api-errors';
import { PageHeader } from '@/components/featherui/PageHeader';
import { Button } from '@/components/featherui/Button';
import { Input } from '@/components/featherui/Input';
import { Textarea } from '@/components/featherui/Textarea';
import { ResourceCard, ResourceTable, type ResourceBadge } from '@/components/featherui/ResourceCard';
import { TableSkeleton } from '@/components/featherui/TableSkeleton';
import { ListEmptyState } from '@/components/featherui/ListEmptyState';
import { TipCard, TipGrid } from '@/components/featherui/TipCard';
import { Sheet, SheetHeader, SheetTitle, SheetDescription, SheetFooter } from '@/components/ui/sheet';
import { Dialog, DialogHeader, DialogTitle, DialogDescription, DialogFooter } from '@/components/ui/dialog';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { HeadlessSelect } from '@/components/ui/headless-select';
import { Checkbox } from '@/components/ui/checkbox';
import { Switch } from '@/components/ui/switch';
import { Label } from '@/components/ui/label';
import { cn } from '@/lib/utils';
import { useFormBaseline } from '@/hooks/useFormBaseline';
import { useDiscardConfirm } from '@/hooks/useUnsavedChangesGuard';

type AuthType = 'none' | 'http_token' | 'http_basic' | 'ssh_key';

interface Repository {
    id: number;
    uuid: string;
    name: string;
    description: string | null;
    git_url: string;
    branch: string;
    auth_type: AuthType;
    auth_username: string | null;
    has_auth_username: boolean;
    has_auth_secret: boolean;
    ssh_host_key: string | null;
    auto_sync: boolean;
    sync_interval_minutes: number;
    last_synced_at: string | null;
    last_commit_sha: string | null;
    last_sync_status: 'never' | 'ok' | 'error';
    last_sync_error: string | null;
    egg_count: number;
}

interface RepoEgg {
    id: number;
    path: string;
    name: string;
    author: string | null;
    description: string | null;
    format: string | null;
    status: 'new' | 'matched' | 'imported' | 'update_available';
    local_spell: { id: number; name: string; realm_id: number; matched_by: string } | null;
}

interface ImportResult {
    entry_id: number;
    action: 'created' | 'updated' | 'unchanged' | 'failed';
    spell_name?: string;
    error?: string;
}

interface FormState {
    id: number | null;
    name: string;
    description: string;
    git_url: string;
    branch: string;
    auth_type: AuthType;
    auth_username: string;
    auth_secret: string;
    ssh_host_key: string;
    auto_sync: boolean;
    sync_interval_minutes: string;
    has_auth_secret: boolean;
}

const EMPTY_FORM: FormState = {
    id: null,
    name: '',
    description: '',
    git_url: '',
    branch: 'main',
    auth_type: 'none',
    auth_username: '',
    auth_secret: '',
    ssh_host_key: '',
    auto_sync: false,
    sync_interval_minutes: '60',
    has_auth_secret: false,
};

const AUTH_TYPES: AuthType[] = ['none', 'http_token', 'http_basic', 'ssh_key'];

function isSshUrl(url: string): boolean {
    return /^ssh:\/\//i.test(url) || /^[A-Za-z0-9._-]+@[A-Za-z0-9.-]+:(?!\/\/)/.test(url);
}

export default function SpellRepositoriesPage() {
    const { t } = useTranslation();
    const [loading, setLoading] = useState(true);
    const [repos, setRepos] = useState<Repository[]>([]);
    const [localAllowed, setLocalAllowed] = useState(false);
    const [refreshKey, setRefreshKey] = useState(0);
    const [syncing, setSyncing] = useState<number | null>(null);

    const [sheetOpen, setSheetOpen] = useState(false);
    const [form, setForm] = useState<FormState>(EMPTY_FORM);
    const [saving, setSaving] = useState(false);
    const { dirty, commit } = useFormBaseline(sheetOpen ? form : null);
    const guardClose = useDiscardConfirm(sheetOpen && dirty, t('common.unsavedChanges.leaveConfirm'));

    const [deleting, setDeleting] = useState<Repository | null>(null);
    const [deleteBusy, setDeleteBusy] = useState(false);

    const [browsing, setBrowsing] = useState<Repository | null>(null);
    const [eggs, setEggs] = useState<RepoEgg[]>([]);
    const [eggsLoading, setEggsLoading] = useState(false);
    const [selected, setSelected] = useState<number[]>([]);
    const [realms, setRealms] = useState<{ id: number; name: string }[]>([]);
    const [realmId, setRealmId] = useState(0);
    const [mode, setMode] = useState<'auto' | 'create'>('auto');
    const [importing, setImporting] = useState(false);
    const [results, setResults] = useState<ImportResult[]>([]);

    useEffect(() => {
        let cancelled = false;
        const load = async () => {
            setLoading(true);
            try {
                const { data } = await axios.get('/api/admin/spell-git-repositories');
                if (cancelled) return;
                setRepos(data.data.repositories || []);
                setLocalAllowed(Boolean(data.data.local_allowed));
            } catch (error) {
                if (!cancelled)
                    toast.error(getApiErrorMessage(error, t, 'admin.spellRepositories.messages.fetchFailed'));
            } finally {
                if (!cancelled) setLoading(false);
            }
        };
        void load();
        return () => {
            cancelled = true;
        };
    }, [refreshKey, t]);

    const setField = <K extends keyof FormState>(key: K, value: FormState[K]) =>
        setForm((current) => ({ ...current, [key]: value }));

    const openCreate = () => {
        setForm(EMPTY_FORM);
        commit(EMPTY_FORM);
        setSheetOpen(true);
    };

    const openEdit = (repo: Repository) => {
        const next: FormState = {
            id: repo.id,
            name: repo.name,
            description: repo.description ?? '',
            git_url: repo.git_url,
            branch: repo.branch,
            auth_type: repo.auth_type,
            auth_username: repo.auth_username ?? '',
            auth_secret: '',
            ssh_host_key: repo.ssh_host_key ?? '',
            auto_sync: repo.auto_sync,
            sync_interval_minutes: String(repo.sync_interval_minutes),
            has_auth_secret: repo.has_auth_secret,
        };
        setForm(next);
        commit(next);
        setSheetOpen(true);
    };

    const handleSave = async (e: React.FormEvent) => {
        e.preventDefault();
        setSaving(true);
        const payload: Record<string, unknown> = {
            name: form.name,
            description: form.description,
            git_url: form.git_url.trim(),
            branch: form.branch.trim() || 'main',
            auth_type: form.auth_type,
            ssh_host_key: form.ssh_host_key,
            auto_sync: form.auto_sync,
            sync_interval_minutes: Number.parseInt(form.sync_interval_minutes || '60', 10) || 60,
        };
        if (form.auth_type === 'http_token' || form.auth_type === 'http_basic') {
            payload.auth_username = form.auth_username.trim();
        }
        if (form.auth_secret !== '') {
            payload.auth_secret = form.auth_secret;
        }
        try {
            if (form.id === null) {
                await axios.put('/api/admin/spell-git-repositories', payload);
                toast.success(t('admin.spellRepositories.messages.created'));
            } else {
                await axios.patch(`/api/admin/spell-git-repositories/${form.id}`, payload);
                toast.success(t('admin.spellRepositories.messages.updated'));
            }
            commit(form);
            setSheetOpen(false);
            setRefreshKey((k) => k + 1);
        } catch (error) {
            toast.error(getApiErrorMessage(error, t, 'admin.spellRepositories.messages.saveFailed'));
        } finally {
            setSaving(false);
        }
    };

    const handleSync = async (repo: Repository) => {
        setSyncing(repo.id);
        try {
            const { data } = await axios.post(`/api/admin/spell-git-repositories/${repo.id}/sync`);
            toast.success(
                t('admin.spellRepositories.messages.synced', { count: String(data.data.result?.entries ?? 0) }),
            );
        } catch (error) {
            toast.error(getApiErrorMessage(error, t, 'admin.spellRepositories.messages.syncFailed'));
        } finally {
            setSyncing(null);
            setRefreshKey((k) => k + 1);
        }
    };

    const handleDelete = async () => {
        if (!deleting) return;
        setDeleteBusy(true);
        try {
            await axios.delete(`/api/admin/spell-git-repositories/${deleting.id}`);
            toast.success(t('admin.spellRepositories.messages.deleted'));
            setDeleting(null);
            setRefreshKey((k) => k + 1);
        } catch (error) {
            toast.error(getApiErrorMessage(error, t, 'admin.spellRepositories.messages.deleteFailed'));
        } finally {
            setDeleteBusy(false);
        }
    };

    const openBrowser = async (repo: Repository) => {
        setBrowsing(repo);
        setSelected([]);
        setResults([]);
        setEggsLoading(true);
        try {
            const [eggRes, realmRes] = await Promise.all([
                axios.get(`/api/admin/spell-git-repositories/${repo.id}/eggs`),
                axios.get('/api/admin/realms', { params: { page: 1, limit: 100 } }),
            ]);
            setEggs(eggRes.data.data.eggs || []);
            const list: { id: number; name: string }[] = (realmRes.data.data.realms || []).map(
                (r: { id: number; name: string }) => ({ id: r.id, name: r.name }),
            );
            setRealms(list);
            setRealmId((current) => (current > 0 && list.some((r) => r.id === current) ? current : (list[0]?.id ?? 0)));
        } catch (error) {
            toast.error(getApiErrorMessage(error, t, 'admin.spellRepositories.messages.eggsFailed'));
        } finally {
            setEggsLoading(false);
        }
    };

    const handleImport = async () => {
        if (!browsing || selected.length === 0) return;
        setImporting(true);
        try {
            const { data } = await axios.post(`/api/admin/spell-git-repositories/${browsing.id}/import`, {
                entry_ids: selected,
                realm_id: realmId,
                mode,
            });
            const list: ImportResult[] = data.data.results || [];
            setResults(list);
            setEggs(data.data.eggs || []);
            setSelected([]);
            const failed = list.filter((r) => r.action === 'failed').length;
            if (failed > 0) {
                toast.warning(t('admin.spellRepositories.messages.importPartial', { count: String(failed) }));
            } else {
                toast.success(t('admin.spellRepositories.messages.imported', { count: String(list.length) }));
            }
        } catch (error) {
            toast.error(getApiErrorMessage(error, t, 'admin.spellRepositories.messages.importFailed'));
        } finally {
            setImporting(false);
        }
    };

    const statusBadge = (repo: Repository): ResourceBadge => {
        if (repo.last_sync_status === 'ok') {
            return {
                label: t('admin.spellRepositories.status.ok'),
                className: 'border border-emerald-500/30 bg-emerald-500/10 text-emerald-700 dark:text-emerald-300',
            };
        }
        if (repo.last_sync_status === 'error') {
            return {
                label: t('admin.spellRepositories.status.error'),
                className: 'border border-red-500/30 bg-red-500/10 text-red-700 dark:text-red-300',
            };
        }
        return {
            label: t('admin.spellRepositories.status.never'),
            className: 'border border-border/60 bg-muted/60 text-muted-foreground',
        };
    };

    const badgesFor = (repo: Repository): ResourceBadge[] => {
        const badges: ResourceBadge[] = [statusBadge(repo)];
        badges.push({
            label: t('admin.spellRepositories.badges.eggs', { count: String(repo.egg_count) }),
            className: 'border border-primary/25 bg-primary/10 text-primary',
        });
        if (repo.auth_type !== 'none') {
            badges.push({
                label: t(`admin.spellRepositories.auth.${repo.auth_type}`),
                className: 'border border-border/60 bg-muted/60 text-foreground',
            });
        }
        if (repo.auto_sync) {
            badges.push({
                label: t('admin.spellRepositories.badges.autoSync', { minutes: String(repo.sync_interval_minutes) }),
                className: 'border border-sky-500/30 bg-sky-500/10 text-sky-700 dark:text-sky-300',
            });
        }
        return badges;
    };

    const eggStatusClass: Record<RepoEgg['status'], string> = {
        new: 'border-border/60 bg-muted/60 text-muted-foreground',
        matched: 'border-sky-500/30 bg-sky-500/10 text-sky-700 dark:text-sky-300',
        imported: 'border-emerald-500/30 bg-emerald-500/10 text-emerald-700 dark:text-emerald-300',
        update_available: 'border-amber-500/30 bg-amber-500/10 text-amber-700 dark:text-amber-300',
    };

    const resultByEntry = useMemo(() => new Map(results.map((r) => [r.entry_id, r])), [results]);
    const sshUrl = isSshUrl(form.git_url.trim());
    const allSelected = eggs.length > 0 && selected.length === eggs.length;

    return (
        <div className='space-y-6'>
            <PageHeader
                title={t('admin.spellRepositories.title')}
                description={t('admin.spellRepositories.subtitle')}
                icon={FolderGit2}
                actions={
                    <Button onClick={openCreate} data-testid='create-repository'>
                        <Plus className='mr-2 h-4 w-4' />
                        {t('admin.spellRepositories.create')}
                    </Button>
                }
            />

            {loading ? (
                <TableSkeleton count={3} />
            ) : repos.length === 0 ? (
                <ListEmptyState
                    icon={FolderGit2}
                    title={t('admin.spellRepositories.empty.title')}
                    description={t('admin.spellRepositories.empty.description')}
                    action={<Button onClick={openCreate}>{t('admin.spellRepositories.create')}</Button>}
                />
            ) : (
                <ResourceTable>
                    {repos.map((repo) => (
                        <ResourceCard
                            key={repo.id}
                            icon={GitBranch}
                            title={repo.name}
                            subtitle={
                                <span className='font-mono text-xs break-all'>
                                    {repo.git_url} · {repo.branch}
                                </span>
                            }
                            badges={badgesFor(repo)}
                            description={
                                <div className='text-muted-foreground mt-1 space-y-1 text-xs'>
                                    <div>
                                        {repo.last_synced_at
                                            ? t('admin.spellRepositories.lastSynced', {
                                                  date: new Date(
                                                      repo.last_synced_at.replace(' ', 'T'),
                                                  ).toLocaleString(),
                                              })
                                            : t('admin.spellRepositories.neverSynced')}
                                        {repo.last_commit_sha && (
                                            <span className='ml-2 font-mono' data-testid='commit-sha'>
                                                {repo.last_commit_sha.slice(0, 10)}
                                            </span>
                                        )}
                                    </div>
                                    {repo.last_sync_status === 'error' && repo.last_sync_error && (
                                        <div className='text-red-600 dark:text-red-400'>{repo.last_sync_error}</div>
                                    )}
                                </div>
                            }
                            actions={
                                <div className='flex items-center gap-2'>
                                    <Button
                                        size='sm'
                                        variant='outline'
                                        onClick={() => void handleSync(repo)}
                                        loading={syncing === repo.id}
                                        data-testid={`sync-${repo.id}`}
                                    >
                                        <RefreshCw className='mr-1.5 h-4 w-4' />
                                        {t('admin.spellRepositories.sync')}
                                    </Button>
                                    <Button
                                        size='sm'
                                        variant='outline'
                                        onClick={() => void openBrowser(repo)}
                                        data-testid={`browse-${repo.id}`}
                                    >
                                        <Download className='mr-1.5 h-4 w-4' />
                                        {t('admin.spellRepositories.browse')}
                                    </Button>
                                    <Button
                                        size='sm'
                                        variant='ghost'
                                        onClick={() => openEdit(repo)}
                                        aria-label={t('admin.spellRepositories.edit')}
                                    >
                                        <Pencil className='h-4 w-4' />
                                    </Button>
                                    <Button
                                        size='sm'
                                        variant='ghost'
                                        className='text-destructive hover:text-destructive hover:bg-destructive/10'
                                        onClick={() => setDeleting(repo)}
                                        aria-label={t('admin.spellRepositories.delete')}
                                    >
                                        <Trash2 className='h-4 w-4' />
                                    </Button>
                                </div>
                            }
                        />
                    ))}
                </ResourceTable>
            )}

            <TipGrid>
                <TipCard title={t('admin.spellRepositories.help.sync.title')} icon={RefreshCw}>
                    <p className='text-muted-foreground text-sm leading-relaxed'>
                        {t('admin.spellRepositories.help.sync.description')}
                    </p>
                </TipCard>
                <TipCard title={t('admin.spellRepositories.help.credentials.title')} icon={ShieldCheck}>
                    <p className='text-muted-foreground text-sm leading-relaxed'>
                        {t('admin.spellRepositories.help.credentials.description')}
                    </p>
                </TipCard>
            </TipGrid>

            <Sheet open={sheetOpen} onOpenChange={guardClose(setSheetOpen)} className='sm:max-w-xl'>
                <div className='space-y-6'>
                    <SheetHeader>
                        <SheetTitle>
                            {form.id === null
                                ? t('admin.spellRepositories.form.createTitle')
                                : t('admin.spellRepositories.form.editTitle')}
                        </SheetTitle>
                        <SheetDescription>{t('admin.spellRepositories.form.description')}</SheetDescription>
                    </SheetHeader>
                    <form onSubmit={handleSave} className='space-y-5' data-fp-save-shortcut>
                        <div className='space-y-2'>
                            <Label htmlFor='repo-name'>{t('admin.spellRepositories.form.name')}</Label>
                            <Input
                                id='repo-name'
                                value={form.name}
                                onChange={(e) => setField('name', e.target.value)}
                                required
                                maxLength={191}
                            />
                        </div>
                        <div className='space-y-2'>
                            <Label htmlFor='repo-description'>
                                {t('admin.spellRepositories.form.descriptionField')}
                            </Label>
                            <Textarea
                                id='repo-description'
                                value={form.description}
                                onChange={(e) => setField('description', e.target.value)}
                                rows={2}
                            />
                        </div>
                        <div className='grid gap-4 sm:grid-cols-[1fr_160px]'>
                            <div className='space-y-2'>
                                <Label htmlFor='repo-url'>{t('admin.spellRepositories.form.url')}</Label>
                                <Input
                                    id='repo-url'
                                    className='font-mono text-xs'
                                    value={form.git_url}
                                    onChange={(e) => setField('git_url', e.target.value)}
                                    required
                                />
                                <p className='text-muted-foreground text-xs'>
                                    {localAllowed
                                        ? t('admin.spellRepositories.form.urlHintLocal')
                                        : t('admin.spellRepositories.form.urlHint')}
                                </p>
                            </div>
                            <div className='space-y-2'>
                                <Label htmlFor='repo-branch'>{t('admin.spellRepositories.form.branch')}</Label>
                                <Input
                                    id='repo-branch'
                                    className='font-mono text-xs'
                                    value={form.branch}
                                    onChange={(e) => setField('branch', e.target.value)}
                                />
                            </div>
                        </div>

                        <div className='border-border/60 space-y-3 rounded-2xl border p-4'>
                            <div className='flex items-center gap-2'>
                                <KeyRound className='text-primary h-4 w-4' />
                                <h3 className='text-sm font-semibold'>{t('admin.spellRepositories.form.authTitle')}</h3>
                            </div>
                            <div className='grid grid-cols-2 gap-2 sm:grid-cols-4' role='radiogroup'>
                                {AUTH_TYPES.map((type) => (
                                    <button
                                        key={type}
                                        type='button'
                                        role='radio'
                                        aria-checked={form.auth_type === type}
                                        data-testid={`auth-${type}`}
                                        onClick={() => setField('auth_type', type)}
                                        className={cn(
                                            'rounded-xl border px-3 py-2 text-xs font-medium transition-colors',
                                            form.auth_type === type
                                                ? 'border-primary bg-primary/10 text-primary'
                                                : 'border-border/60 text-muted-foreground hover:bg-muted/60 hover:text-foreground',
                                        )}
                                    >
                                        {t(`admin.spellRepositories.auth.${type}`)}
                                    </button>
                                ))}
                            </div>
                            {(form.auth_type === 'http_token' || form.auth_type === 'http_basic') && (
                                <div className='space-y-2'>
                                    <Label htmlFor='repo-username'>
                                        {form.auth_type === 'http_basic'
                                            ? t('admin.spellRepositories.form.username')
                                            : t('admin.spellRepositories.form.usernameOptional')}
                                    </Label>
                                    <Input
                                        id='repo-username'
                                        value={form.auth_username}
                                        onChange={(e) => setField('auth_username', e.target.value)}
                                        autoComplete='off'
                                        required={form.auth_type === 'http_basic'}
                                    />
                                </div>
                            )}
                            {form.auth_type !== 'none' && (
                                <div className='space-y-2'>
                                    <Label htmlFor='repo-secret'>
                                        {form.auth_type === 'http_token'
                                            ? t('admin.spellRepositories.form.token')
                                            : form.auth_type === 'http_basic'
                                              ? t('admin.spellRepositories.form.password')
                                              : t('admin.spellRepositories.form.privateKey')}
                                    </Label>
                                    {form.auth_type === 'ssh_key' ? (
                                        <Textarea
                                            id='repo-secret'
                                            className='font-mono text-xs'
                                            rows={5}
                                            value={form.auth_secret}
                                            onChange={(e) => setField('auth_secret', e.target.value)}
                                            spellCheck={false}
                                        />
                                    ) : (
                                        <Input
                                            id='repo-secret'
                                            type='password'
                                            autoComplete='new-password'
                                            value={form.auth_secret}
                                            onChange={(e) => setField('auth_secret', e.target.value)}
                                        />
                                    )}
                                    <p className='text-muted-foreground text-xs'>
                                        {form.has_auth_secret
                                            ? t('admin.spellRepositories.form.secretKeep')
                                            : t('admin.spellRepositories.form.secretHint')}
                                    </p>
                                </div>
                            )}
                            {(form.auth_type === 'ssh_key' || sshUrl) && (
                                <div className='space-y-2'>
                                    <Label htmlFor='repo-hostkey'>{t('admin.spellRepositories.form.hostKey')}</Label>
                                    <Textarea
                                        id='repo-hostkey'
                                        className='font-mono text-xs'
                                        rows={3}
                                        value={form.ssh_host_key}
                                        onChange={(e) => setField('ssh_host_key', e.target.value)}
                                        spellCheck={false}
                                    />
                                    <p className='text-muted-foreground text-xs'>
                                        {t('admin.spellRepositories.form.hostKeyHint')}
                                    </p>
                                </div>
                            )}
                        </div>

                        <div className='border-border/60 space-y-3 rounded-2xl border p-4'>
                            <div className='flex items-center justify-between gap-3'>
                                <div>
                                    <Label htmlFor='repo-auto'>{t('admin.spellRepositories.form.autoSync')}</Label>
                                    <p className='text-muted-foreground text-xs'>
                                        {t('admin.spellRepositories.form.autoSyncHint')}
                                    </p>
                                </div>
                                <Switch
                                    id='repo-auto'
                                    checked={form.auto_sync}
                                    onCheckedChange={(checked) => setField('auto_sync', checked)}
                                />
                            </div>
                            {form.auto_sync && (
                                <div className='space-y-2'>
                                    <Label htmlFor='repo-interval'>{t('admin.spellRepositories.form.interval')}</Label>
                                    <Input
                                        id='repo-interval'
                                        type='number'
                                        min={5}
                                        max={10080}
                                        value={form.sync_interval_minutes}
                                        onChange={(e) => setField('sync_interval_minutes', e.target.value)}
                                    />
                                </div>
                            )}
                        </div>

                        <SheetFooter>
                            <Button type='submit' loading={saving}>
                                {form.id === null
                                    ? t('admin.spellRepositories.form.submitCreate')
                                    : t('admin.spellRepositories.form.submitUpdate')}
                            </Button>
                        </SheetFooter>
                    </form>
                </div>
            </Sheet>

            <Dialog
                open={browsing !== null}
                onOpenChange={(open) => !open && setBrowsing(null)}
                className='sm:max-w-3xl'
            >
                <DialogHeader>
                    <DialogTitle>
                        {t('admin.spellRepositories.browser.title', { name: browsing?.name ?? '' })}
                    </DialogTitle>
                    <DialogDescription>{t('admin.spellRepositories.browser.description')}</DialogDescription>
                </DialogHeader>
                <div className='max-h-[65vh] space-y-4 overflow-y-auto pr-1'>
                    <div className='grid gap-3 sm:grid-cols-2'>
                        <HeadlessSelect
                            label={t('admin.spellRepositories.browser.realm')}
                            value={realmId}
                            onChange={(v) => setRealmId(Number(v))}
                            options={realms}
                        />
                        <HeadlessSelect
                            label={t('admin.spellRepositories.browser.mode')}
                            value={mode}
                            onChange={(v) => setMode(v === 'create' ? 'create' : 'auto')}
                            options={[
                                { id: 'auto', name: t('admin.spellRepositories.browser.modeAuto') },
                                { id: 'create', name: t('admin.spellRepositories.browser.modeCreate') },
                            ]}
                        />
                    </div>
                    {eggsLoading ? (
                        <TableSkeleton count={3} />
                    ) : eggs.length === 0 ? (
                        <p className='text-muted-foreground border-border/60 rounded-xl border border-dashed p-6 text-center text-sm'>
                            {t('admin.spellRepositories.browser.empty')}
                        </p>
                    ) : (
                        <div className='border-border/60 overflow-hidden rounded-xl border'>
                            <label className='bg-muted/50 flex items-center gap-3 px-3 py-2 text-xs font-semibold'>
                                <Checkbox
                                    checked={allSelected}
                                    onCheckedChange={(checked) => setSelected(checked ? eggs.map((e) => e.id) : [])}
                                    aria-label={t('admin.spellRepositories.browser.selectAll')}
                                />
                                {t('admin.spellRepositories.browser.selectAll')}
                            </label>
                            {eggs.map((egg) => {
                                const result = resultByEntry.get(egg.id);
                                return (
                                    <label
                                        key={egg.id}
                                        className='border-border/60 hover:bg-muted/40 flex cursor-pointer items-start gap-3 border-t px-3 py-3'
                                        data-testid='repo-egg'
                                    >
                                        <Checkbox
                                            checked={selected.includes(egg.id)}
                                            onCheckedChange={(checked) =>
                                                setSelected((list) =>
                                                    checked ? [...list, egg.id] : list.filter((id) => id !== egg.id),
                                                )
                                            }
                                            aria-label={egg.name}
                                        />
                                        <div className='min-w-0 flex-1 space-y-1'>
                                            <div className='flex flex-wrap items-center gap-2'>
                                                <span className='text-sm font-medium'>{egg.name}</span>
                                                <span
                                                    className={cn(
                                                        'rounded-full border px-2 py-0.5 text-[11px] font-medium',
                                                        eggStatusClass[egg.status],
                                                    )}
                                                >
                                                    {t(`admin.spellRepositories.eggStatus.${egg.status}`)}
                                                </span>
                                                {egg.format && (
                                                    <span className='text-muted-foreground text-[11px]'>
                                                        {egg.format}
                                                    </span>
                                                )}
                                            </div>
                                            <div className='text-muted-foreground font-mono text-xs break-all'>
                                                {egg.path}
                                            </div>
                                            {egg.local_spell && (
                                                <div className='text-muted-foreground text-xs'>
                                                    {t('admin.spellRepositories.browser.localSpell', {
                                                        name: egg.local_spell.name,
                                                    })}
                                                </div>
                                            )}
                                            {result && (
                                                <div
                                                    className={cn(
                                                        'text-xs',
                                                        result.action === 'failed'
                                                            ? 'text-red-600 dark:text-red-400'
                                                            : 'text-emerald-700 dark:text-emerald-300',
                                                    )}
                                                >
                                                    {result.action === 'failed'
                                                        ? (result.error ??
                                                          t('admin.spellRepositories.messages.importFailed'))
                                                        : t(`admin.spellRepositories.result.${result.action}`)}
                                                </div>
                                            )}
                                        </div>
                                    </label>
                                );
                            })}
                        </div>
                    )}
                </div>
                <DialogFooter>
                    <Button variant='outline' onClick={() => setBrowsing(null)}>
                        {t('common.close')}
                    </Button>
                    <Button
                        onClick={() => void handleImport()}
                        loading={importing}
                        disabled={selected.length === 0}
                        data-testid='import-selected'
                    >
                        {t('admin.spellRepositories.browser.import', { count: String(selected.length) })}
                    </Button>
                </DialogFooter>
            </Dialog>

            <ConfirmDialog
                open={deleting !== null}
                onOpenChange={(open) => !open && setDeleting(null)}
                title={t('admin.spellRepositories.deleteDialog.title')}
                description={t('admin.spellRepositories.deleteDialog.description', { name: deleting?.name ?? '' })}
                confirmLabel={t('admin.spellRepositories.delete')}
                cancelLabel={t('common.cancel')}
                onConfirm={handleDelete}
                loading={deleteBusy}
                destructive
            />
        </div>
    );
}
