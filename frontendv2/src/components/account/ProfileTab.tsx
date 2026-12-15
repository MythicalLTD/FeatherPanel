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

import { useState, useEffect, useRef } from 'react';
import { useTranslation } from '@/contexts/TranslationContext';
import { useSession } from '@/contexts/SessionContext';
import { useSettings } from '@/contexts/SettingsContext';
import { Description, Field, Fieldset, Label } from '@headlessui/react';
import { Button } from '@/components/featherui/Button';
import { UnsavedChangesBar } from '@/components/featherui/UnsavedChangesBar';
import { Input } from '@/components/featherui/Input';
import { Textarea } from '@/components/featherui/Textarea';
import axios from 'axios';
import { toast } from 'sonner';
import { Captcha } from '@/components/Captcha';
import { isEnabled, isEnabledUnlessExplicitlyFalse } from '@/lib/utils';
import { getApiErrorMessage, getApiErrorMessageFromPayload } from '@/lib/api-errors';
import { FallbackImg } from '@/components/ui/fallback-img';
import { AnalyticsConsentToggle } from '@/components/account/AnalyticsConsentToggle';

interface FormData {
    username: string;
    email: string;
    first_name: string;
    last_name: string;
    password: string;
    avatar: string;
    ticket_signature: string;
}

export default function ProfileTab() {
    const { t } = useTranslation();
    const { user, fetchSession } = useSession();
    const { settings } = useSettings();

    const [formData, setFormData] = useState<FormData>({
        username: '',
        email: '',
        first_name: '',
        last_name: '',
        password: '',
        avatar: '',
        ticket_signature: '',
    });

    const [isSubmitting, setIsSubmitting] = useState(false);
    const [loading, setLoading] = useState(true);
    const [avatarFile, setAvatarFile] = useState<File | null>(null);
    const [isUploadingAvatar, setIsUploadingAvatar] = useState(false);
    const [turnstileToken, setTurnstileToken] = useState('');
    const [turnstileKey, setTurnstileKey] = useState(0);

    const allowAvatarChange = isEnabledUnlessExplicitlyFalse(settings?.user_allow_avatar_change);
    const allowUsernameChange = isEnabledUnlessExplicitlyFalse(settings?.user_allow_username_change);
    const allowEmailChange = isEnabledUnlessExplicitlyFalse(settings?.user_allow_email_change);
    const allowFirstNameChange = isEnabledUnlessExplicitlyFalse(settings?.user_allow_first_name_change);
    const allowLastNameChange = isEnabledUnlessExplicitlyFalse(settings?.user_allow_last_name_change);

    useEffect(() => {
        if (user) {
            setFormData({
                username: user.username || '',
                email: user.email || '',
                first_name: user.first_name || '',
                last_name: user.last_name || '',
                password: '',
                avatar: user.avatar || '',
                ticket_signature: user.ticket_signature || '',
            });
            setLoading(false);
        }
    }, [user]);

    const formRef = useRef<HTMLFormElement>(null);
    const avatarInputRef = useRef<HTMLInputElement>(null);
    const unsaved =
        Boolean(user) &&
        !loading &&
        (Boolean(avatarFile) ||
            formData.password !== '' ||
            formData.username !== (user?.username || '') ||
            formData.email !== (user?.email || '') ||
            formData.first_name !== (user?.first_name || '') ||
            formData.last_name !== (user?.last_name || '') ||
            formData.ticket_signature !== (user?.ticket_signature || ''));

    const resetForm = () => {
        if (user) {
            setFormData({
                username: user.username || '',
                email: user.email || '',
                first_name: user.first_name || '',
                last_name: user.last_name || '',
                password: '',
                avatar: user.avatar || '',
                ticket_signature: user.ticket_signature || '',
            });
        }
        setAvatarFile(null);
        resetTurnstile();
    };

    const resetTurnstile = () => {
        if (isEnabled(settings?.turnstile_enabled)) {
            setTurnstileToken('');
            setTurnstileKey((prev) => prev + 1);
        }
    };

    const handleAvatarChange = (e: React.ChangeEvent<HTMLInputElement>) => {
        const file = e.target.files?.[0];
        if (file) {
            setAvatarFile(file);
            const reader = new FileReader();
            reader.onloadend = () => {
                setFormData((prev) => ({ ...prev, avatar: reader.result as string }));
            };
            reader.readAsDataURL(file);
        }
    };

    const handleSubmit = async (e: React.FormEvent) => {
        e.preventDefault();

        try {
            if (isEnabled(settings?.turnstile_enabled) && !turnstileToken) {
                toast.error(t('validation.captcha_required'));
                return;
            }

            setIsSubmitting(true);

            const submitData: Record<string, string> = {};

            if (allowUsernameChange && formData.username !== (user?.username || '')) {
                submitData.username = formData.username;
            }

            if (allowFirstNameChange && formData.first_name !== (user?.first_name || '')) {
                submitData.first_name = formData.first_name;
            }

            if (allowLastNameChange && formData.last_name !== (user?.last_name || '')) {
                submitData.last_name = formData.last_name;
            }

            if (allowEmailChange && formData.email !== (user?.email || '')) {
                submitData.email = formData.email;
            }

            if (allowAvatarChange && avatarFile) {
                setIsUploadingAvatar(true);
                try {
                    const formDataUpload = new FormData();
                    formDataUpload.append('avatar', avatarFile);

                    const uploadResponse = await axios.post('/api/user/avatar', formDataUpload, {
                        headers: { 'Content-Type': 'multipart/form-data' },
                    });

                    if (uploadResponse.data.success) {
                        submitData.avatar = uploadResponse.data.data.avatar_url;
                    } else {
                        toast.error(
                            getApiErrorMessageFromPayload(uploadResponse.data, t, 'account.avatarUploadFailed'),
                        );
                        resetTurnstile();
                        return;
                    }
                } finally {
                    setIsUploadingAvatar(false);
                }
            }

            if (formData.password && formData.password.trim() !== '') {
                submitData.password = formData.password;
            }

            if (formData.ticket_signature !== (user?.ticket_signature || '')) {
                submitData.ticket_signature = formData.ticket_signature;
            }

            if (isEnabled(settings?.turnstile_enabled)) {
                submitData.turnstile_token = turnstileToken;
            }

            const changedKeys = Object.keys(submitData).filter((key) => key !== 'turnstile_token');
            if (changedKeys.length === 0) {
                toast.info(t('account.noChanges'));
                resetTurnstile();
                return;
            }

            const response = await axios.patch('/api/user/session', submitData);

            if (response.data.success) {
                await fetchSession(true);
                toast.success(t('account.profileUpdated'));
                setFormData((prev) => ({ ...prev, password: '' }));
                setAvatarFile(null);
            } else {
                toast.error(getApiErrorMessageFromPayload(response.data, t, 'account.updateFailed'));
                resetTurnstile();
            }
        } catch (error) {
            console.error('Error updating profile:', error);
            toast.error(getApiErrorMessage(error, t, 'account.unexpectedError'));
            resetTurnstile();
        } finally {
            setIsSubmitting(false);
        }
    };

    if (loading) {
        return (
            <div className='flex items-center justify-center py-12'>
                <div className='flex items-center gap-3'>
                    <div className='border-primary h-6 w-6 animate-spin rounded-full border-2 border-t-transparent'></div>
                    <span className='text-muted-foreground'>{t('account.loadingProfile')}</span>
                </div>
            </div>
        );
    }

    return (
        <div className='space-y-6'>
            <div className='border-border border-b pb-4'>
                <h3 className='text-foreground text-base font-semibold'>{t('account.editProfile')}</h3>
                <p className='text-muted-foreground mt-1 text-sm'>{t('account.editProfileDescription')}</p>
            </div>

            <form ref={formRef} onSubmit={handleSubmit} className='space-y-6' data-fp-save-shortcut>
                <Fieldset className='space-y-6'>
                    <div className='grid grid-cols-1 gap-6 md:grid-cols-2'>
                        {allowUsernameChange && (
                            <Field>
                                <Label className='text-foreground text-sm font-medium'>{t('account.username')}</Label>
                                <Input
                                    value={formData.username}
                                    onChange={(e) => setFormData((prev) => ({ ...prev, username: e.target.value }))}
                                    disabled={isSubmitting}
                                    placeholder={t('account.usernamePlaceholder')}
                                    className='mt-2'
                                />
                            </Field>
                        )}

                        {allowEmailChange && (
                            <Field>
                                <Label className='text-foreground text-sm font-medium'>{t('account.email')}</Label>
                                <Input
                                    type='email'
                                    data-fp-sensitive=''
                                    value={formData.email}
                                    onChange={(e) => setFormData((prev) => ({ ...prev, email: e.target.value }))}
                                    disabled={isSubmitting}
                                    placeholder={t('account.emailPlaceholder')}
                                    className='mt-2'
                                />
                            </Field>
                        )}

                        {allowFirstNameChange && (
                            <Field>
                                <Label className='text-foreground text-sm font-medium'>{t('account.firstName')}</Label>
                                <Input
                                    value={formData.first_name}
                                    onChange={(e) => setFormData((prev) => ({ ...prev, first_name: e.target.value }))}
                                    disabled={isSubmitting}
                                    placeholder={t('account.firstNamePlaceholder')}
                                    className='mt-2'
                                />
                            </Field>
                        )}

                        {allowLastNameChange && (
                            <Field>
                                <Label className='text-foreground text-sm font-medium'>{t('account.lastName')}</Label>
                                <Input
                                    value={formData.last_name}
                                    onChange={(e) => setFormData((prev) => ({ ...prev, last_name: e.target.value }))}
                                    disabled={isSubmitting}
                                    placeholder={t('account.lastNamePlaceholder')}
                                    className='mt-2'
                                />
                            </Field>
                        )}

                        {allowAvatarChange && (
                            <Field>
                                <Label className='text-foreground text-sm font-medium'>{t('account.avatar')}</Label>
                                <div className='mt-2 flex items-center gap-3'>
                                    <FallbackImg
                                        src={formData.avatar}
                                        alt={t('ui.components.account.profileTab.avatarPreview')}
                                        width={40}
                                        height={40}
                                        className='border-border h-10 w-10 shrink-0 rounded-full border object-cover'
                                        fallback={
                                            <span className='bg-muted border-border h-10 w-10 shrink-0 rounded-full border' />
                                        }
                                    />
                                    <Button
                                        type='button'
                                        variant='outline'
                                        size='sm'
                                        onClick={() => avatarInputRef.current?.click()}
                                        disabled={isSubmitting || isUploadingAvatar}
                                    >
                                        {t('account.avatarUpload')}
                                    </Button>
                                    <input
                                        ref={avatarInputRef}
                                        type='file'
                                        accept='image/*'
                                        onChange={handleAvatarChange}
                                        disabled={isSubmitting || isUploadingAvatar}
                                        className='sr-only'
                                        tabIndex={-1}
                                        aria-label={t('account.avatar')}
                                    />
                                </div>
                            </Field>
                        )}

                        <Field>
                            <Label className='text-foreground text-sm font-medium'>{t('account.newPassword')}</Label>
                            <Input
                                type='password'
                                value={formData.password}
                                onChange={(e) => setFormData((prev) => ({ ...prev, password: e.target.value }))}
                                disabled={isSubmitting}
                                placeholder={t('account.passwordPlaceholder')}
                                className='mt-2'
                            />
                            <Description className='text-muted-foreground mt-1 text-xs'>
                                {t('account.passwordHint')}
                            </Description>
                        </Field>
                    </div>

                    <Field>
                        <Label className='text-foreground text-sm font-medium'>{t('account.ticketSignature')}</Label>
                        <Textarea
                            value={formData.ticket_signature}
                            onChange={(e: React.ChangeEvent<HTMLTextAreaElement>) =>
                                setFormData((prev) => ({ ...prev, ticket_signature: e.target.value }))
                            }
                            disabled={isSubmitting}
                            placeholder={t('account.ticketSignaturePlaceholder')}
                            rows={4}
                            className='mt-2 font-mono'
                        />
                        <Description className='text-muted-foreground mt-1 text-xs'>
                            {t('account.ticketSignatureHint')}
                        </Description>
                    </Field>

                    <div className='fp-surface-inset space-y-3 rounded-lg border p-4'>
                        <div>
                            <Label className='text-foreground text-sm font-medium'>{t('account.analytics')}</Label>
                            <p className='text-muted-foreground mt-0.5 text-xs'>{t('account.analyticsDescription')}</p>
                        </div>
                        <AnalyticsConsentToggle />
                    </div>
                </Fieldset>

                <div className='border-border space-y-4 border-t pt-4'>
                    <Captcha
                        refreshKey={turnstileKey}
                        onVerify={(token) => setTurnstileToken(token)}
                        onExpire={() => setTurnstileToken('')}
                        onError={() => setTurnstileToken('')}
                    />

                    <div className='flex gap-3'>
                        <Button type='submit' disabled={isSubmitting || isUploadingAvatar} className='min-w-[120px]'>
                            {isSubmitting ? t('account.saving') : t('account.saveChanges')}
                        </Button>

                        <Button type='button' variant='outline' disabled={isSubmitting} onClick={resetForm}>
                            {t('account.reset')}
                        </Button>
                    </div>
                </div>
            </form>

            <UnsavedChangesBar
                dirty={unsaved}
                onSave={() => formRef.current?.requestSubmit()}
                onDiscard={resetForm}
                saving={isSubmitting || isUploadingAvatar}
            />
        </div>
    );
}
