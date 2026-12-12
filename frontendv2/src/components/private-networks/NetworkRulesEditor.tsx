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

import { Plus, Trash2 } from 'lucide-react';
import { Button } from '@/components/featherui/Button';
import { Input } from '@/components/featherui/Input';
import { Label } from '@/components/ui/label';
import { Select } from '@/components/ui/select-native';
import { useTranslation } from '@/contexts/TranslationContext';
import type { NetworkPolicy, NetworkRule, RuleProtocol } from './types';

const PROTOCOLS: RuleProtocol[] = ['any', 'tcp', 'udp'];

/**
 * Policy and rules of a private network. "allow" lets every member reach every other
 * member and the rules block traffic; "deny" blocks everything and the rules open it.
 */
export function NetworkRulesEditor({
    policy,
    rules,
    onPolicyChange,
    onRulesChange,
}: {
    policy: NetworkPolicy;
    rules: NetworkRule[];
    onPolicyChange: (policy: NetworkPolicy) => void;
    onRulesChange: (rules: NetworkRule[]) => void;
}) {
    const { t } = useTranslation();
    const update = (index: number, patch: Partial<NetworkRule>) =>
        onRulesChange(rules.map((r, i) => (i === index ? { ...r, ...patch } : r)));

    return (
        <div className='space-y-3'>
            <Select
                label={t('privateNetworks.policy.label')}
                description={
                    policy === 'allow' ? t('privateNetworks.policy.allowHelp') : t('privateNetworks.policy.denyHelp')
                }
                value={policy}
                onChange={(e) => onPolicyChange(e.target.value as NetworkPolicy)}
            >
                <option value='allow'>{t('privateNetworks.policy.allow')}</option>
                <option value='deny'>{t('privateNetworks.policy.deny')}</option>
            </Select>
            <div className='space-y-2'>
                <Label>{t('privateNetworks.rules.title')}</Label>
                <p className='text-muted-foreground text-xs'>{t('privateNetworks.rules.help')}</p>
                {rules.map((rule, i) => (
                    <div key={i} className='grid grid-cols-[1fr_1fr_5.5rem_6rem_auto] items-center gap-2'>
                        <Input
                            value={rule.from}
                            className='font-mono text-xs'
                            placeholder={t('privateNetworks.rules.from')}
                            aria-label={t('privateNetworks.rules.from')}
                            onChange={(e) => update(i, { from: e.target.value.toLowerCase() })}
                        />
                        <Input
                            value={rule.to}
                            className='font-mono text-xs'
                            placeholder={t('privateNetworks.rules.to')}
                            aria-label={t('privateNetworks.rules.to')}
                            onChange={(e) => update(i, { to: e.target.value.toLowerCase() })}
                        />
                        <select
                            className='border-input bg-background h-9 rounded-md border px-2 text-xs'
                            value={rule.protocol}
                            aria-label={t('privateNetworks.rules.protocol')}
                            onChange={(e) => update(i, { protocol: e.target.value as RuleProtocol })}
                        >
                            {PROTOCOLS.map((p) => (
                                <option key={p} value={p}>
                                    {t(`privateNetworks.rules.protocols.${p}`)}
                                </option>
                            ))}
                        </select>
                        <Input
                            value={rule.ports}
                            className='font-mono text-xs'
                            placeholder={t('privateNetworks.rules.ports')}
                            aria-label={t('privateNetworks.rules.ports')}
                            onChange={(e) => update(i, { ports: e.target.value })}
                        />
                        <Button
                            size='sm'
                            variant='ghost'
                            className='text-destructive'
                            onClick={() => onRulesChange(rules.filter((_, j) => j !== i))}
                            title={t('privateNetworks.rules.remove')}
                            aria-label={t('privateNetworks.rules.remove')}
                        >
                            <Trash2 className='h-4 w-4' />
                        </Button>
                    </div>
                ))}
                <Button
                    size='sm'
                    variant='outline'
                    onClick={() => onRulesChange([...rules, { from: '*', to: '*', protocol: 'tcp', ports: '' }])}
                >
                    <Plus className='mr-2 h-4 w-4' />
                    {t('privateNetworks.rules.add')}
                </Button>
            </div>
        </div>
    );
}
