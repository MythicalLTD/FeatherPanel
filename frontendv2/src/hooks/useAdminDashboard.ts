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

import { useState, useEffect, useCallback } from 'react';
import axios from 'axios';
import { useTranslation } from '@/contexts/TranslationContext';
import { getApiErrorMessage, getApiErrorMessageFromPayload } from '@/lib/api-errors';

/** The commit this panel was built from, and where it stands against the latest nightly. */
export interface PanelBuildInfo {
    /** "development" for dev images, nightly zips and git checkouts. */
    channel: string;
    commit: string | null;
    /** image: Docker image built by CI; archive: nightly zip; git: a checkout. */
    source?: 'image' | 'archive' | 'git' | null;
    nightly: {
        status: 'latest' | 'behind' | 'ahead' | 'diverged' | 'unknown';
        commit: string;
        nightly_commit: string | null;
        behind_by: number;
        ahead_by: number;
        compare_url: string | null;
        checked_at: string;
    } | null;
}

interface AdminDashboardData {
    count: {
        users: number;
        nodes: number;
        spells: number;
        servers: number;
        vm_nodes: number;
        vm_instances: number;
    };
    cron: {
        recent: {
            id: number;
            task_name: string;
            last_run_at: string | null;
            last_run_success: boolean;
            late: boolean;
        }[];
        summary: string | null;
    };
    version: {
        current: {
            version: string;
            type: string;
            release_name: string;
            release_description?: string;
            description?: string;
            php_version?: string;
            min_supported_php?: string | null;
            max_supported_php?: string | null;
            is_security_release?: boolean;
            github_html_url?: string | null;
            published_at?: string | null;
            changelog_added?: string[];
            changelog_fixed?: string[];
            changelog_improved?: string[];
            changelog_updated?: string[];
            changelog_removed?: string[];
        } | null;
        latest: {
            version: string;
            type: string;
            release_name?: string;
            release_description?: string;
            description?: string;
            php_version?: string;
            min_supported_php?: string | null;
            max_supported_php?: string | null;
            is_security_release?: boolean;
            github_html_url?: string | null;
            published_at?: string | null;
            changelog_added?: string[];
            changelog_fixed?: string[];
            changelog_improved?: string[];
            changelog_updated?: string[];
            changelog_removed?: string[];
        } | null;
        update_available: boolean;
        last_checked: string | null;
        runtime_php?: string;
        current_listed_on_update_server?: boolean;
        project?: {
            name?: string;
            slug?: string;
            description?: string;
            github_url?: string | null;
            default_type?: string;
            min_supported_php?: string | null;
            max_supported_php?: string | null;
        } | null;
        build?: PanelBuildInfo;
    };
}

export function useAdminDashboard() {
    const { t } = useTranslation();
    const [data, setData] = useState<AdminDashboardData | null>(null);
    const [loading, setLoading] = useState(true);
    const [error, setError] = useState<string | null>(null);

    const fetchDashboard = useCallback(async () => {
        setLoading(true);
        setError(null);
        try {
            const response = await axios.get('/api/admin/dashboard', {
                withCredentials: true,
            });
            if (response.data.success) {
                setData(response.data.data);
            } else {
                setError(getApiErrorMessageFromPayload(response.data, t, 'common.error'));
            }
        } catch (err: unknown) {
            setError(getApiErrorMessage(err, t, 'common.error'));
        } finally {
            setLoading(false);
        }
    }, [t]);

    useEffect(() => {
        fetchDashboard();
    }, [fetchDashboard]);

    return { data, loading, error, refresh: fetchDashboard };
}
