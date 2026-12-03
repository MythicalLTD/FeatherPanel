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

type Translate = (key: string) => string;

/** Labels for the spell fields a revision can change (explicit keys so the translation scan sees them). */
export function spellFieldLabel(t: Translate, field: string): string {
    switch (field) {
        case 'name':
            return t('admin.spells.versions.fields.name');
        case 'author':
            return t('admin.spells.versions.fields.author');
        case 'description':
            return t('admin.spells.versions.fields.description');
        case 'update_url':
            return t('admin.spells.versions.fields.update_url');
        case 'startup':
            return t('admin.spells.versions.fields.startup');
        case 'docker_images':
            return t('admin.spells.versions.fields.docker_images');
        case 'default_docker_image':
            return t('admin.spells.versions.fields.default_docker_image');
        case 'features':
            return t('admin.spells.versions.fields.features');
        case 'file_denylist':
            return t('admin.spells.versions.fields.file_denylist');
        case 'config_files':
            return t('admin.spells.versions.fields.config_files');
        case 'config_startup':
            return t('admin.spells.versions.fields.config_startup');
        case 'config_logs':
            return t('admin.spells.versions.fields.config_logs');
        case 'config_stop':
            return t('admin.spells.versions.fields.config_stop');
        case 'script_container':
            return t('admin.spells.versions.fields.script_container');
        case 'script_entry':
            return t('admin.spells.versions.fields.script_entry');
        case 'script_is_privileged':
            return t('admin.spells.versions.fields.script_is_privileged');
        case 'script_install':
            return t('admin.spells.versions.fields.script_install');
        case 'force_outgoing_ip':
            return t('admin.spells.versions.fields.force_outgoing_ip');
        case 'config_from':
            return t('admin.spells.versions.fields.config_from');
        case 'copy_script_from':
            return t('admin.spells.versions.fields.copy_script_from');
        default:
            return field.replace(/_/g, ' ');
    }
}

export function variableFieldLabel(t: Translate, field: string): string {
    switch (field) {
        case 'name':
            return t('admin.spells.versions.var_fields.name');
        case 'description':
            return t('admin.spells.versions.var_fields.description');
        case 'default_value':
            return t('admin.spells.versions.var_fields.default_value');
        case 'user_viewable':
            return t('admin.spells.versions.var_fields.user_viewable');
        case 'user_editable':
            return t('admin.spells.versions.var_fields.user_editable');
        case 'rules':
            return t('admin.spells.versions.var_fields.rules');
        case 'field_type':
            return t('admin.spells.versions.var_fields.field_type');
        default:
            return field;
    }
}

export function revisionSourceLabel(t: Translate, source: string): string {
    switch (source) {
        case 'baseline':
            return t('admin.spells.versions.sources.baseline');
        case 'create':
            return t('admin.spells.versions.sources.create');
        case 'import':
            return t('admin.spells.versions.sources.import');
        case 'install':
            return t('admin.spells.versions.sources.install');
        case 'rollback':
            return t('admin.spells.versions.sources.rollback');
        case 'update':
            return t('admin.spells.versions.sources.update');
        default:
            return t('admin.spells.versions.sources.edit');
    }
}
