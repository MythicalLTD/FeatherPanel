<?php

/*
 * This file is part of FeatherPanel.
 *
 * Copyright (C) 2025 MythicalSystems Studios
 * Copyright (C) 2025 FeatherPanel Contributors
 * Copyright (C) 2025 Cassian Gherman (aka NaysKutzu)
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as published
 * by the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * See the LICENSE file or <https://www.gnu.org/licenses/>.
 */

namespace App\Services\Spells;

use App\Chat\Realm;
use App\Chat\Spell;
use App\Chat\SpellGitEntry;
use App\Chat\SpellVariable;
use App\Controllers\Admin\SpellsController;

/**
 * Imports eggs found in a custom Git repository as spells, or updates the spell imported before.
 */
final class SpellGitImporter
{
    public const MODE_AUTO = 'auto';
    public const MODE_CREATE = 'create';

    /**
     * Import or update one entry.
     *
     * auto: update the spell this entry was imported as (or the spell with the same egg UUID),
     * otherwise create a new spell in $realmId. create: always create a new spell.
     *
     * @param array<string, mixed> $repo
     * @param array<string, mixed> $entry
     * @param array{removed_variables?: string, notify_servers?: bool} $options
     *
     * @return array{entry_id: int, action: string, spell_id: int, spell_name: string, warnings: list<string>}
     */
    public static function import(array $repo, array $entry, int $realmId, string $mode = self::MODE_AUTO, array $options = [], ?string $userUuid = null): array
    {
        $content = (string) $entry['content'];
        $hash = (string) $entry['content_hash'];
        $label = 'Git repository ' . $repo['name'] . ' (' . $entry['path'] . ')';

        $target = null;
        if ($mode !== self::MODE_CREATE) {
            $match = SpellGitSync::localSpellFor($entry);
            if ($match !== null && in_array($match['via'], ['link', 'uuid'], true)) {
                $target = $match['spell'];
            }
        }

        if ($target !== null) {
            $alreadyCurrent = (int) ($entry['spell_id'] ?? 0) === (int) $target['id'] && ($entry['imported_hash'] ?? null) === $hash;
            if ($alreadyCurrent) {
                return ['entry_id' => (int) $entry['id'], 'action' => 'unchanged', 'spell_id' => (int) $target['id'], 'spell_name' => (string) $target['name'], 'warnings' => []];
            }
            try {
                SpellVersionService::applyContent($target, $content, 'git', 'Updated from ' . $label, $options, $userUuid);
            } catch (SpellVersionException $e) {
                throw new SpellGitSyncException($e->getMessage(), $e->getErrorCode(), $e->getStatus(), $e);
            }
            SpellGitEntry::markImported((int) $entry['id'], (int) $target['id'], $hash);

            return ['entry_id' => (int) $entry['id'], 'action' => 'updated', 'spell_id' => (int) $target['id'], 'spell_name' => (string) $target['name'], 'warnings' => []];
        }

        if ($realmId <= 0 || !Realm::getById($realmId)) {
            throw new SpellGitSyncException('Choose the realm to import into.', 'REALM_NOT_FOUND', 404);
        }
        try {
            $parsed = EggImportParser::parse($content);
            $mapped = SpellsController::mapEggToSpellData($parsed['data'], $realmId);
        } catch (EggImportException $e) {
            throw new SpellGitSyncException($e->getMessage(), $e->getErrorCode(), 422, $e);
        } catch (\InvalidArgumentException | \JsonException $e) {
            throw new SpellGitSyncException($e->getMessage(), 'INVALID_EGG', 422, $e);
        }

        $spellData = $mapped['spell'];
        $eggUuid = $entry['egg_uuid'] ?? null;
        if ($mode !== self::MODE_CREATE && is_string($eggUuid) && preg_match('/^[0-9a-f-]{36}$/i', $eggUuid) && !Spell::getSpellByUuid($eggUuid)) {
            $spellData['uuid'] = $eggUuid;
        }
        $spellId = Spell::createSpell($spellData);
        if (!$spellId) {
            throw new SpellGitSyncException('Failed to create the spell.', 'IMPORT_CREATE_FAILED', 500);
        }

        $warnings = $parsed['warnings'];
        foreach ($mapped['variables'] as $var) {
            if (trim((string) ($var['name'] ?? '')) === '' || trim((string) ($var['env_variable'] ?? '')) === '' || !isset($var['description'], $var['default_value'])) {
                $warnings[] = 'Skipped a variable with missing fields.';
                continue;
            }
            $ok = SpellVariable::createVariable([
                'spell_id' => (int) $spellId,
                'name' => trim((string) $var['name']),
                'description' => (string) $var['description'],
                'env_variable' => trim((string) $var['env_variable']),
                'default_value' => (string) $var['default_value'],
                'user_viewable' => isset($var['user_viewable']) ? ($var['user_viewable'] ? 'true' : 'false') : 'true',
                'user_editable' => isset($var['user_editable']) ? ($var['user_editable'] ? 'true' : 'false') : 'true',
                'rules' => (string) ($var['rules'] ?? ''),
                'field_type' => (string) ($var['field_type'] ?? 'text'),
            ]);
            if ($ok === false) {
                $warnings[] = 'Could not add variable ' . trim((string) $var['env_variable']) . '.';
            }
        }

        SpellVersionService::record((int) $spellId, 'import', 'Imported from ' . $label, null, $userUuid, ['source' => 'git', 'content_hash' => $hash]);
        SpellGitEntry::markImported((int) $entry['id'], (int) $spellId, $hash);

        return ['entry_id' => (int) $entry['id'], 'action' => 'created', 'spell_id' => (int) $spellId, 'spell_name' => (string) $spellData['name'], 'warnings' => $warnings];
    }
}
