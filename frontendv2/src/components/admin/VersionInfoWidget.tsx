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

import { AdminWidgetLoading } from './AdminWidgetLoading';

import { useEffect, useState } from 'react';
import {
    Package,
    Download,
    ExternalLink,
    ShieldCheck,
    CheckCircle2,
    Cpu,
    X,
    AlertTriangle,
    RefreshCcw,
    GitBranch,
    type LucideIcon,
} from 'lucide-react';
import { PageCard } from '@/components/featherui/PageCard';
import { Button } from '@/components/featherui/Button';
import Link from 'next/link';
import { ReleaseNotesPanel } from './ReleaseNotesPanel';
import { IntegrityCheckDialog } from './IntegrityCheckDialog';
import { useTranslation } from '@/contexts/TranslationContext';
import { useSettings } from '@/contexts/SettingsContext';
import { adminSettingsApi } from '@/lib/admin-settings-api';
import { isDockerUpdateTriggerLikelyStartedError } from '@/lib/is-docker-update-connection-loss';
import { getApiErrorMessage, getApiErrorMessageFromPayload } from '@/lib/api-errors';
import { toast } from 'sonner';
import { formatApiDate } from '@/lib/dateUtils';
import type { PanelBuildInfo } from '@/hooks/useAdminDashboard';

const UPDATE_PROGRESS_STORAGE_KEY = 'featherpanel:update_in_progress';
const UPDATE_PROGRESS_TTL_MS = 10 * 60 * 1000;
const REPOSITORY_URL = 'https://github.com/MythicalLTD/FeatherPanel';

interface VersionDetails {
    version: string;
    type: string;
    release_name?: string;
    release_description?: string;
    description?: string;
    php_version?: string;
    min_supported_php?: string | null;
    max_supported_php?: string | null;
    is_security_release?: boolean;
    github_html_url?: string | null;
    published_at?: string | null;
    changelog_added?: string[];
    changelog_fixed?: string[];
    changelog_improved?: string[];
    changelog_updated?: string[];
    changelog_removed?: string[];
}

interface VersionInfoWidgetProps {
    version?: {
        current: VersionDetails | null;
        latest: VersionDetails | null;
        update_available: boolean;
        last_checked: string | null;
        runtime_php?: string;
        current_listed_on_update_server?: boolean;
        project?: {
            name?: string;
            slug?: string;
            description?: string;
            github_url?: string | null;
            default_type?: string;
            min_supported_php?: string | null;
            max_supported_php?: string | null;
        } | null;
        build?: PanelBuildInfo;
    };
    loading?: boolean;
}

