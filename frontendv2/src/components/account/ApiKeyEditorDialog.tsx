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
import { KeyRound, Layers, Loader2 } from 'lucide-react';
import { useTranslation } from '@/contexts/TranslationContext';
import { Dialog, DialogHeader, DialogTitle, DialogDescription, DialogFooter } from '@/components/ui/dialog';
import { Button } from '@/components/featherui/Button';
import { Input } from '@/components/featherui/Input';
import { Textarea } from '@/components/featherui/Textarea';
import { Checkbox } from '@/components/ui/checkbox';
import { Label } from '@/components/ui/label';
import { cn } from '@/lib/utils';
import { ApiKeyPermissionPicker } from '@/components/account/ApiKeyPermissionPicker';
import {
    EXPIRY_PRESET_LABELS,
    expiryPresetToIso,
    invalidIpEntries,
    parseServerUtc,
    toDateInputValue,
    type ApiClient,
    type ApiKeyMode,
    type ExpiryPreset,
    type GrantablePermissions,
} from '@/lib/api-keys';

export interface ApiKeyEditorPayload {
    name: string;
    description: string | null;
    allowed_ips: string | null;
    notify_foreign_ip: boolean;
    panel_permissions?: string[] | null;
    expires_at?: string | null;
}

interface ApiKeyEditorDialogProps {
    open: boolean;
    mode: 'create' | 'edit';
    initial: ApiClient | null;
    grantable: GrantablePermissions | null;
    loadingGrantable: boolean;
    onClose: () => void;
    onSubmit: (payload: ApiKeyEditorPayload) => Promise<void>;
}

const EXPIRY_PRESETS: ExpiryPreset[] = ['never', '30d', '90d', '1y', 'custom'];

