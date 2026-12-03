/*
This file is part of FeatherPanel.
 */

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

import { useCallback, useEffect, useState } from 'react';
import axios from 'axios';
import { Gauge, Trash2 } from 'lucide-react';
import { toast } from 'sonner';
import { PageCard } from '@/components/featherui/PageCard';
import { Button } from '@/components/featherui/Button';
import { Input } from '@/components/featherui/Input';
import { Label } from '@/components/ui/label';
import { Switch } from '@/components/ui/switch';
import { useTranslation } from '@/contexts/TranslationContext';
import { getApiErrorMessage } from '@/lib/api-errors';

interface ImageSettings {
    enabled: boolean;
    webp: boolean;
    avif: boolean;
    webp_quality: number;
    avif_quality: number;
    max_width: number;
    resize: boolean;
    max_source_mb: number;
    cache_max_mb: number;
    cache_ttl_days: number;
}

interface StaticCacheSettings {
    enabled: boolean;
    assets_ttl: number;
    images_ttl: number;
    immutable_hashed: boolean;
    html_no_cache: boolean;
}

interface PerformanceSettings {
    images: ImageSettings;
    static_cache: StaticCacheSettings;
}

interface CacheStatus {
    daemon_unreachable?: boolean;
    supported?: boolean;
    provider?: string;
    listening?: boolean;
    encoder_available?: boolean;
    avif_available?: boolean;
    http3?: string;
    cache?: { files?: number; bytes?: number; quota_bytes?: number };
    counters?: { hits?: number; conversions?: number; originals?: number; failures?: number; bytes_saved?: number };
}

const DEFAULTS: PerformanceSettings = {
    images: {
        enabled: false,
        webp: true,
        avif: false,
        webp_quality: 80,
        avif_quality: 55,
        max_width: 2560,
        resize: true,
        max_source_mb: 15,
        cache_max_mb: 512,
        cache_ttl_days: 30,
    },
    static_cache: {
        enabled: false,
        assets_ttl: 604800,
        images_ttl: 2592000,
        immutable_hashed: true,
        html_no_cache: false,
    },
};

function merge(data: Partial<PerformanceSettings> | undefined): PerformanceSettings {
    return {
        images: { ...DEFAULTS.images, ...(data?.images ?? {}) },
        static_cache: { ...DEFAULTS.static_cache, ...(data?.static_cache ?? {}) },
    };
}

function formatBytes(bytes: number): string {
    if (!bytes) return '0 B';
    const units = ['B', 'KB', 'MB', 'GB', 'TB'];
    const i = Math.min(units.length - 1, Math.floor(Math.log(bytes) / Math.log(1024)));
    return `${(bytes / 1024 ** i).toFixed(i === 0 ? 0 : 1)} ${units[i]}`;
}

function ToggleRow({
    id,
    label,
    help,
    checked,
    disabled,
    onChange,
}: {
    id: string;
    label: string;
    help?: string;
    checked: boolean;
    disabled?: boolean;
    onChange: (v: boolean) => void;
}) {
    return (
        <div className='flex items-start justify-between gap-4'>
            <div className='space-y-0.5'>
                <Label htmlFor={id} className='text-sm font-medium'>
                    {label}
                </Label>
                {help && <p className='text-muted-foreground text-xs'>{help}</p>}
            </div>
            <Switch id={id} checked={checked} disabled={disabled} onCheckedChange={(v) => onChange(v === true)} />
        </div>
    );
}

function NumberField({
    id,
    label,
    value,
    min,
    max,
    disabled,
    onChange,
}: {
    id: string;
    label: string;
    value: number;
    min: number;
    max: number;
    disabled?: boolean;
    onChange: (v: number) => void;
}) {
    return (
        <div className='space-y-1.5'>
            <Label htmlFor={id} className='text-muted-foreground text-xs'>
                {label}
            </Label>
            <Input
                id={id}
                type='number'
                inputMode='numeric'
                min={min}
                max={max}
                value={Number.isFinite(value) ? value : ''}
                disabled={disabled}
                onChange={(e) => onChange(e.target.value === '' ? NaN : Number(e.target.value))}
            />
        </div>
    );
}