export function VersionInfoWidget({ version, loading }: VersionInfoWidgetProps) {
    const { t } = useTranslation();
    const { settings } = useSettings();
    const [showUpdateModal, setShowUpdateModal] = useState(false);
    const [integrityOpen, setIntegrityOpen] = useState(false);
    const [isUpdatingDocker, setIsUpdatingDocker] = useState(false);
    const [updateInProgress, setUpdateInProgress] = useState(() => {
        if (typeof window === 'undefined') return false;
        const raw = window.localStorage.getItem(UPDATE_PROGRESS_STORAGE_KEY);
        if (!raw) return false;
        const startedAt = Number(raw);
        if (Number.isFinite(startedAt) && Date.now() - startedAt <= UPDATE_PROGRESS_TTL_MS) {
            return true;
        }
        window.localStorage.removeItem(UPDATE_PROGRESS_STORAGE_KEY);
        return false;
    });

    useEffect(() => {
        if (!updateInProgress || typeof window === 'undefined') return;
        const interval = window.setInterval(() => {
            window.location.reload();
        }, 10000);
        return () => window.clearInterval(interval);
    }, [updateInProgress]);

    // Panel is reachable again after Docker update stop "System update ongoing" and reload loop.
    useEffect(() => {
        if (typeof window === 'undefined') return;
        if (!version?.last_checked) return;
        window.localStorage.removeItem(UPDATE_PROGRESS_STORAGE_KEY);
        setUpdateInProgress(false);
    }, [version?.last_checked]);

    const isLatest = !version?.update_available;
    const settingsVersion = (settings?.app_version || '').replace(/^v/i, '').trim();
    const current = version?.current
        ? version.current
        : settingsVersion
          ? {
                version: settingsVersion,
                type: 'Stable',
                release_name: 'FeatherPanel',
            }
          : null;
    const latest = version?.latest;
    const normalizedCurrentVersion = (current?.version || '').trim().toLowerCase();
    const isCurrentVersionUnknown =
        !loading && (normalizedCurrentVersion === '' || normalizedCurrentVersion === 'unknown');
    const hasLatestKnown = Boolean((latest?.version || '').trim());

    // Development builds carry the next version number before it is released, so they are compared
    // with the latest nightly by commit instead of with the latest release by version.
    const build = version?.build;
    const isDevelopmentBuild =
        build?.channel === 'development' || (current?.type || '').toLowerCase() === 'development';
    const nightly = isDevelopmentBuild ? (build?.nightly ?? null) : null;
    const shortCommit = build?.commit ? build.commit.slice(0, 7) : null;
    // GitHub has no page for a commit it could not compare (local or forked work).
    const commitUrl =
        build?.commit && nightly?.status !== 'unknown' ? `${REPOSITORY_URL}/commit/${build.commit}` : null;
    // Only a CI-built image can be replaced by pulling: a nightly zip or a git checkout updates outside the panel.
    const nightlyPullAvailable = nightly?.status === 'behind' && build?.source === 'image';

    // Releases update when the catalog says so; a build of unknown version may still pull a newer image.
    const canOfferManualDockerPull = (isCurrentVersionUnknown && hasLatestKnown) || nightlyPullAvailable;
    const showUpdateSection = !isLatest || canOfferManualDockerPull;
    const useManualPullMessaging = isLatest && canOfferManualDockerPull;

    const handleUpdateNow = async () => {
        if (isUpdatingDocker || updateInProgress) return;

        setIsUpdatingDocker(true);
        try {
            const response = await adminSettingsApi.triggerDockerUpdate();
            if (response.success) {
                if (typeof window !== 'undefined') {
                    window.localStorage.setItem(UPDATE_PROGRESS_STORAGE_KEY, String(Date.now()));
                }
                setUpdateInProgress(true);
                setShowUpdateModal(true);
                toast.success(response.message || t('admin.settings.docker_update.success'));
                return;
            }

            toast.error(getApiErrorMessageFromPayload(response, t, 'admin.settings.docker_update.failed'));
        } catch (error: unknown) {
            if (isDockerUpdateTriggerLikelyStartedError(error)) {
                if (typeof window !== 'undefined') {
                    window.localStorage.setItem(UPDATE_PROGRESS_STORAGE_KEY, String(Date.now()));
                }
                setUpdateInProgress(true);
                setShowUpdateModal(true);
                return;
            }
            toast.error(getApiErrorMessage(error, t, 'admin.settings.docker_update.failed'));
        } finally {
            setIsUpdatingDocker(false);
        }
    };

    if (loading) {
        return (
            <PageCard
                title={t('admin.version.title')}
                description={t('admin.version.description')}
                icon={Package}
                className='space-y-4 p-4 sm:p-5 [&>div:first-child]:flex-wrap [&>div:first-child]:gap-3 [&>div:first-child]:pb-4'
            >
                <AdminWidgetLoading label={t('admin.version.title')} rows={2} />
            </PageCard>
        );
    }

    return (
        <PageCard
            title={t('admin.version.title')}
            description={t('admin.version.description')}
            icon={Package}
            className='space-y-4 p-4 sm:p-5 [&>div:first-child]:flex-wrap [&>div:first-child]:gap-3 [&>div:first-child]:pb-4'
        >
            <div className='space-y-4'>
                <div className='grid gap-3 sm:grid-cols-2'>
                    <div className='bg-muted/40 rounded-lg p-4'>
                        <p className='text-muted-foreground relative text-xs font-medium'>
                            {t('admin.version.current_build')}
                        </p>
                        <h4 className='mt-1 text-base font-semibold wrap-break-word'>
                            {loading ? '…' : current?.version || 'unknown'}
                        </h4>
                        {/* A development build's type below already says what it is. */}
                        {current?.release_name && !isDevelopmentBuild ? (
                            <p className='text-muted-foreground mt-1 truncate text-xs font-medium md:text-xs'>
                                {current.release_name}
                            </p>
                        ) : null}
                        {shortCommit ? (
                            <p className='text-muted-foreground mt-1 text-xs font-medium'>
                                {t('admin.version.commit')}{' '}
                                {commitUrl ? (
                                    <a
                                        href={commitUrl}
                                        target='_blank'
                                        rel='noopener noreferrer'
                                        className='text-foreground font-mono hover:underline'
                                    >
                                        {shortCommit}
                                    </a>
                                ) : (
                                    <span className='text-foreground font-mono'>{shortCommit}</span>
                                )}
                            </p>
                        ) : null}
                        {current?.published_at ? (
                            <p className='text-muted-foreground mt-1 text-xs font-medium'>
                                {t('admin.version.published_at', {
                                    date: new Date(
                                        current.published_at.includes('T')
                                            ? current.published_at
                                            : current.published_at.replace(' ', 'T') + 'Z',
                                    ).toLocaleDateString(),
                                })}
                            </p>
                        ) : null}
                        <div className='mt-2 flex flex-wrap items-center gap-2'>
                            <span className='text-muted-foreground text-xs'>{current?.type || 'Stable'}</span>
                            {current?.is_security_release ? (
                                <span className='border-border text-foreground/80 inline-flex items-center gap-1.5 rounded-md border px-2 py-1 text-xs font-medium md:px-3'>
                                    <span className='h-1.5 w-1.5 shrink-0 rounded-full bg-red-500' />
                                    {t('admin.version.security_release')}
                                </span>
                            ) : null}
                        </div>
                    </div>

                    <div className='bg-muted/40 rounded-lg p-4'>
                        <p className='text-muted-foreground relative text-xs font-medium'>
                            {t('admin.version.latest_build')}
                        </p>
                        <h4 className='mt-1 text-base font-semibold wrap-break-word'>
                            {loading ? '…' : latest?.version || current?.version || t('admin.version.no_releases_yet')}
                        </h4>
                        {/* Releases are often named after their tag ("v1.5.7"), which repeats the version. */}
                        {latest?.release_name &&
                        latest.release_name.replace(/^v/i, '') !== latest.version.replace(/^v/i, '') ? (
                            <p className='text-muted-foreground mt-1 truncate text-xs font-medium md:text-xs'>
                                {latest.release_name}
                            </p>
                        ) : null}
                        {latest?.published_at ? (
                            <p className='text-muted-foreground mt-1 text-xs font-medium'>
                                {t('admin.version.published_at', {
                                    date: new Date(
                                        latest.published_at.includes('T')
                                            ? latest.published_at
                                            : latest.published_at.replace(' ', 'T') + 'Z',
                                    ).toLocaleDateString(),
                                })}
                            </p>
                        ) : null}
                        <div className='mt-2 flex flex-wrap items-center gap-2'>
                            {latest?.type ? <span className='text-muted-foreground text-xs'>{latest.type}</span> : null}
                            {latest?.is_security_release ? (
                                <span className='border-border text-foreground/80 inline-flex items-center gap-1.5 rounded-md border px-2 py-1 text-xs font-medium md:px-3'>
                                    <span className='h-1.5 w-1.5 shrink-0 rounded-full bg-red-500' />
                                    {t('admin.version.security_release')}
                                </span>
                            ) : null}
                        </div>
                    </div>
                </div>

                {isDevelopmentBuild && version ? (
                    <NightlyStatus nightly={nightly} source={build?.source ?? null} />
                ) : null}

                {!isDevelopmentBuild &&
                version?.current_listed_on_update_server === false &&
                Boolean(current?.version) ? (
                    <div
                        className='text-foreground fp-surface-inset flex items-start gap-3 rounded-lg border p-3 md:rounded-lg md:p-4 [&_svg]:text-amber-500'
                        role='status'
                    >
                        <AlertTriangle className='mt-0.5 h-5 w-5 shrink-0' aria-hidden />
                        <div className='min-w-0 space-y-1'>
                            <p className='text-xs font-medium'>{t('admin.version.unlisted_update_server_badge')}</p>
                            <p className='text-xs leading-relaxed font-medium opacity-90 md:text-xs'>
                                {t('admin.version.unlisted_update_server_hint')}
                            </p>
                        </div>
                    </div>
                ) : null}

                <div className='flex flex-col gap-3'>
                    {loading || !version ? (
                        <p role='status' className='text-muted-foreground py-3 text-sm'>
                            {loading ? t('common.loading') : t('admin.system_health.status.unavailable')}
                        </p>
                    ) : !showUpdateSection ? (
                        // Development builds already say where they stand in the nightly status above.
                        isDevelopmentBuild ? null : (
                            <div className='flex items-center justify-between gap-3 rounded-lg border px-3 py-2'>
                                <div className='flex items-center gap-2'>
                                    <CheckCircle2 className='h-4 w-4 text-emerald-500' />
                                    <p className='text-sm'>{t('admin.version.up_to_date')}</p>
                                </div>
                                <Button variant='ghost' size='sm' asChild>
                                    <Link href='/admin/updates'>{t('common.view')}</Link>
                                </Button>
                            </div>
                        )
                    ) : (
                        <div className='fp-surface-inset flex flex-col gap-3 rounded-lg border p-3'>
                            <div className='flex items-center justify-between gap-3'>
                                <div className='flex items-center gap-3'>
                                    <Download className='h-4 w-4 shrink-0 text-amber-500' />
                                    <div className='space-y-0.5'>
                                        <p className='text-sm font-medium'>
                                            {useManualPullMessaging && nightlyPullAvailable
                                                ? t('admin.version.nightly.pull_title')
                                                : useManualPullMessaging
                                                  ? t('admin.version.docker_pull_offer_title')
                                                  : isCurrentVersionUnknown
                                                    ? t('admin.version.current_version_unknown')
                                                    : t('admin.version.update_available', {
                                                          version: latest?.version || t('common.unknown'),
                                                      })}
                                        </p>
                                    </div>
                                </div>
                                <Button size='sm' variant='outline' asChild>
                                    <Link href='/admin/updates'>{t('admin_updates.title')}</Link>
                                </Button>
                            </div>
                            <Button
                                variant='warning'
                                className='w-full'
                                onClick={() => setShowUpdateModal(true)}
                                disabled={isUpdatingDocker || updateInProgress}
                                loading={isUpdatingDocker}
                            >
                                {isUpdatingDocker
                                    ? t('admin.settings.docker_update.updating')
                                    : t('admin.version.update_now')}
                            </Button>
                        </div>
                    )}

                    {(current?.php_version || version?.project?.min_supported_php || version?.runtime_php) && (
                        <div className='flex flex-col gap-1.5 rounded-lg border p-3'>
                            <div className='flex items-center gap-2 md:gap-3'>
                                <Cpu className='text-muted-foreground h-4 w-4 shrink-0' />
                                <p className='text-muted-foreground text-xs font-medium wrap-break-word md:text-xs'>
                                    {t('admin.version.recommended_php')}{' '}
                                    <span className='text-foreground'>
                                        {current?.php_version ||
                                            [version?.project?.min_supported_php, version?.project?.max_supported_php]
                                                .filter(Boolean)
                                                .join('-') ||
                                            '-'}
                                    </span>
                                </p>
                            </div>
                            {version?.runtime_php ? (
                                <p className='text-muted-foreground pl-6 text-xs font-medium md:text-xs'>
                                    {t('admin.version.running_php')}{' '}
                                    <span className='text-foreground'>{version.runtime_php}</span>
                                </p>
                            ) : null}
                        </div>
                    )}

                    {version?.project?.description ? (
                        <p className='text-muted-foreground text-xs leading-relaxed md:text-xs'>
                            {version.project.description}
                        </p>
                    ) : null}

                    <ReleaseNotesPanel
                        current={current}
                        latest={latest}
                        updateAvailable={Boolean(version?.update_available)}
                        defaultOpen={Boolean(version?.update_available)}
                    />

                    <div className='grid grid-cols-1 gap-2 sm:grid-cols-2 lg:grid-cols-4'>
                        <Link
                            href='/admin/updates'
                            className='border-border hover:bg-foreground/[0.04] flex h-8 items-center justify-center gap-2 rounded-md border px-3 text-xs font-medium transition-colors'
                        >
                            <RefreshCcw className='text-muted-foreground h-3.5 w-3.5 shrink-0' />
                            <span className='truncate'>{t('admin_updates.title')}</span>
                        </Link>
                        <Button
                            type='button'
                            variant='outline'
                            className='h-8 justify-center gap-2 text-xs'
                            onClick={() => setIntegrityOpen(true)}
                        >
                            <ShieldCheck className='text-muted-foreground h-3.5 w-3.5 shrink-0' />
                            <span className='truncate'>{t('admin.version.verify_integrity')}</span>
                        </Button>
                        {(latest?.github_html_url || current?.github_html_url || version?.project?.github_url) && (
                            <a
                                href={
                                    (version?.update_available ? latest?.github_html_url : current?.github_html_url) ||
                                    version?.project?.github_url ||
                                    'https://github.com/MythicaLTD/FeatherPanel'
                                }
                                target='_blank'
                                rel='noopener noreferrer'
                                className='border-border hover:bg-foreground/[0.04] flex h-8 items-center justify-center gap-2 rounded-md border px-3 text-xs font-medium transition-colors'
                            >
                                <ExternalLink className='text-muted-foreground h-3.5 w-3.5 shrink-0' />
                                <span className='truncate'>{t('admin.version.view_on_github')}</span>
                            </a>
                        )}
                        <a
                            href='https://featherpanel.com'
                            target='_blank'
                            rel='noopener noreferrer'
                            className='border-border hover:bg-foreground/[0.04] flex h-8 items-center justify-center gap-2 rounded-md border px-3 text-xs font-medium transition-colors'
                        >
                            <ExternalLink className='text-muted-foreground h-3.5 w-3.5 shrink-0' />
                            <span className='truncate'>{t('admin.version.official_site')}</span>
                        </a>
                    </div>

                    {version?.last_checked && (
                        <p className='text-muted-foreground text-xs'>
                            {t('admin.version.last_checked', { date: formatApiDate(version.last_checked, 'datetime') })}
                        </p>
                    )}
                </div>
            </div>

            <IntegrityCheckDialog open={integrityOpen} onOpenChange={setIntegrityOpen} />

            {showUpdateModal && !updateInProgress && (
                <div className='fp-scrim fixed inset-0 z-50 flex items-center justify-center p-4'>
                    <div className='bg-background border-border animate-in fade-in zoom-in-95 w-full max-w-xl rounded-lg border shadow-sm duration-300 md:rounded-lg'>
                        <div className='fp-surface border border-b p-4 md:p-6'>
                            <h2 className='text-lg font-semibold md:text-2xl'>
                                {t('admin.settings.docker_update.confirm_modal.title')}
                            </h2>
                            <p className='text-muted-foreground mt-2 text-sm leading-relaxed md:text-base'>
                                {t('admin.settings.docker_update.confirm_modal.description')}
                            </p>
                        </div>
                        <div className='flex justify-end gap-2 p-4 md:p-6'>
                            <Button variant='outline' onClick={() => setShowUpdateModal(false)}>
                                {t('admin.settings.docker_update.confirm_modal.cancel')}
                            </Button>
                            <Button onClick={handleUpdateNow} disabled={isUpdatingDocker} loading={isUpdatingDocker}>
                                {isUpdatingDocker
                                    ? t('admin.settings.docker_update.updating')
                                    : t('admin.settings.docker_update.confirm_modal.confirm')}
                            </Button>
                        </div>
                    </div>
                </div>
            )}

            {showUpdateModal && updateInProgress && (
                <div className='fp-scrim fixed inset-0 z-50 flex items-center justify-center p-4'>
                    <div className='bg-background border-border animate-in fade-in zoom-in-95 w-full max-w-xl rounded-lg border shadow-sm duration-300 md:rounded-lg'>
                        <div className='fp-surface flex items-center justify-between border border-b p-4 md:p-6'>
                            <div>
                                <h2 className='text-lg font-semibold md:text-2xl'>
                                    {t('admin.settings.docker_update.progress_modal.title')}
                                </h2>
                            </div>
                            <X className='text-muted-foreground/60 h-5 w-5 shrink-0' />
                        </div>
                        <div className='p-4 md:p-6'>
                            <p className='text-muted-foreground text-sm leading-relaxed md:text-base'>
                                {t('admin.settings.docker_update.progress_modal.description')}
                            </p>
                        </div>
                    </div>
                </div>
            )}
        </PageCard>
    );
}

