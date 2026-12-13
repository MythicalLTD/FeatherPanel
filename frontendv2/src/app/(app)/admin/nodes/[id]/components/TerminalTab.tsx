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

import React, { useCallback, useEffect, useRef, useState } from 'react';
import { Terminal } from '@xterm/xterm';
import { FitAddon } from '@xterm/addon-fit';
import { WebLinksAddon } from '@xterm/addon-web-links';
import '@xterm/xterm/css/xterm.css';
import { useTranslation } from '@/contexts/TranslationContext';
import { getApiErrorMessage, getApiErrorMessageFromPayload } from '@/lib/api-errors';
import { PageCard } from '@/components/featherui/PageCard';
import { Button } from '@/components/featherui/Button';
import { Input } from '@/components/featherui/Input';
import { Terminal as TerminalIcon, Zap, Trash2, AlertTriangle, Maximize2, Minimize2 } from 'lucide-react';
import { useElementFullscreen } from '@/hooks/useElementFullscreen';
import { NodeData, CommandExecutionResponse } from '../types';
import axios from 'axios';
import { toast } from 'sonner';
import { APP_MONO_FONT_STACK } from '@/lib/mono-font';

interface TerminalTabProps {
    node: NodeData;
}

export function TerminalTab({ node }: TerminalTabProps) {
    const { t } = useTranslation();
    const terminalRef = useRef<HTMLDivElement>(null);
    const frameRef = useRef<HTMLDivElement>(null);
    const terminalInstanceRef = useRef<Terminal | null>(null);
    const fitAddonRef = useRef<FitAddon | null>(null);
    const refit = useCallback(() => fitAddonRef.current?.fit(), []);
    const { isFullscreen, toggle: toggleFullscreen } = useElementFullscreen(frameRef, refit);
    const [commandInput, setCommandInput] = useState('');
    const [executing, setExecuting] = useState(false);

    useEffect(() => {
        if (!terminalRef.current) return;

        const terminal = new Terminal({
            cursorBlink: true,
            fontSize: 14,
            fontFamily: APP_MONO_FONT_STACK,
            theme: {
                background: '#000000',
                foreground: '#d1d5db',
                cursor: '#ffffff',
                black: '#000000',
                red: '#e74c3c',
                green: '#2ecc71',
                yellow: '#f39c12',
                blue: '#3498db',
                magenta: '#9b59b6',
                cyan: '#1abc9c',
                white: '#ecf0f1',
                brightBlack: '#95a5a6',
                brightRed: '#ff6b6b',
                brightGreen: '#51cf66',
                brightYellow: '#ffd43b',
                brightBlue: '#74c0fc',
                brightMagenta: '#da77f2',
                brightCyan: '#3bc9db',
                brightWhite: '#ffffff',
            },
            scrollback: 10000,
            convertEol: true,
            allowTransparency: false,
            disableStdin: true,
        });

        const fitAddon = new FitAddon();
        terminal.loadAddon(fitAddon);
        terminal.loadAddon(new WebLinksAddon());

        terminal.open(terminalRef.current);
        fitAddon.fit();

        terminalInstanceRef.current = terminal;
        fitAddonRef.current = fitAddon;

        terminal.writeln('\x1b[1;36m╔' + '═'.repeat(58) + '╗\x1b[0m');
        terminal.writeln('\x1b[1;36m║       Welcome to FeatherPanel Host Terminal            ║\x1b[0m');
        terminal.writeln('\x1b[1;36m╚' + '═'.repeat(58) + '╝\x1b[0m');
        terminal.writeln('');
        terminal.writeln('\x1b[90mHost: ' + (node?.fqdn || 'Unknown') + '\x1b[0m');
        terminal.writeln('\x1b[90mCommands execute with system privileges - use with caution.\x1b[0m');
        terminal.writeln('');

        const handleResize = () => fitAddon.fit();
        window.addEventListener('resize', handleResize);

        const resizeObserver = new ResizeObserver(() => {
            fitAddon.fit();
        });
        resizeObserver.observe(terminalRef.current);

        return () => {
            window.removeEventListener('resize', handleResize);
            resizeObserver.disconnect();
            terminal.dispose();
        };
    }, [node]);

    const handleExecute = async (e?: React.FormEvent) => {
        if (e) e.preventDefault();
        if (!commandInput.trim() || executing || !node) return;

        const command = commandInput.trim();
        const terminal = terminalInstanceRef.current;

        if (terminal) {
            terminal.write('\r\n\x1b[1;36m❯\x1b[0m \x1b[37m' + command + '\x1b[0m\r\n');
        }

        setExecuting(true);
        setCommandInput('');

        try {
            const { data } = await axios.post<{
                success: boolean;
                data: CommandExecutionResponse;
                message?: string;
            }>(`/api/admin/nodes/${node.id}/terminal/exec`, {
                command,
                timeout_seconds: 60,
            });

            if (!data.success) {
                throw new Error(getApiErrorMessageFromPayload(data, t, 'common.error'));
            }

            if (terminal) {
                const result = data.data;
                if (result.stdout) terminal.write(result.stdout);
                if (result.stderr) terminal.write('\x1b[31m' + result.stderr + '\x1b[0m');
                if (!result.stdout && !result.stderr) terminal.write('\r\n');

                const statusColor = result.exit_code === 0 ? '\x1b[32m' : '\x1b[31m';
                const statusSymbol = result.exit_code === 0 ? '✓' : '✗';
                const statusText = result.exit_code === 0 ? 'Success' : 'Failed (exit code: ' + result.exit_code + ')';
                terminal.write(
                    '\x1b[90m[' +
                        statusColor +
                        statusSymbol +
                        ' ' +
                        statusText +
                        '\x1b[90m | ' +
                        result.duration_ms +
                        'ms' +
                        (result.timed_out ? ' | ⚠ Timed out' : '') +
                        ']\x1b[0m\r\n',
                );
            }
        } catch (err: unknown) {
            const msg = getApiErrorMessage(err, t, 'common.error');
            if (terminal) {
                terminal.write('\x1b[31m✗ Error: ' + msg + '\x1b[0m\r\n');
            }
            toast.error(msg);
        } finally {
            setExecuting(false);
        }
    };

    const handleClear = () => {
        if (terminalInstanceRef.current) {
            terminalInstanceRef.current.clear();
            terminalInstanceRef.current.writeln('\x1b[32mTerminal cleared\x1b[0m');
            terminalInstanceRef.current.writeln('');
        }
    };

    return (
        <div className='space-y-6'>
            <PageCard
                title={t('admin.node.view.terminal.title')}
                description={t('admin.node.view.terminal.description')}
                icon={TerminalIcon}
            >
                <div ref={frameRef} className='fp-fullscreen-frame flex flex-col gap-4'>
                    <div className='fp-fullscreen-fill border-border relative overflow-hidden rounded-lg border bg-black'>
                        <div ref={terminalRef} data-fullscreen-grow className='h-[450px] w-full bg-black p-2' />
                        <Button
                            type='button'
                            variant='ghost'
                            size='icon'
                            onClick={toggleFullscreen}
                            title={
                                isFullscreen
                                    ? t('servers.console.terminal.exit_fullscreen')
                                    : t('servers.console.terminal.fullscreen')
                            }
                            aria-label={
                                isFullscreen
                                    ? t('servers.console.terminal.exit_fullscreen')
                                    : t('servers.console.terminal.fullscreen')
                            }
                            className='absolute top-2 right-2 h-8 w-8 text-white/70 hover:bg-white/10 hover:text-white'
                        >
                            {isFullscreen ? <Minimize2 className='h-4 w-4' /> : <Maximize2 className='h-4 w-4' />}
                        </Button>
                    </div>

                    <form className='flex gap-2' onSubmit={handleExecute}>
                        <Input
                            value={commandInput}
                            onChange={(e) => setCommandInput(e.target.value)}
                            placeholder={t('admin.node.view.terminal.placeholder')}
                            className='bg-muted/30 focus:bg-background h-9 flex-1 font-mono text-sm transition-all'
                            disabled={executing}
                        />
                        <Button type='submit' loading={executing} disabled={!commandInput.trim()}>
                            {!executing && <Zap className='mr-2 h-4 w-4' />}
                            {t('admin.node.view.terminal.execute')}
                        </Button>
                        <Button
                            type='button'
                            variant='outline'
                            onClick={handleClear}
                            size='icon'
                            className='hover:text-destructive'
                            title={t('common.clear')}
                        >
                            <Trash2 className='h-4 w-4' />
                        </Button>
                    </form>
                </div>
            </PageCard>

            <div className='flex items-start gap-3 rounded-lg border border-amber-500/30 px-4 py-3'>
                <AlertTriangle className='mt-0.5 h-4 w-4 shrink-0 text-amber-500' />
                <div className='min-w-0'>
                    <p className='text-sm font-medium'>{t('admin.node.view.terminal.warning_title')}</p>
                    <p className='text-muted-foreground mt-0.5 text-sm'>
                        {t('admin.node.view.terminal.warning_description')}
                    </p>
                </div>
            </div>
        </div>
    );
}
