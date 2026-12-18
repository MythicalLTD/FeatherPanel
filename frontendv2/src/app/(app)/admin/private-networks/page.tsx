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

import { ArrowRightLeft, Network, ServerCog } from 'lucide-react';
import { useTranslation } from '@/contexts/TranslationContext';
import { PageHeader } from '@/components/featherui/PageHeader';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { NetworksTab } from '@/components/admin/private-networks/NetworksTab';
import { MeshNodesTab } from '@/components/admin/private-networks/MeshNodesTab';
import { ProxiesTab } from '@/components/admin/private-networks/ProxiesTab';

export default function AdminPrivateNetworksPage() {
    const { t } = useTranslation();

    return (
        <div className='space-y-6'>
            <PageHeader
                title={t('admin.privateNetworks.title')}
                description={t('admin.privateNetworks.description')}
                icon={Network}
            />
            <Tabs defaultValue='networks' className='space-y-4'>
                <TabsList>
                    <TabsTrigger value='networks'>
                        <Network className='mr-2 h-4 w-4' />
                        {t('admin.privateNetworks.tabs.networks')}
                    </TabsTrigger>
                    <TabsTrigger value='nodes'>
                        <ServerCog className='mr-2 h-4 w-4' />
                        {t('admin.privateNetworks.tabs.nodes')}
                    </TabsTrigger>
                    <TabsTrigger value='proxies'>
                        <ArrowRightLeft className='mr-2 h-4 w-4' />
                        {t('admin.privateNetworks.tabs.proxies')}
                    </TabsTrigger>
                </TabsList>
                <TabsContent value='networks'>
                    <NetworksTab />
                </TabsContent>
                <TabsContent value='nodes'>
                    <MeshNodesTab />
                </TabsContent>
                <TabsContent value='proxies'>
                    <ProxiesTab />
                </TabsContent>
            </Tabs>
        </div>
    );
}
