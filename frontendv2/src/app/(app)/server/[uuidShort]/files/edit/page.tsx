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

import { useEffect, useState, useRef, useCallback, use, useMemo } from 'react';
import { useRouter } from 'next/navigation';
import type { OnMount } from '@monaco-editor/react';
import { filesApi, isFileNotFoundError } from '@/lib/files-api';
import { toast } from 'sonner';
import { Save, Loader2, Lock, CheckCircle2, Boxes, Monitor, Smartphone, Sparkles, History, Users } from 'lucide-react';
import { useServerPermissions } from '@/hooks/useServerPermissions';
import { usePluginWidgets } from '@/hooks/usePluginWidgets';
import { useFileEditorEngine } from '@/hooks/useFileEditorEngine';
import { getSaveShortcutLabel, useSaveShortcut } from '@/hooks/useSaveShortcut';
import { EditorFileInfo } from '@/components/server/files/EditorFileInfo';
import { useTheme } from '@/contexts/ThemeContext';
import { Button } from '@/components/featherui/Button';
import { ServerPageHeader } from '@/components/server/ServerPageHeader';
import { useTranslation } from '@/contexts/TranslationContext';
import { useSettings } from '@/contexts/SettingsContext';
import { isEnabledUnlessExplicitlyFalse } from '@/lib/utils';
import { WidgetRenderer } from '@/components/server/WidgetRenderer';
import { FileTextEditor } from '@/components/server/files/FileTextEditor';
import { EditorTabs, editorDrafts, editorTabs, queueFileSave } from '@/components/server/files/EditorTabs';
import { MinecraftServerPropertiesEditor } from '@/components/server/files/editors/MinecraftServerPropertiesEditor';
import { SpigotConfigurationEditor } from '@/components/server/files/editors/SpigotConfigurationEditor';
import { OpsEditor } from '@/components/server/files/editors/OpsEditor';
import { BannedPlayersEditor } from '@/components/server/files/editors/BannedPlayersEditor';
import { BannedIpsEditor } from '@/components/server/files/editors/BannedIpsEditor';
import { WhitelistEditor } from '@/components/server/files/editors/WhitelistEditor';
import { BukkitConfigurationEditor } from '@/components/server/files/editors/BukkitConfigurationEditor';
import { CommandsEditor } from '@/components/server/files/editors/CommandsEditor';
import { isBinaryLikeFileName } from '@/lib/binary-like-file-names';
import { safeBack } from '@/lib/safe-back';
import { joinServerFilePath } from '@/lib/server-switch';
import { AiHelperDialog, useAiHelperAvailable } from '@/components/server/AiHelperDialog';
import type { AiHelperRequest } from '@/lib/api/aiEditorHelper';
import { useServer } from '@/contexts/ServerContext';
import { useSession } from '@/contexts/SessionContext';
import { supportsDaemonFeature } from '@/lib/daemonCapabilities';
import { FileHistorySheet } from '@/components/server/files/FileHistorySheet';
import { CollaborativeFileEditor } from '@/components/server/files/CollaborativeFileEditor';
import { CollabPresenceBar } from '@/components/server/files/CollabPresenceBar';
import { useFileCollaboration } from '@/hooks/useFileCollaboration';

const COLLAB_PREF_KEY = 'featherpanel:file-collab-enabled';

export default function FileEditorPage({
    params,
    searchParams,
}: {
    params: Promise<{ uuidShort: string }>;
    searchParams: Promise<{ file?: string; directory?: string }>;
}) {
    const { uuidShort } = use(params);
    const { file: rawFileName, directory = '/' } = use(searchParams);
    const fileName = rawFileName?.trim() ?? '';
    const fullPath = fileName ? joinServerFilePath(directory, fileName) : '';

    // Switching tabs only changes the query string, so Next keeps this page mounted. A key per file
    // gives every tab its own editor state (content, dirty flag, language, editor model) instead of
    // carrying the previous file's buffer into the next one.
    return (
        <FileEditor
            key={`${uuidShort}:${fullPath}`}
            uuidShort={uuidShort}
            fileName={fileName}
            directory={directory}
            fullPath={fullPath}
        />
    );
}

