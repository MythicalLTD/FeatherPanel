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
import { Loader2, RefreshCw } from 'lucide-react';
import { useTranslation } from '@/contexts/TranslationContext';
import { Button } from '@/components/featherui/Button';
import { Label } from '@/components/ui/label';
import { getApiErrorMessage } from '@/lib/api-errors';

interface NodeInstance {
    id: string;
    engine: string;
    state?: string;
    exposure?: string;
    port?: number;
    server_database_id: number | null;
    server_name: string | null;
    database: string | null;
    orphaned: boolean;
}

interface NodeStatus {
    system: {
        version?: string;
        instances?: number;
        quota_mode?: string;
        ports?: { start: number; end: number; used: number; public_host?: string };
        private_network?: string;
    };
    instances: NodeInstance[];
    missing: { server_database_id: number; server_name: string | null; database: string }[];
}

/** Live view of a FeatherNest node: agent details and the instances it runs. */
export function FeatherNestNodeStatus({ hostId }: { hostId: number }) {
    const { t } = useTranslation();
    const [status, setStatus] = useState<NodeStatus | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [loading, setLoading] = useState(true);

    const load = useCallback(async () => {
        setLoading(true);
        try {
            const { data } = await axios.get(`/api/admin/databases/${hostId}/feathernest`);
            if (data?.success) {
                setStatus(data.data as NodeStatus);
                setError(null);
            }
        } catch (err) {
            setError(getApiErrorMessage(err, t, 'admin.node_databases.feathernest.status_failed'));
        } finally {
            setLoading(false);
        }
    }, [hostId, t]);

    useEffect(() => {
        void load();
    }, [load]);

    return (
        <div className='space-y-3'>
            <div className='flex items-center justify-between'>
                <Label className='text-muted-foreground text-xs uppercase'>
                    {t('admin.node_databases.feathernest.status_title')}
                </Label>
                <Button size='sm' variant='ghost' onClick={() => void load()} disabled={loading}>
                    {loading ? <Loader2 className='h-4 w-4 animate-spin' /> : <RefreshCw className='h-4 w-4' />}
                </Button>
            </div>

            {error && <p className='text-sm text-red-500'>{error}</p>}

            {status && (
                <>
                    <div className='grid grid-cols-2 gap-3 text-sm'>
                        <div>
                            <span className='text-muted-foreground text-xs'>
                                {t('admin.node_databases.feathernest.version')}
                            </span>
                            <div className='font-mono'>{status.system.version ?? '-'}</div>
                        </div>
                        <div>
                            <span className='text-muted-foreground text-xs'>
                                {t('admin.node_databases.feathernest.instances')}
                            </span>
                            <div className='font-mono'>{status.system.instances ?? status.instances.length}</div>
                        </div>
                        {status.system.ports && (
                            <div>
                                <span className='text-muted-foreground text-xs'>
                                    {t('admin.node_databases.feathernest.ports')}
                                </span>
                                <div className='font-mono'>
                                    {`${status.system.ports.used} / ${status.system.ports.end - status.system.ports.start + 1}`}
                                </div>
                            </div>
                        )}
                        <div>
                            <span className='text-muted-foreground text-xs'>
                                {t('admin.node_databases.feathernest.quota')}
                            </span>
                            <div className='font-mono'>{status.system.quota_mode ?? '-'}</div>
                        </div>
                    </div>

                    {status.instances.length === 0 ? (
                        <p className='text-muted-foreground text-sm'>
                            {t('admin.node_databases.feathernest.no_instances')}
                        </p>
                    ) : (
                        <div className='divide-border/40 divide-y rounded-xl border text-sm'>
                            {status.instances.map((instance) => (
                                <div key={instance.id} className='flex items-center justify-between gap-3 p-3'>
                                    <div className='min-w-0'>
                                        <div className='truncate font-medium'>{instance.database ?? instance.id}</div>
                                        <div className='text-muted-foreground truncate text-xs'>
                                            {instance.engine}
                                            {instance.server_name ? ` · ${instance.server_name}` : ''}
                                            {instance.port ? ` · ${instance.port}` : ''}
                                        </div>
                                    </div>
                                    <div className='shrink-0 text-right text-xs'>
                                        <div>{instance.state ?? '-'}</div>
                                        {instance.orphaned && (
                                            <div className='text-amber-500'>
                                                {t('admin.node_databases.feathernest.orphaned')}
                                            </div>
                                        )}
                                    </div>
                                </div>
                            ))}
                        </div>
                    )}

                    {status.missing.length > 0 && (
                        <div className='text-foreground rounded-xl border border-amber-500/20 bg-amber-500/[0.04] p-3 text-xs [&_svg]:text-amber-500'>
                            {t('admin.node_databases.feathernest.missing', {
                                list: status.missing.map((m) => m.database).join(', '),
                            })}
                        </div>
                    )}
                </>
            )}
        </div>
    );
}
