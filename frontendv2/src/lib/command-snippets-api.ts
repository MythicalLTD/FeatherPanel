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

import api from './api';

export interface CommandSnippet {
    uuid: string;
    name: string;
    command: string;
    /** Spell (egg) uuids the snippet is limited to. Empty means every server. */
    eggs: string[];
    created: string;
}

export interface CommandSnippetInput {
    name: string;
    command: string;
    eggs: string[];
}

interface CommandSnippetListResponse {
    command_snippets: {
        total: number;
        per_page: number;
        page: number;
        data: CommandSnippet[];
    };
}

export const COMMAND_SNIPPET_NAME_MAX = 191;

/** Account-wide saved console commands (same store the VS Code extension uses). */
export const commandSnippetsApi = {
    list: async (search = ''): Promise<CommandSnippet[]> => {
        const res = await api.get<CommandSnippetListResponse>('/client/account/command-snippets', {
            params: { per_page: 100, ...(search.trim() ? { search: search.trim() } : {}) },
        });
        return res.data?.command_snippets?.data ?? [];
    },

    create: async (input: CommandSnippetInput): Promise<CommandSnippet> => {
        const res = await api.post<{ command_snippet: CommandSnippet }>('/client/account/command-snippets', input);
        return res.data.command_snippet;
    },

    update: async (uuid: string, input: CommandSnippetInput): Promise<void> => {
        await api.patch(`/client/account/command-snippets/${encodeURIComponent(uuid)}`, input);
    },

    remove: async (uuid: string): Promise<void> => {
        await api.delete(`/client/account/command-snippets/${encodeURIComponent(uuid)}`);
    },
};

/** A snippet applies when it has no spell filter or lists this server's spell. */
export function snippetAppliesToSpell(snippet: CommandSnippet, spellUuid?: string | null): boolean {
    if (!snippet.eggs || snippet.eggs.length === 0) return true;
    if (!spellUuid) return false;
    return snippet.eggs.some((egg) => egg.toLowerCase() === spellUuid.toLowerCase());
}

export function filterCommandSnippets(
    snippets: CommandSnippet[],
    query: string,
    spellUuid?: string | null,
): CommandSnippet[] {
    const needle = query.trim().toLowerCase();
    return snippets
        .filter((snippet) => snippetAppliesToSpell(snippet, spellUuid))
        .filter(
            (snippet) =>
                !needle ||
                snippet.name.toLowerCase().includes(needle) ||
                snippet.command.toLowerCase().includes(needle),
        )
        .sort((a, b) => a.name.localeCompare(b.name));
}

/** Commands may hold several lines; each non-empty line is sent as its own console command. */
export function snippetCommandLines(command: string): string[] {
    return command
        .split(/\r?\n/)
        .map((line) => line.trim())
        .filter((line) => line.length > 0);
}