function FileEditor({
    uuidShort,
    fileName,
    directory,
    fullPath,
}: {
    uuidShort: string;
    fileName: string;
    directory: string;
    fullPath: string;
}) {
    const { t } = useTranslation();
    const router = useRouter();
    const { theme } = useTheme();

    const [content, setContent] = useState('');
    const [originalContent, setOriginalContent] = useState('');
    const [loading, setLoading] = useState(true);
    const [saving, setSaving] = useState(false);
    const [useMinecraftEditor, setUseMinecraftEditor] = useState(false);
    const [useSpigotEditor, setUseSpigotEditor] = useState(false);
    const [useOpsEditor, setUseOpsEditor] = useState(false);
    const [useBannedPlayersEditor, setUseBannedPlayersEditor] = useState(false);
    const [useBannedIpsEditor, setUseBannedIpsEditor] = useState(false);
    const [useWhitelistEditor, setUseWhitelistEditor] = useState(false);
    const [useBukkitEditor, setUseBukkitEditor] = useState(false);
    const [useCommandsEditor, setUseCommandsEditor] = useState(false);
    const [useRawEditor, setUseRawEditor] = useState(false);
    const [aiOpen, setAiOpen] = useState(false);
    const [aiRequest, setAiRequest] = useState<AiHelperRequest | null>(null);

    // eslint-disable-next-line @typescript-eslint/no-explicit-any
    const editorRef = useRef<any>(null);
    // Path whose content is currently loaded; drafts are only stored under that path.
    const loadedPathRef = useRef<string | null>(null);
    const discardedRef = useRef(false);

    const { engine, toggleEngine } = useFileEditorEngine();

    const { hasPermission } = useServerPermissions(uuidShort);
    const canEdit = hasPermission('file.update');
    const canReadContent = hasPermission('file.read-content');
    const aiHelperAvailable = useAiHelperAvailable();

    const { server } = useServer();
    const { user } = useSession();
    const { settings } = useSettings();
    const historySupported =
        canReadContent &&
        isEnabledUnlessExplicitlyFalse(settings?.server_file_history_enabled) &&
        supportsDaemonFeature(server?.node?.capabilities, 'file_history', server?.node?.daemon_type);
    const collabSupported =
        canReadContent &&
        isEnabledUnlessExplicitlyFalse(settings?.server_file_collaboration_enabled) &&
        supportsDaemonFeature(server?.node?.capabilities, 'file_collaboration', server?.node?.daemon_type);
    const [historyOpen, setHistoryOpen] = useState(false);
    const [collabEnabled, setCollabEnabled] = useState(false);
    useEffect(() => {
        try {
            setCollabEnabled(window.localStorage.getItem(COLLAB_PREF_KEY) === '1');
        } catch {
            // storage unavailable
        }
    }, []);
    const toggleCollab = useCallback(() => {
        setCollabEnabled((prev) => {
            const next = !prev;
            try {
                window.localStorage.setItem(COLLAB_PREF_KEY, next ? '1' : '0');
            } catch {
                // storage unavailable
            }
            return next;
        });
    }, []);
    const collabUser = useMemo(
        () => ({ uuid: String(user?.id ?? ''), name: user?.username || t('files.collab.you') }),
        [user?.id, user?.username, t],
    );
    const collab = useFileCollaboration({
        enabled: collabEnabled && collabSupported && Boolean(fullPath),
        path: fullPath,
        user: collabUser,
    });
    const collabActive = collabEnabled && collabSupported && collab.status === 'synced' && collab.session !== null;

    const { fetchWidgets, getWidgets } = usePluginWidgets('server-file-editor');

    const isMinecraftProperties = useMemo(() => fileName.trim().toLowerCase() === 'server.properties', [fileName]);

    const looksLikeMinecraftProperties = useMemo(() => {
        if (!content) return false;
        const signatureKeys = ['motd=', 'gamemode=', 'difficulty=', 'level-name=', 'online-mode='];
        return signatureKeys.every((signature) => content.includes(signature));
    }, [content]);

    const shouldOfferMinecraftEditor = useMemo(
        () => isMinecraftProperties && looksLikeMinecraftProperties,
        [isMinecraftProperties, looksLikeMinecraftProperties],
    );

    const isSpigotConfiguration = useMemo(() => fileName.trim().toLowerCase() === 'spigot.yml', [fileName]);

    const looksLikeSpigotConfiguration = useMemo(() => {
        if (!content) return false;
        const signatureKeys = ['settings:', 'messages:', 'world-settings:', 'commands:'];
        return signatureKeys.some((signature) => content.includes(signature));
    }, [content]);

    const shouldOfferSpigotEditor = useMemo(
        () => isSpigotConfiguration && looksLikeSpigotConfiguration,
        [isSpigotConfiguration, looksLikeSpigotConfiguration],
    );

    const isOpsFile = useMemo(() => fileName.trim().toLowerCase() === 'ops.json', [fileName]);
    const isBannedPlayersFile = useMemo(() => fileName.trim().toLowerCase() === 'banned-players.json', [fileName]);
    const isBannedIpsFile = useMemo(() => fileName.trim().toLowerCase() === 'banned-ips.json', [fileName]);
    const isWhitelistFile = useMemo(() => fileName.trim().toLowerCase() === 'whitelist.json', [fileName]);
    const isBukkitFile = useMemo(() => fileName.trim().toLowerCase() === 'bukkit.yml', [fileName]);
    const isCommandsFile = useMemo(() => fileName.trim().toLowerCase() === 'commands.yml', [fileName]);

    const ideOpenBlocked = useMemo(() => isBinaryLikeFileName(fileName), [fileName]);

    const looksLikeOpsFile = useMemo(() => {
        if (!isOpsFile || !content) return false;
        try {
            const parsed = JSON.parse(content);
            return Array.isArray(parsed) && parsed.every((item) => item && typeof item === 'object' && 'uuid' in item);
        } catch {
            return false;
        }
    }, [isOpsFile, content]);

    const looksLikeBannedPlayersFile = useMemo(() => {
        if (!isBannedPlayersFile || !content) return false;
        try {
            const parsed = JSON.parse(content);
            return Array.isArray(parsed) && parsed.every((item) => item && typeof item === 'object' && 'uuid' in item);
        } catch {
            return false;
        }
    }, [isBannedPlayersFile, content]);

    const looksLikeBannedIpsFile = useMemo(() => {
        if (!isBannedIpsFile || !content) return false;
        try {
            const parsed = JSON.parse(content);
            return Array.isArray(parsed) && parsed.every((item) => item && typeof item === 'object' && 'ip' in item);
        } catch {
            return false;
        }
    }, [isBannedIpsFile, content]);

    const shouldOfferOpsEditor = useMemo(() => isOpsFile && looksLikeOpsFile, [isOpsFile, looksLikeOpsFile]);
    const shouldOfferBannedPlayersEditor = useMemo(
        () => isBannedPlayersFile && looksLikeBannedPlayersFile,
        [isBannedPlayersFile, looksLikeBannedPlayersFile],
    );
    const shouldOfferBannedIpsEditor = useMemo(
        () => isBannedIpsFile && looksLikeBannedIpsFile,
        [isBannedIpsFile, looksLikeBannedIpsFile],
    );

    const looksLikeWhitelistFile = useMemo(() => {
        if (!isWhitelistFile || !content) return false;
        try {
            const parsed = JSON.parse(content);
            return Array.isArray(parsed) && parsed.every((item) => typeof item === 'string');
        } catch {
            return false;
        }
    }, [isWhitelistFile, content]);

    const shouldOfferWhitelistEditor = useMemo(
        () => isWhitelistFile && looksLikeWhitelistFile,
        [isWhitelistFile, looksLikeWhitelistFile],
    );

    const looksLikeBukkitFile = useMemo(() => {
        if (!isBukkitFile || !content) return false;
        const signatureKeys = ['settings:', 'spawn-limits:', 'chunk-gc:', 'ticks-per:'];
        return signatureKeys.some((signature) => content.includes(signature));
    }, [isBukkitFile, content]);

    const shouldOfferBukkitEditor = useMemo(
        () => isBukkitFile && looksLikeBukkitFile,
        [isBukkitFile, looksLikeBukkitFile],
    );

    const looksLikeCommandsFile = useMemo(() => {
        if (!isCommandsFile || !content) return false;
        const signatureKeys = ['command-block-overrides:', 'ignore-vanilla-permissions:', 'aliases:'];
        return signatureKeys.some((signature) => content.includes(signature));
    }, [isCommandsFile, content]);

    const shouldOfferCommandsEditor = useMemo(
        () => isCommandsFile && looksLikeCommandsFile,
        [isCommandsFile, looksLikeCommandsFile],
    );

    useEffect(() => {
        if (!loading && content && !useRawEditor) {
            if (shouldOfferMinecraftEditor) {
                setUseMinecraftEditor(true);
            } else if (shouldOfferSpigotEditor) {
                setUseSpigotEditor(true);
            } else if (shouldOfferOpsEditor) {
                setUseOpsEditor(true);
            } else if (shouldOfferBannedPlayersEditor) {
                setUseBannedPlayersEditor(true);
            } else if (shouldOfferBannedIpsEditor) {
                setUseBannedIpsEditor(true);
            } else if (shouldOfferWhitelistEditor) {
                setUseWhitelistEditor(true);
            } else if (shouldOfferBukkitEditor) {
                setUseBukkitEditor(true);
            } else if (shouldOfferCommandsEditor) {
                setUseCommandsEditor(true);
            }
        }
    }, [
        loading,
        content,
        shouldOfferMinecraftEditor,
        shouldOfferSpigotEditor,
        shouldOfferOpsEditor,
        shouldOfferBannedPlayersEditor,
        shouldOfferBannedIpsEditor,
        shouldOfferWhitelistEditor,
        shouldOfferBukkitEditor,
        shouldOfferCommandsEditor,
        useRawEditor,
    ]);

    const fetchContent = useCallback(async () => {
        if (!fileName || !fullPath) return;

        setLoading(true);
        try {
            const controller = new AbortController();
            const timeoutId = setTimeout(() => controller.abort(), 30000);

            const data = await Promise.race([
                filesApi.getFileContent(uuidShort, fullPath),
                new Promise<never>((_, reject) => setTimeout(() => reject(new Error('Request timeout')), 30000)),
            ]);

            clearTimeout(timeoutId);
            const draft = editorDrafts.get(uuidShort, fullPath);
            setContent(draft !== null && draft !== data ? draft : data);
            setOriginalContent(data);
            loadedPathRef.current = fullPath;
        } catch (error) {
            console.error(error);
            if (isFileNotFoundError(error)) {
                router.replace(`/server/${uuidShort}/files`);
                return;
            }
            if (error instanceof Error && error.message === 'Request timeout') {
                toast.error(t('files.editor.load_timeout'));
            } else {
                toast.error(t('files.editor.load_error'));
            }
        } finally {
            setLoading(false);
        }
    }, [uuidShort, fullPath, fileName, t, router]);

    useEffect(() => {
        if (!fileName) {
            router.replace(`/server/${uuidShort}/files`);
            return;
        }
        if (uuidShort && directory) {
            fetchContent();
        }
    }, [uuidShort, fileName, directory, fetchContent, router]);

    useEffect(() => {
        fetchWidgets();
    }, [fetchWidgets]);

    useEffect(() => {
        if (loading || !fullPath || loadedPathRef.current !== fullPath || discardedRef.current) return;
        editorDrafts.set(uuidShort, fullPath, content !== originalContent ? content : null);
    }, [content, originalContent, loading, fullPath, uuidShort]);

    // Fall back to normal editing when live collaboration cannot start or drops.
    useEffect(() => {
        if (collabEnabled && collabSupported && collab.status === 'error') {
            toast.warning(t('files.collab.fallback'));
            setCollabEnabled(false);
        }
    }, [collabEnabled, collabSupported, collab.status, t]);

    useEffect(() => {
        if (collab.lastSavedAt) {
            setOriginalContent(content);
            toast.success(t('files.collab.saved'));
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [collab.lastSavedAt]);

    const handleSave = useCallback(
        async (newContent?: string) => {
            if (!canEdit) return;
            if (collabActive && newContent === undefined) {
                if (!collab.save()) toast.error(t('files.editor.save_error'));
                return;
            }

            const contentToSave = newContent ?? content;
            setSaving(true);
            const toastId = toast.loading(t('files.editor.saving'));
            try {
                await queueFileSave(uuidShort, fullPath, () =>
                    filesApi.saveFileContent(uuidShort, fullPath, contentToSave),
                );
                setContent(contentToSave);
                setOriginalContent(contentToSave);
                toast.success(t('files.editor.save_success'), { id: toastId });
            } catch (error) {
                console.error(error);
                toast.error(t('files.editor.save_error'), { id: toastId });
            } finally {
                setSaving(false);
            }
        },
        [canEdit, content, uuidShort, fullPath, t, collabActive, collab],
    );

    useSaveShortcut(
        () => {
            void handleSave();
        },
        {
            enabled: canEdit && (collabActive ? collab.dirty : content !== originalContent),
            disabled: saving,
        },
    );

    const handleSwitchToRawEditor = () => {
        setUseMinecraftEditor(false);
        setUseSpigotEditor(false);
        setUseOpsEditor(false);
        setUseBannedPlayersEditor(false);
        setUseBannedIpsEditor(false);
        setUseWhitelistEditor(false);
        setUseBukkitEditor(false);
        setUseCommandsEditor(false);
        setUseRawEditor(true);
    };

    const handleSwitchToVisualEditor = () => {
        setUseRawEditor(false);
        if (shouldOfferMinecraftEditor) {
            setUseMinecraftEditor(true);
        } else if (shouldOfferSpigotEditor) {
            setUseSpigotEditor(true);
        } else if (shouldOfferOpsEditor) {
            setUseOpsEditor(true);
        } else if (shouldOfferBannedPlayersEditor) {
            setUseBannedPlayersEditor(true);
        } else if (shouldOfferBannedIpsEditor) {
            setUseBannedIpsEditor(true);
        } else if (shouldOfferWhitelistEditor) {
            setUseWhitelistEditor(true);
        } else if (shouldOfferBukkitEditor) {
            setUseBukkitEditor(true);
        } else if (shouldOfferCommandsEditor) {
            setUseCommandsEditor(true);
        }
    };

    const handleEditorMount: OnMount = (editor) => {
        editorRef.current = editor;
    };

    const editorEngineLabel =
        engine === 'monaco' ? t('files.editor.engine_monaco') : t('files.editor.engine_codemirror');

    if (loading) {
        return (
            <div className='relative flex min-h-screen flex-col gap-6 overflow-hidden pb-20'>
                <div className='animate-pulse'>
                    <div className='bg-muted/40 mb-2 h-8 w-48 rounded-lg' />
                    <div className='bg-muted/40 h-4 w-96 rounded-lg' />
                </div>

                <div className='fp-surface relative flex min-h-[600px] flex-1 items-center justify-center overflow-hidden rounded-xl border p-1'>
                    <div className='relative z-10 flex flex-col items-center gap-6'>
                        <div className='bg-primary/10 border-primary/20 flex h-20 w-20 items-center justify-center rounded-3xl border'>
                            <Loader2 className='text-primary h-10 w-10 animate-spin' />
                        </div>
                        <div className='space-y-2 text-center'>
                            <h3 className='text-foreground text-lg font-bold tracking-tight'>
                                {t('files.editor.loading_title')}
                            </h3>
                            <p className='text-muted-foreground animate-pulse text-xs font-medium tracking-[0.3em] uppercase'>
                                {t('files.editor.loading_description')}
                            </p>
                        </div>
                    </div>
                </div>
            </div>
        );
    }

    return (
        <div className='relative flex min-h-0 flex-1 flex-col gap-6 overflow-y-auto pb-4'>
            <WidgetRenderer widgets={getWidgets('server-file-editor', 'top-of-page')} />
            <ServerPageHeader
                title={t('files.editor.title', { file: fileName })}
                description={t('files.editor.description', { path: fullPath })}
            />
            <WidgetRenderer widgets={getWidgets('server-file-editor', 'after-header')} />
            <EditorTabs
                serverUuid={uuidShort}
                directory={directory}
                file={fileName}
                activeDirty={!loading && content !== originalContent}
            />

            {!loading && content && useMinecraftEditor && shouldOfferMinecraftEditor ? (
                <MinecraftServerPropertiesEditor
                    content={content}
                    readonly={!canEdit}
                    saving={saving}
                    onSave={handleSave}
                    onSwitchToRaw={handleSwitchToRawEditor}
                />
            ) : !loading && content && useSpigotEditor && shouldOfferSpigotEditor ? (
                <SpigotConfigurationEditor
                    content={content}
                    readonly={!canEdit}
                    saving={saving}
                    onSave={handleSave}
                    onSwitchToRaw={handleSwitchToRawEditor}
                />
            ) : !loading && content && useOpsEditor && shouldOfferOpsEditor ? (
                <OpsEditor
                    content={content}
                    readonly={!canEdit}
                    saving={saving}
                    onSave={handleSave}
                    onSwitchToRaw={handleSwitchToRawEditor}
                />
            ) : !loading && content && useBannedPlayersEditor && shouldOfferBannedPlayersEditor ? (
                <BannedPlayersEditor
                    content={content}
                    readonly={!canEdit}
                    saving={saving}
                    onSave={handleSave}
                    onSwitchToRaw={handleSwitchToRawEditor}
                />
            ) : !loading && content && useBannedIpsEditor && shouldOfferBannedIpsEditor ? (
                <BannedIpsEditor
                    content={content}
                    readonly={!canEdit}
                    saving={saving}
                    onSave={handleSave}
                    onSwitchToRaw={handleSwitchToRawEditor}
                />
            ) : !loading && content && useWhitelistEditor && shouldOfferWhitelistEditor ? (
                <WhitelistEditor
                    content={content}
                    readonly={!canEdit}
                    saving={saving}
                    onSave={handleSave}
                    onSwitchToRaw={handleSwitchToRawEditor}
                />
            ) : !loading && content && useBukkitEditor && shouldOfferBukkitEditor ? (
                <BukkitConfigurationEditor
                    content={content}
                    readonly={!canEdit}
                    saving={saving}
                    onSave={handleSave}
                    onSwitchToRaw={handleSwitchToRawEditor}
                />
            ) : !loading && content && useCommandsEditor && shouldOfferCommandsEditor ? (
                <CommandsEditor
                    content={content}
                    readonly={!canEdit}
                    saving={saving}
                    onSave={handleSave}
                    onSwitchToRaw={handleSwitchToRawEditor}
                />
            ) : (
                <div className='fp-surface group hover:border-border/80 relative flex min-h-0 flex-1 flex-col overflow-hidden rounded-xl border p-1 transition-all'>
                    <div className='border-border/40 bg-muted/30 flex shrink-0 flex-col gap-3 border-b p-3 sm:flex-row sm:items-center sm:justify-between'>
                        <EditorFileInfo
                            fileName={fileName}
                            directory={directory}
                            engineLabel={editorEngineLabel}
                            dirty={collabActive ? collab.dirty : content !== originalContent}
                            saving={saving}
                        />
                        <div className='flex flex-wrap items-center gap-2 sm:justify-end sm:gap-3'>
                            {collabSupported && (
                                <Button
                                    size='sm'
                                    variant={collabEnabled ? 'default' : 'outline'}
                                    className='gap-2'
                                    onClick={toggleCollab}
                                    aria-pressed={collabEnabled}
                                    data-testid='collab-toggle'
                                    title={collabEnabled ? t('files.collab.disable') : t('files.collab.enable')}
                                >
                                    <Users className='h-4 w-4' />
                                    <span className='hidden sm:inline'>{t('files.collab.toggle')}</span>
                                </Button>
                            )}
                            {historySupported && (
                                <Button
                                    size='sm'
                                    variant='outline'
                                    className='gap-2'
                                    onClick={() => setHistoryOpen(true)}
                                    data-testid='file-history-open'
                                >
                                    <History className='h-4 w-4' />
                                    <span className='hidden sm:inline'>{t('files.history.open')}</span>
                                </Button>
                            )}
                            <Button
                                size='sm'
                                variant='outline'
                                className='gap-2'
                                onClick={toggleEngine}
                                disabled={collabActive}
                                title={
                                    engine === 'monaco'
                                        ? t('files.editor.switch_to_codemirror')
                                        : t('files.editor.switch_to_monaco')
                                }
                            >
                                {engine === 'monaco' ? (
                                    <Smartphone className='h-4 w-4' />
                                ) : (
                                    <Monitor className='h-4 w-4' />
                                )}
                                <span className='hidden sm:inline'>
                                    {engine === 'monaco'
                                        ? t('files.editor.switch_to_codemirror')
                                        : t('files.editor.switch_to_monaco')}
                                </span>
                            </Button>
                            {shouldOfferMinecraftEditor && useRawEditor && (
                                <Button
                                    size='sm'
                                    className='gap-2'
                                    variant='outline'
                                    onClick={handleSwitchToVisualEditor}
                                >
                                    <CheckCircle2 className='h-4 w-4' />
                                    {t('files.editors.minecraftProperties.prompt.useGui')}
                                </Button>
                            )}
                            {!canEdit && (
                                <div className='flex items-center gap-2 rounded-lg border border-yellow-500/20 bg-yellow-500/10 px-3 py-1 text-xs font-bold tracking-wider text-yellow-600 uppercase dark:text-yellow-400'>
                                    <Lock className='h-3 w-3' />
                                    {t('files.editor.read_only')}
                                </div>
                            )}
                            {!ideOpenBlocked && (
                                <Button
                                    variant='ghost'
                                    size='sm'
                                    onClick={() => {
                                        const idePath = `/server/${uuidShort}/files/ide?file=${encodeURIComponent(
                                            fileName,
                                        )}&directory=${encodeURIComponent(directory || '/')}`;
                                        window.open(idePath, '_blank', 'noopener');
                                    }}
                                >
                                    <Boxes className='mr-2 size-6 h-4 w-4 rounded-full' />
                                    {t('files.editor.open_in_ide')}
                                </Button>
                            )}
                            <Button
                                variant='ghost'
                                size='sm'
                                onClick={() => {
                                    // Cancel discards this file's edits and closes its tab.
                                    if (
                                        content !== originalContent &&
                                        !window.confirm(t('files.editor.unsaved_prompt'))
                                    ) {
                                        return;
                                    }
                                    discardedRef.current = true;
                                    editorTabs.close(uuidShort, fullPath);
                                    const dir = directory || '/';
                                    const fallback =
                                        dir === '/'
                                            ? `/server/${uuidShort}/files`
                                            : `/server/${uuidShort}/files?path=${encodeURIComponent(dir)}`;
                                    safeBack(router, fallback);
                                }}
                                className='text-muted-foreground hover:text-foreground'
                            >
                                {t('files.editor.cancel')}
                            </Button>
                            {aiHelperAvailable && canReadContent && (
                                <Button
                                    size='sm'
                                    variant='outline'
                                    className='gap-2'
                                    disabled={loading || !content}
                                    onClick={() => {
                                        setAiRequest({
                                            file_path: fullPath || fileName,
                                            file_content: content,
                                            question:
                                                'Explain any issues in this file and suggest a safe fix as a full file body if needed.',
                                        });
                                        setAiOpen(true);
                                    }}
                                    title={t('servers.aiHelper.askAi')}
                                >
                                    <Sparkles className='h-4 w-4' />
                                    <span className='hidden sm:inline'>{t('servers.aiHelper.askAi')}</span>
                                </Button>
                            )}
                            <Button
                                className='bg-primary hover:bg-primary/90 text-primary-foreground transition-all active:scale-95'
                                size='sm'
                                onClick={() => handleSave()}
                                disabled={saving || (collabActive ? !collab.dirty : content === originalContent)}
                            >
                                {saving ? (
                                    <>
                                        <Loader2 className='mr-2 h-4 w-4 animate-spin' />
                                        {t('files.editor.encrypting')}
                                    </>
                                ) : (
                                    <>
                                        <Save className='mr-2 h-4 w-4' />
                                        {t('files.editor.save_changes')}
                                        <kbd className='ml-2 hidden rounded border border-current/25 px-1 font-mono text-[10px] leading-4 opacity-75 sm:inline'>
                                            {getSaveShortcutLabel()}
                                        </kbd>
                                    </>
                                )}
                            </Button>
                        </div>
                    </div>
                    {collabEnabled && collabSupported && (
                        <CollabPresenceBar
                            status={collab.status}
                            participants={collab.participants}
                            dirty={collab.dirty}
                            conflict={collab.conflict !== null}
                            canEdit={canEdit}
                            onForceSave={() => collab.save(true)}
                            onReload={() => collab.reload()}
                        />
                    )}
                    <div className='relative h-full min-h-[50vh] w-full flex-1 sm:min-h-0'>
                        <div className='absolute inset-0'>
                            {collabActive && collab.session ? (
                                <CollaborativeFileEditor
                                    key={collab.session.generation}
                                    session={collab.session}
                                    fileName={fileName}
                                    canEdit={canEdit}
                                    theme={theme}
                                    onTextChange={setContent}
                                />
                            ) : (
                                <FileTextEditor
                                    engine={engine}
                                    fileName={fileName}
                                    path={fullPath}
                                    content={content}
                                    canEdit={canEdit}
                                    theme={theme}
                                    onChange={setContent}
                                    onMonacoMount={handleEditorMount}
                                />
                            )}
                        </div>
                    </div>
                </div>
            )}
            <WidgetRenderer widgets={getWidgets('server-file-editor', 'bottom-of-page')} />
            {historySupported && (
                <FileHistorySheet
                    open={historyOpen}
                    onOpenChange={setHistoryOpen}
                    uuidShort={uuidShort}
                    path={fullPath}
                    currentContent={content}
                    canRestore={canEdit}
                    theme={theme}
                    onRestored={(restored) => {
                        if (collabActive) {
                            collab.reload();
                        } else {
                            setContent(restored);
                            setOriginalContent(restored);
                        }
                    }}
                />
            )}
            <AiHelperDialog
                uuidShort={uuidShort}
                open={aiOpen}
                onOpenChange={setAiOpen}
                request={aiRequest}
                canApply={canEdit}
                onApplySuggestion={(next) => {
                    setContent(next);
                }}
            />
        </div>
    );
}