export function ApiKeyEditorDialog({
    open,
    mode,
    initial,
    grantable,
    loadingGrantable,
    onClose,
    onSubmit,
}: ApiKeyEditorDialogProps) {
    const { t } = useTranslation();
    const [name, setName] = useState('');
    const [description, setDescription] = useState('');
    const [keyMode, setKeyMode] = useState<ApiKeyMode>('full');
    const [selected, setSelected] = useState<string[]>([]);
    const [expiryPreset, setExpiryPreset] = useState<ExpiryPreset>('never');
    const [customDate, setCustomDate] = useState('');
    const [expiryDirty, setExpiryDirty] = useState(false);
    const [allowedIps, setAllowedIps] = useState('');
    const [notify, setNotify] = useState(false);
    const [submitting, setSubmitting] = useState(false);
    const [touched, setTouched] = useState(false);

    useEffect(() => {
        if (!open) return;
        setName(initial?.name ?? '');
        setDescription(initial?.description ?? '');
        const scoped = Array.isArray(initial?.panel_permissions);
        setKeyMode(scoped ? 'scoped' : 'full');
        setSelected(scoped ? (initial?.panel_permissions ?? []) : []);
        const expires = parseServerUtc(initial?.expires_at);
        setExpiryPreset(expires ? 'custom' : 'never');
        setCustomDate(expires ? toDateInputValue(expires) : '');
        setExpiryDirty(false);
        setAllowedIps(initial?.allowed_ips ?? '');
        setNotify(initial?.notify_foreign_ip === 'true');
        setSubmitting(false);
        setTouched(false);
    }, [open, initial]);

    const invalidIps = useMemo(() => invalidIpEntries(allowedIps), [allowedIps]);
    const [minDate] = useState(() => toDateInputValue(new Date(Date.now() + 86400000)));

    const nameError = name.trim() === '' || name.length > 191;
    const permissionsError = keyMode === 'scoped' && selected.length === 0;
    const expiryError = expiryPreset === 'custom' && (customDate === '' || customDate < minDate) && expiryDirty;
    const hasErrors = nameError || permissionsError || invalidIps.length > 0 || expiryError;

    const submit = async () => {
        setTouched(true);
        if (hasErrors) return;
        const ips = allowedIps.trim();
        const payload: ApiKeyEditorPayload = {
            name: name.trim(),
            description: description.trim() === '' ? null : description.trim(),
            allowed_ips: ips === '' ? null : ips,
            notify_foreign_ip: notify && ips !== '',
        };
        if (mode === 'create') {
            if (keyMode === 'scoped') payload.panel_permissions = selected;
            const iso = expiryPresetToIso(expiryPreset, customDate);
            if (iso) payload.expires_at = iso;
        } else {
            payload.panel_permissions = keyMode === 'scoped' ? selected : null;
            if (expiryDirty) payload.expires_at = expiryPresetToIso(expiryPreset, customDate);
        }
        setSubmitting(true);
        try {
            await onSubmit(payload);
        } finally {
            setSubmitting(false);
        }
    };

    const modeCard = (value: ApiKeyMode, title: string, body: string, Icon: typeof KeyRound) => (
        <button
            type='button'
            onClick={() => setKeyMode(value)}
            aria-pressed={keyMode === value}
            data-testid={'api-key-mode-' + value}
            className={cn(
                'flex flex-1 items-start gap-3 rounded-lg border p-3 text-left transition-colors',
                keyMode === value ? 'border-primary bg-primary/5' : 'border-border/70 hover:bg-muted/40',
            )}
        >
            <Icon
                className={cn('mt-0.5 h-4 w-4 shrink-0', keyMode === value ? 'text-primary' : 'text-muted-foreground')}
            />
            <span className='min-w-0'>
                <span className='text-foreground block text-sm font-semibold'>{title}</span>
                <span className='text-muted-foreground mt-0.5 block text-xs'>{body}</span>
            </span>
        </button>
    );

    return (
        <Dialog open={open} onClose={onClose} className='max-w-3xl'>
            <DialogHeader>
                <DialogTitle>
                    {mode === 'edit' ? t('account.apiKeys.editKey') : t('account.apiKeys.addKey')}
                </DialogTitle>
                <DialogDescription>{t('account.apiKeys.v2.dialogDescription')}</DialogDescription>
            </DialogHeader>

            <div className='custom-scrollbar max-h-[65vh] space-y-5 overflow-y-auto pr-1'>
                <div className='grid gap-4 sm:grid-cols-2'>
                    <div>
                        <Label htmlFor='api-key-name' className='text-foreground'>
                            {t('account.apiKeys.clientName')}
                        </Label>
                        <Input
                            id='api-key-name'
                            value={name}
                            onChange={(e) => setName(e.target.value)}
                            placeholder={t('account.apiKeys.clientNamePlaceholder')}
                            className='mt-2'
                            maxLength={191}
                        />
                        {touched && nameError && (
                            <p className='text-destructive mt-1 text-xs'>{t('account.apiKeys.v2.nameRequired')}</p>
                        )}
                    </div>
                    <div>
                        <Label htmlFor='api-key-description' className='text-foreground'>
                            {t('account.apiKeys.v2.descriptionLabel')}
                        </Label>
                        <Input
                            id='api-key-description'
                            value={description}
                            onChange={(e) => setDescription(e.target.value)}
                            placeholder={t('account.apiKeys.v2.descriptionPlaceholder')}
                            className='mt-2'
                            maxLength={1000}
                        />
                    </div>
                </div>

                <div className='space-y-2'>
                    <Label className='text-foreground'>{t('account.apiKeys.v2.accessLabel')}</Label>
                    <div className='flex flex-col gap-2 sm:flex-row'>
                        {modeCard(
                            'full',
                            t('account.apiKeys.v2.modeFull'),
                            t('account.apiKeys.v2.modeFullHelp'),
                            KeyRound,
                        )}
                        {modeCard(
                            'scoped',
                            t('account.apiKeys.v2.modeScoped'),
                            t('account.apiKeys.v2.modeScopedHelp'),
                            Layers,
                        )}
                    </div>
                    {keyMode === 'scoped' && (
                        <div className='pt-2'>
                            {loadingGrantable || !grantable ? (
                                <div className='text-muted-foreground flex items-center gap-2 py-6 text-sm'>
                                    <Loader2 className='h-4 w-4 animate-spin' />
                                    {t('account.apiKeys.v2.loadingPermissions')}
                                </div>
                            ) : (
                                <ApiKeyPermissionPicker
                                    categories={grantable.categories}
                                    selected={selected}
                                    onChange={setSelected}
                                    readOnlyPreset={grantable.read_only_preset}
                                />
                            )}
                            {touched && permissionsError && (
                                <p className='text-destructive mt-2 text-xs'>
                                    {t('account.apiKeys.v2.permissionsRequired')}
                                </p>
                            )}
                        </div>
                    )}
                </div>

                <div className='space-y-2'>
                    <Label className='text-foreground'>{t('account.apiKeys.v2.expiryLabel')}</Label>
                    <div className='flex flex-wrap gap-2'>
                        {EXPIRY_PRESETS.map((preset) => (
                            <Button
                                key={preset}
                                type='button'
                                size='sm'
                                variant={expiryPreset === preset ? 'selected' : 'outline'}
                                data-testid={'api-key-expiry-' + preset}
                                onClick={() => {
                                    setExpiryPreset(preset);
                                    setExpiryDirty(true);
                                    if (preset === 'custom' && customDate === '') setCustomDate(minDate);
                                }}
                            >
                                {t(EXPIRY_PRESET_LABELS[preset])}
                            </Button>
                        ))}
                    </div>
                    {expiryPreset === 'custom' && (
                        <Input
                            type='date'
                            value={customDate}
                            min={minDate}
                            onChange={(e) => {
                                setCustomDate(e.target.value);
                                setExpiryDirty(true);
                            }}
                            className='max-w-xs'
                            aria-label={t('account.apiKeys.v2.expiryLabel')}
                            data-testid='api-key-expiry-date'
                        />
                    )}
                    {expiryError && <p className='text-destructive text-xs'>{t('account.apiKeys.v2.expiryInvalid')}</p>}
                    <p className='text-muted-foreground text-xs'>{t('account.apiKeys.v2.expiryHelp')}</p>
                </div>

                <div>
                    <Label htmlFor='api-key-allowed-ips' className='text-foreground'>
                        {t('account.apiKeys.allowedIpsLabel')}
                    </Label>
                    <p className='text-muted-foreground mt-1 mb-2 text-xs'>{t('account.apiKeys.allowedIpsHelp')}</p>
                    <Textarea
                        id='api-key-allowed-ips'
                        value={allowedIps}
                        onChange={(e) => {
                            setAllowedIps(e.target.value);
                            if (e.target.value.trim() === '') setNotify(false);
                        }}
                        placeholder={t('account.apiKeys.allowedIpsPlaceholder')}
                        rows={3}
                        className='min-h-20 font-mono text-sm font-normal'
                    />
                    {invalidIps.length > 0 && (
                        <p className='text-destructive mt-1 text-xs'>
                            {t('account.apiKeys.v2.invalidIps', { entries: invalidIps.slice(0, 5).join(', ') })}
                        </p>
                    )}
                    <div className='mt-3 flex items-start gap-3'>
                        <Checkbox
                            checked={notify}
                            disabled={allowedIps.trim() === ''}
                            onCheckedChange={(checked) => setNotify(checked === true)}
                            aria-label={t('account.apiKeys.notifyForeignIp')}
                        />
                        <div className='min-w-0 flex-1'>
                            <p className='text-foreground text-sm font-medium'>
                                {t('account.apiKeys.notifyForeignIp')}
                            </p>
                            <p className='text-muted-foreground mt-1 text-xs'>
                                {t('account.apiKeys.notifyForeignIpHelp')}
                            </p>
                        </div>
                    </div>
                </div>
            </div>

            <DialogFooter>
                <Button
                    onClick={submit}
                    className='flex-1'
                    disabled={submitting}
                    data-fp-save-shortcut
                    data-testid='api-key-submit'
                >
                    {submitting && <Loader2 className='mr-2 h-4 w-4 animate-spin' />}
                    {mode === 'edit' ? t('account.apiKeys.updateKey') : t('account.apiKeys.addKey')}
                </Button>
                <Button onClick={onClose} variant='outline' className='flex-1'>
                    {t('common.cancel')}
                </Button>
            </DialogFooter>
        </Dialog>
    );
}