type NightlyStatusProps = {
    nightly: PanelBuildInfo['nightly'];
    source: PanelBuildInfo['source'];
};

/** Where a development build stands against the latest nightly, and how to catch up when it is behind. */
function NightlyStatus({ nightly, source }: NightlyStatusProps) {
    const { t } = useTranslation();

    let Icon: LucideIcon = AlertTriangle;
    let iconClass = 'text-amber-500';
    let title: string;
    let hint: string;

    switch (nightly?.status) {
        case 'latest':
            Icon = CheckCircle2;
            iconClass = 'text-emerald-500';
            title = t('admin.version.nightly.latest_title');
            hint = t('admin.version.nightly.latest_hint');
            break;
        case 'behind':
            Icon = Download;
            title = t('admin.version.nightly.behind_title', { count: String(nightly.behind_by) });
            hint =
                source === 'image'
                    ? t('admin.version.nightly.behind_hint_image')
                    : source === 'archive'
                      ? t('admin.version.nightly.behind_hint_archive')
                      : t('admin.version.nightly.behind_hint_git');
            break;
        case 'ahead':
            Icon = GitBranch;
            iconClass = 'text-sky-500';
            title = t('admin.version.nightly.ahead_title', { count: String(nightly.ahead_by) });
            hint = t('admin.version.nightly.ahead_hint');
            break;
        case 'diverged':
            Icon = GitBranch;
            title = t('admin.version.nightly.diverged_title');
            hint = t('admin.version.nightly.diverged_hint', {
                behind: String(nightly.behind_by),
                ahead: String(nightly.ahead_by),
            });
            break;
        case 'unknown':
            title = t('admin.version.nightly.unknown_title');
            hint = t('admin.version.nightly.unknown_hint');
            break;
        default:
            title = t('admin.version.nightly.no_commit_title');
            hint = t('admin.version.nightly.no_commit_hint');
    }

    const compareUrl =
        nightly && nightly.status !== 'latest' && nightly.status !== 'unknown' ? nightly.compare_url : null;

    return (
        <div className='fp-surface-inset flex items-start gap-3 rounded-lg border p-3' role='status'>
            <Icon className={`mt-0.5 h-5 w-5 shrink-0 ${iconClass}`} aria-hidden />
            <div className='min-w-0 space-y-1'>
                <p className='text-xs font-medium'>{title}</p>
                <p className='text-muted-foreground text-xs leading-relaxed'>{hint}</p>
                {compareUrl ? (
                    <a
                        href={compareUrl}
                        target='_blank'
                        rel='noopener noreferrer'
                        className='text-foreground inline-flex items-center gap-1 text-xs font-medium hover:underline'
                    >
                        {t('admin.version.nightly.view_compare')}
                        <ExternalLink className='h-3 w-3' aria-hidden />
                    </a>
                ) : null}
            </div>
        </div>
    );
}