export function WebSpacePerformanceCard({ uuidShort }: { uuidShort: string }) {
    const { t } = useTranslation();
    const [saved, setSaved] = useState<PerformanceSettings>(DEFAULTS);
    const [draft, setDraft] = useState<PerformanceSettings>(DEFAULTS);
    const [status, setStatus] = useState<CacheStatus | null>(null);
    const [loading, setLoading] = useState(true);
    const [saving, setSaving] = useState(false);
    const [purging, setPurging] = useState(false);
    const [loadFailed, setLoadFailed] = useState(false);
    const [reloadKey, setReloadKey] = useState(0);

    const loadStatus = useCallback(async () => {
        try {
            const { data } = await axios.get(`/api/user/webspaces/${uuidShort}/performance/cache`);
            setStatus((data?.data ?? null) as CacheStatus | null);
        } catch {
            setStatus({ daemon_unreachable: true });
        }
    }, [uuidShort]);

    useEffect(() => {
        let cancelled = false;
        setLoading(true);
        (async () => {
            try {
                const { data } = await axios.get(`/api/user/webspaces/${uuidShort}/performance/settings`);
                if (!cancelled) {
                    const next = merge(data?.data);
                    setSaved(next);
                    setDraft(next);
                    setLoadFailed(false);
                }
            } catch {
                // Without the stored settings the form would show defaults; saving those could overwrite the
                // real configuration, so editing stays disabled until a load succeeds.
                if (!cancelled) setLoadFailed(true);
            } finally {
                if (!cancelled) setLoading(false);
            }
            if (!cancelled) await loadStatus();
        })();
        return () => {
            cancelled = true;
        };
    }, [uuidShort, loadStatus, reloadKey]);

    const dirty = JSON.stringify(saved) !== JSON.stringify(draft);
    const img = draft.images;
    const sc = draft.static_cache;
    const setImg = (patch: Partial<ImageSettings>) => setDraft((d) => ({ ...d, images: { ...d.images, ...patch } }));
    const setSc = (patch: Partial<StaticCacheSettings>) =>
        setDraft((d) => ({ ...d, static_cache: { ...d.static_cache, ...patch } }));

    const save = async () => {
        if (img.enabled && !img.webp && !img.avif) {
            toast.error(t('webSpaces.settings.performance.needFormat'));
            return;
        }
        const submitted = draft;
        setSaving(true);
        try {
            const clean: PerformanceSettings = {
                images: Object.fromEntries(
                    Object.entries(img).map(([k, v]) => [
                        k,
                        typeof v === 'number' && !Number.isFinite(v) ? DEFAULTS.images[k as keyof ImageSettings] : v,
                    ]),
                ) as unknown as ImageSettings,
                static_cache: Object.fromEntries(
                    Object.entries(sc).map(([k, v]) => [
                        k,
                        typeof v === 'number' && !Number.isFinite(v)
                            ? DEFAULTS.static_cache[k as keyof StaticCacheSettings]
                            : v,
                    ]),
                ) as unknown as StaticCacheSettings,
            };
            const { data } = await axios.patch(`/api/user/webspaces/${uuidShort}/performance/settings`, clean);
            const next = merge(data?.data);
            setSaved(next);
            // Keep edits made while the request was in flight; the response is only the new saved baseline.
            setDraft((current) => (current === submitted ? next : current));
            toast.success(t('webSpaces.settings.performance.saved'));
            void loadStatus();
        } catch (error) {
            toast.error(getApiErrorMessage(error, t, 'webSpaces.performance.saveFailed'));
        } finally {
            setSaving(false);
        }
    };

    const purge = async () => {
        setPurging(true);
        try {
            const { data } = await axios.post(`/api/user/webspaces/${uuidShort}/performance/cache/purge`, {});
            const removed = Number(data?.data?.purged ?? 0);
            toast.success(t('webSpaces.settings.performance.purged', { count: String(removed) }));
            await loadStatus();
        } catch (error) {
            toast.error(getApiErrorMessage(error, t, 'webSpaces.performance.purgeFailed'));
        } finally {
            setPurging(false);
        }
    };

    const locked = loading || saving || loadFailed;

    const nodeUnsupported = status && !status.daemon_unreachable && status.supported === false;

    return (
        <PageCard title={t('webSpaces.settings.performance.title')} icon={Gauge}>
            <div className='space-y-6'>
                <p className='text-muted-foreground text-sm'>{t('webSpaces.settings.performance.help')}</p>
                {nodeUnsupported && (
                    <p className='border-border bg-muted/40 text-muted-foreground rounded-md border px-3 py-2 text-xs'>
                        {t('webSpaces.settings.performance.unsupported', { provider: status?.provider ?? '' })}
                    </p>
                )}

                {loadFailed && (
                    <div className='border-border bg-muted/40 flex flex-wrap items-center justify-between gap-2 rounded-md border px-3 py-2 text-xs'>
                        <span className='text-muted-foreground'>{t('webSpaces.settings.performance.loadFailed')}</span>
                        <Button size='sm' variant='outline' onClick={() => setReloadKey((k) => k + 1)}>
                            {t('webSpaces.settings.performance.retry')}
                        </Button>
                    </div>
                )}

                <section className='border-border space-y-4 rounded-lg border p-4'>
                    <ToggleRow
                        id='perf-images-enabled'
                        label={t('webSpaces.settings.performance.imagesTitle')}
                        help={t('webSpaces.settings.performance.imagesHelp')}
                        checked={img.enabled}
                        disabled={locked}
                        onChange={(v) => setImg({ enabled: v })}
                    />
                    {img.enabled && (
                        <div className='space-y-4 pt-1'>
                            <div className='grid gap-3 sm:grid-cols-2'>
                                <ToggleRow
                                    disabled={locked}
                                    id='perf-webp'
                                    label={t('webSpaces.settings.performance.webp')}
                                    checked={img.webp}
                                    onChange={(v) => setImg({ webp: v })}
                                />
                                <ToggleRow
                                    disabled={locked}
                                    id='perf-avif'
                                    label={t('webSpaces.settings.performance.avif')}
                                    checked={img.avif}
                                    onChange={(v) => setImg({ avif: v })}
                                />
                            </div>
                            <div className='grid gap-3 sm:grid-cols-3'>
                                <NumberField
                                    disabled={locked}
                                    id='perf-webp-q'
                                    label={t('webSpaces.settings.performance.webpQuality')}
                                    value={img.webp_quality}
                                    min={30}
                                    max={95}
                                    onChange={(v) => setImg({ webp_quality: v })}
                                />
                                <NumberField
                                    disabled={locked}
                                    id='perf-avif-q'
                                    label={t('webSpaces.settings.performance.avifQuality')}
                                    value={img.avif_quality}
                                    min={25}
                                    max={90}
                                    onChange={(v) => setImg({ avif_quality: v })}
                                />
                                <NumberField
                                    disabled={locked}
                                    id='perf-max-width'
                                    label={t('webSpaces.settings.performance.maxWidth')}
                                    value={img.max_width}
                                    min={0}
                                    max={3840}
                                    onChange={(v) => setImg({ max_width: v })}
                                />
                            </div>
                            <ToggleRow
                                disabled={locked}
                                id='perf-resize'
                                label={t('webSpaces.settings.performance.resize')}
                                help={t('webSpaces.settings.performance.resizeHelp')}
                                checked={img.resize}
                                onChange={(v) => setImg({ resize: v })}
                            />
                            <div className='grid gap-3 sm:grid-cols-3'>
                                <NumberField
                                    disabled={locked}
                                    id='perf-max-source'
                                    label={t('webSpaces.settings.performance.maxSourceMb')}
                                    value={img.max_source_mb}
                                    min={1}
                                    max={50}
                                    onChange={(v) => setImg({ max_source_mb: v })}
                                />
                                <NumberField
                                    disabled={locked}
                                    id='perf-cache-max'
                                    label={t('webSpaces.settings.performance.cacheMaxMb')}
                                    value={img.cache_max_mb}
                                    min={16}
                                    max={10240}
                                    onChange={(v) => setImg({ cache_max_mb: v })}
                                />
                                <NumberField
                                    disabled={locked}
                                    id='perf-cache-ttl'
                                    label={t('webSpaces.settings.performance.cacheTtlDays')}
                                    value={img.cache_ttl_days}
                                    min={1}
                                    max={365}
                                    onChange={(v) => setImg({ cache_ttl_days: v })}
                                />
                            </div>
                        </div>
                    )}
                </section>

                <section className='border-border space-y-4 rounded-lg border p-4'>
                    <ToggleRow
                        id='perf-static-enabled'
                        label={t('webSpaces.settings.performance.staticTitle')}
                        help={t('webSpaces.settings.performance.staticHelp')}
                        checked={sc.enabled}
                        disabled={locked}
                        onChange={(v) => setSc({ enabled: v })}
                    />
                    {sc.enabled && (
                        <div className='space-y-4 pt-1'>
                            <div className='grid gap-3 sm:grid-cols-2'>
                                <NumberField
                                    disabled={locked}
                                    id='perf-assets-ttl'
                                    label={t('webSpaces.settings.performance.assetsTtl')}
                                    value={sc.assets_ttl}
                                    min={60}
                                    max={31536000}
                                    onChange={(v) => setSc({ assets_ttl: v })}
                                />
                                <NumberField
                                    disabled={locked}
                                    id='perf-images-ttl'
                                    label={t('webSpaces.settings.performance.imagesTtl')}
                                    value={sc.images_ttl}
                                    min={60}
                                    max={31536000}
                                    onChange={(v) => setSc({ images_ttl: v })}
                                />
                            </div>
                            <ToggleRow
                                disabled={locked}
                                id='perf-immutable'
                                label={t('webSpaces.settings.performance.immutable')}
                                help={t('webSpaces.settings.performance.immutableHelp')}
                                checked={sc.immutable_hashed}
                                onChange={(v) => setSc({ immutable_hashed: v })}
                            />
                            <ToggleRow
                                id='perf-html-nocache'
                                label={t('webSpaces.settings.performance.htmlNoCache')}
                                help={t('webSpaces.settings.performance.htmlNoCacheHelp')}
                                checked={sc.html_no_cache}
                                onChange={(v) => setSc({ html_no_cache: v })}
                            />
                        </div>
                    )}
                </section>

                <div className='flex flex-wrap items-center gap-2'>
                    <Button size='sm' loading={saving} disabled={!dirty || locked} onClick={() => void save()}>
                        {t('webSpaces.settings.performance.save')}
                    </Button>
                    {dirty && (
                        <Button size='sm' variant='outline' disabled={saving} onClick={() => setDraft(saved)}>
                            {t('webSpaces.settings.performance.reset')}
                        </Button>
                    )}
                </div>

                <section className='border-border space-y-3 rounded-lg border p-4'>
                    <div className='flex flex-wrap items-center justify-between gap-2'>
                        <h4 className='text-sm font-medium'>{t('webSpaces.settings.performance.cacheTitle')}</h4>
                        <Button
                            size='sm'
                            variant='outline'
                            loading={purging}

                            onClick={() => void purge()}
                        >
                            <Trash2 className='mr-1.5 h-3.5 w-3.5' />
                            {t('webSpaces.settings.performance.purge')}
                        </Button>
                    </div>
                    {status?.daemon_unreachable ? (
                        <p className='text-muted-foreground text-xs'>
                            {t('webSpaces.settings.performance.nodeUnreachable')}
                        </p>
                    ) : status ? (
                        <dl className='grid grid-cols-2 gap-x-4 gap-y-2 text-xs sm:grid-cols-4'>
                            <div>
                                <dt className='text-muted-foreground'>
                                    {t('webSpaces.settings.performance.cacheSize')}
                                </dt>
                                <dd className='font-medium'>{formatBytes(Number(status.cache?.bytes ?? 0))}</dd>
                            </div>
                            <div>
                                <dt className='text-muted-foreground'>
                                    {t('webSpaces.settings.performance.cacheFiles')}
                                </dt>
                                <dd className='font-medium'>{Number(status.cache?.files ?? 0)}</dd>
                            </div>
                            <div>
                                <dt className='text-muted-foreground'>{t('webSpaces.settings.performance.hits')}</dt>
                                <dd className='font-medium'>{Number(status.counters?.hits ?? 0)}</dd>
                            </div>
                            <div>
                                <dt className='text-muted-foreground'>
                                    {t('webSpaces.settings.performance.bytesSaved')}
                                </dt>
                                <dd className='font-medium'>
                                    {formatBytes(Number(status.counters?.bytes_saved ?? 0))}
                                </dd>
                            </div>
                        </dl>
                    ) : null}
                </section>
            </div>
        </PageCard>
    );
}
