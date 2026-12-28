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

import { useEffect, useMemo, useState } from 'react';
import axios from 'axios';
import { LayoutTemplate, RotateCcw, Save } from 'lucide-react';
import { toast } from 'sonner';
import { useSettings } from '@/contexts/SettingsContext';
import { useTranslation } from '@/contexts/TranslationContext';
import { PageCard } from '@/components/featherui/PageCard';
import { Button } from '@/components/featherui/Button';
import { Input } from '@/components/featherui/Input';
import { Label } from '@/components/ui/label';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { Select } from '@/components/ui/select-native';
import { getApiErrorMessage } from '@/lib/api-errors';
import { isEnabled } from '@/lib/utils';
import { selectableWebPlates, type WebPlateOption } from '@/lib/webplate-switch';

interface WebSpaceRuntimeCardProps {
    uuidShort: string;
    /** Every WebPlate of the panel. */
    plates: WebPlateOption[];
    webplateId?: number;
    /** Own startup command, empty when the site uses the one of its WebPlate. */
    startup?: string | null;
    onSaved: () => void;
}

/** Switch the WebPlate of a WebSpace and set its startup command. */
export function WebSpaceRuntimeCard({ uuidShort, plates, webplateId, startup, onSaved }: WebSpaceRuntimeCardProps) {
    const { t } = useTranslation();
    const { settings } = useSettings();
    const canSwitch = isEnabled(settings?.web_allow_webplate_change ?? 'true');
    const canEditStartup = isEnabled(settings?.web_allow_startup_change);

    const savedPlateId = webplateId ? String(webplateId) : '';
    const savedStartup = startup ?? '';
    const [plateId, setPlateId] = useState(savedPlateId);
    const [command, setCommand] = useState(savedStartup);
    const [confirming, setConfirming] = useState(false);
    const [saving, setSaving] = useState(false);

    useEffect(() => {
        setPlateId(savedPlateId);
        setCommand(savedStartup);
    }, [savedPlateId, savedStartup]);

    const current = plates.find((plate) => String(plate.id) === savedPlateId);
    const selected = plates.find((plate) => String(plate.id) === plateId) ?? current;
    const options = useMemo(() => selectableWebPlates(plates, current, startup), [plates, current, startup]);

    if (!current || !selected) return null;

    const plateStartup = (selected.startup ?? '').trim();
    const plateChanged = plateId !== savedPlateId;
    const startupChanged = plateStartup !== '' && command.trim() !== (plateChanged ? '' : savedStartup);
    const changed = plateChanged || (canEditStartup && startupChanged);

    const save = async () => {
        setSaving(true);
        try {
            await axios.patch(`/api/user/webspaces/${uuidShort}`, {
                ...(plateChanged ? { webplate_id: Number(plateId) } : {}),
                ...(canEditStartup && startupChanged ? { startup: command.trim() } : {}),
            });
            toast.success(t('webSpaces.settings.runtime.saved'));
        } catch (error) {
            toast.error(getApiErrorMessage(error, t, 'webSpaces.settings.saveFailed'));
        } finally {
            setSaving(false);
            setConfirming(false);
            // The panel can have saved the change even when the node refused it.
            onSaved();
        }
    };

    return (
        <PageCard
            title={t('webSpaces.settings.runtime.title')}
            description={t('webSpaces.settings.runtime.description')}
            icon={LayoutTemplate}
        >
            <div className='space-y-4'>
                <div className='space-y-2'>
                    <Label htmlFor='webspace-template' className='text-sm font-medium'>
                        {t('webSpaces.settings.runtime.template')}
                    </Label>
                    <Select
                        id='webspace-template'
                        value={plateId}
                        disabled={!canSwitch || options.length < 2}
                        onChange={(e) => {
                            setPlateId(e.target.value);
                            // An own command belongs to the template it was written for.
                            setCommand(e.target.value === savedPlateId ? savedStartup : '');
                        }}
                    >
                        {options.map((plate) => (
                            <option key={plate.id} value={String(plate.id)}>
                                {plate.name}
                            </option>
                        ))}
                    </Select>
                    <p className='text-muted-foreground text-xs'>
                        {canSwitch
                            ? t('webSpaces.settings.runtime.templateHelp')
                            : t('webSpaces.settings.runtime.templateLocked')}
                    </p>
                </div>

                {plateStartup !== '' && (
                    <div className='space-y-2'>
                        <Label htmlFor='webspace-startup' className='text-sm font-medium'>
                            {t('webSpaces.settings.runtime.startup')}
                        </Label>
                        <div className='flex gap-2'>
                            <Input
                                id='webspace-startup'
                                value={canEditStartup ? command : command || plateStartup}
                                placeholder={plateStartup}
                                disabled={!canEditStartup}
                                maxLength={2048}
                                spellCheck={false}
                                autoComplete='off'
                                onChange={(e) => setCommand(e.target.value)}
                                className='bg-secondary/50 border-border/10 h-9 font-mono text-xs'
                            />
                            {canEditStartup && command !== '' && (
                                <Button variant='outline' size='sm' onClick={() => setCommand('')}>
                                    <RotateCcw className='mr-2 h-4 w-4' />
                                    {t('webSpaces.settings.runtime.useDefault')}
                                </Button>
                            )}
                        </div>
                        <p className='text-muted-foreground text-xs'>
                            {canEditStartup
                                ? t('webSpaces.settings.runtime.startupHelp', {
                                      port: String(selected.container_port || ''),
                                  })
                                : t('webSpaces.settings.runtime.startupLocked')}
                        </p>
                    </div>
                )}

                {(canSwitch || canEditStartup) && (
                    <Button size='sm' loading={saving} disabled={!changed} onClick={() => setConfirming(true)}>
                        <Save className='mr-2 h-4 w-4' />
                        {t('webSpaces.settings.runtime.save')}
                    </Button>
                )}
            </div>

            <ConfirmDialog
                open={confirming}
                onOpenChange={setConfirming}
                title={t('webSpaces.settings.runtime.confirmTitle')}
                description={t('webSpaces.settings.runtime.confirmBody')}
                confirmLabel={t('webSpaces.settings.runtime.save')}
                cancelLabel={t('common.cancel')}
                destructive={false}
                loading={saving}
                onConfirm={() => void save()}
            />
        </PageCard>
    );
}
