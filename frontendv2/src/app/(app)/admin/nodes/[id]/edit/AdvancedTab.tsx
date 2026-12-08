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

import { useTranslation } from '@/contexts/TranslationContext';
import { PageCard } from '@/components/featherui/PageCard';
import { Input } from '@/components/featherui/Input';
import { Select } from '@/components/ui/select-native';
import { Label } from '@/components/ui/label';
import { Shield } from 'lucide-react';
import { supportsDaemonFeature, type DaemonCapabilitiesMap } from '@/lib/daemonCapabilities';

import { type NodeForm } from './page';
import { AllocationFirewallCard } from './AllocationFirewallCard';

interface AdvancedTabProps {
    nodeId: string;
    form: NodeForm;
    setForm: React.Dispatch<React.SetStateAction<NodeForm>>;
    errors: Record<string, string>;
    capabilities?: Partial<DaemonCapabilitiesMap> | null;
}

export function AdvancedTab({ nodeId, form, setForm, errors, capabilities }: AdvancedTabProps) {
    const { t } = useTranslation();
    const showFastdl = supportsDaemonFeature(capabilities, 'fastdl', form.daemon_type);
    const showInstallExitCode = supportsDaemonFeature(capabilities, 'install_exit_code', form.daemon_type);
    const showCpuShares = supportsDaemonFeature(capabilities, 'cpu_shares', form.daemon_type);
    const showAllocationFirewall = supportsDaemonFeature(capabilities, 'allocation_firewall', form.daemon_type);

    return (
        <div className='space-y-6'>
            <PageCard title={t('admin.node.form.advanced')} icon={Shield}>
                <div className='grid grid-cols-1 gap-8 md:grid-cols-2'>
                    <div className='space-y-6'>
                        <div className='grid grid-cols-2 gap-4'>
                            <div className='space-y-2'>
                                <Label className='text-sm font-semibold'>{t('admin.node.form.daemon_port')}</Label>
                                <Input
                                    type='number'
                                    value={form.daemonListen}
                                    onChange={(e: React.ChangeEvent<HTMLInputElement>) =>
                                        setForm({ ...form, daemonListen: parseInt(e.target.value) || 0 })
                                    }
                                />
                            </div>
                            <div className='space-y-2'>
                                <Label className='text-sm font-semibold'>{t('admin.node.form.daemon_sftp_port')}</Label>
                                <Input
                                    type='number'
                                    value={form.daemonSFTP}
                                    onChange={(e: React.ChangeEvent<HTMLInputElement>) =>
                                        setForm({ ...form, daemonSFTP: parseInt(e.target.value) || 0 })
                                    }
                                />
                            </div>
                            {showFastdl ? (
                                <div className='space-y-2'>
                                    <Label className='text-sm font-semibold'>{t('admin.node.form.fastdl_port')}</Label>
                                    <Input
                                        type='number'
                                        value={form.fastdl_port}
                                        onChange={(e: React.ChangeEvent<HTMLInputElement>) =>
                                            setForm({ ...form, fastdl_port: parseInt(e.target.value) || 80 })
                                        }
                                    />
                                    <p className='text-muted-foreground text-xs'>
                                        {t('admin.node.form.fastdl_port_help')}
                                    </p>
                                </div>
                            ) : null}
                        </div>
                        <div className='grid grid-cols-1 gap-4 sm:grid-cols-2'>
                            <div className='space-y-2'>
                                <Label className='text-sm font-semibold'>{t('admin.node.form.ipv4')}</Label>
                                <Input
                                    placeholder='127.0.0.1'
                                    value={form.public_ip_v4}
                                    onChange={(e: React.ChangeEvent<HTMLInputElement>) =>
                                        setForm({ ...form, public_ip_v4: e.target.value })
                                    }
                                    error={!!errors.public_ip_v4}
                                />
                            </div>
                            <div className='space-y-2'>
                                <Label className='text-sm font-semibold'>{t('admin.node.form.ipv6')}</Label>
                                <Input
                                    placeholder='::1'
                                    value={form.public_ip_v6}
                                    onChange={(e: React.ChangeEvent<HTMLInputElement>) =>
                                        setForm({ ...form, public_ip_v6: e.target.value })
                                    }
                                    error={!!errors.public_ip_v6}
                                />
                            </div>
                        </div>
                    </div>
                    <div className='space-y-6'>
                        <div className='space-y-2'>
                            <Label className='text-sm font-semibold'>{t('admin.node.form.maintenance')}</Label>
                            <Select
                                value={form.maintenance_mode}
                                onChange={(e: React.ChangeEvent<HTMLSelectElement>) =>
                                    setForm({ ...form, maintenance_mode: e.target.value })
                                }
                            >
                                <option value='false'>{t('admin.node.form.maintenance_disabled')}</option>
                                <option value='true'>{t('admin.node.form.maintenance_enabled')}</option>
                            </Select>
                            <p className='text-muted-foreground/70 text-xs italic'>
                                {t('admin.node.form.maintenance_help')}
                            </p>
                        </div>
                        <div className='space-y-2'>
                            <Label className='text-sm font-semibold'>{t('admin.node.form.upload_size')}</Label>
                            <div className='relative'>
                                <Input
                                    type='number'
                                    value={form.upload_size}
                                    onChange={(e: React.ChangeEvent<HTMLInputElement>) =>
                                        setForm({ ...form, upload_size: parseInt(e.target.value) || 0 })
                                    }
                                />
                                <span className='text-muted-foreground/50 absolute top-1/2 right-3 -translate-y-1/2 text-xs font-bold'>
                                    {t('admin.node.form.memory_mib')}
                                </span>
                            </div>
                            <p className='text-muted-foreground/70 text-xs italic'>
                                {t('admin.node.form.upload_size_help')}
                            </p>
                        </div>
                        {showInstallExitCode ? (
                            <div className='space-y-2'>
                                <Label className='text-sm font-semibold'>
                                    {t('admin.node.form.check_install_exit_code')}
                                </Label>
                                <Select
                                    value={form.wings_check_install_exit_code}
                                    onChange={(e: React.ChangeEvent<HTMLSelectElement>) =>
                                        setForm({ ...form, wings_check_install_exit_code: e.target.value })
                                    }
                                >
                                    <option value='false'>{t('admin.node.form.maintenance_disabled')}</option>
                                    <option value='true'>{t('admin.node.form.maintenance_enabled')}</option>
                                </Select>
                                <p className='text-muted-foreground/70 text-xs italic'>
                                    {t('admin.node.form.check_install_exit_code_help')}
                                </p>
                            </div>
                        ) : null}
                        {showCpuShares ? (
                            <div className='space-y-2'>
                                <Label className='text-sm font-semibold'>{t('admin.node.form.cpu_shares')}</Label>
                                <Input
                                    type='number'
                                    min={0}
                                    value={form.wings_cpu_shares}
                                    onChange={(e: React.ChangeEvent<HTMLInputElement>) =>
                                        setForm({
                                            ...form,
                                            wings_cpu_shares: Math.max(0, parseInt(e.target.value) || 0),
                                        })
                                    }
                                />
                                <p className='text-muted-foreground/70 text-xs italic'>
                                    {t('admin.node.form.cpu_shares_help')}
                                </p>
                            </div>
                        ) : null}
                    </div>
                </div>
            </PageCard>
            {showAllocationFirewall ? <AllocationFirewallCard nodeId={nodeId} form={form} setForm={setForm} /> : null}
        </div>
    );
}
