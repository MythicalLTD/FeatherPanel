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

namespace App\Mail;

use App\Chat\Database;
use App\Chat\MailTemplate;
use App\Chat\MailComponent;

/**
 * Resolves `{component:slug}` tokens and component builder blocks against
 * reusable mail components. Built-in definitions are used when the database
 * row is missing so default emails still render before a migration runs.
 */
final class MailTemplateComponents
{
    public const MAX_DEPTH = 8;

    /**
     * @return array<string, array{name: string, description: string, blocks: list<array<string, mixed>>}>
     */
    public static function builtins(): array
    {
        return [
            'default_header' => [
                'name' => 'Default header',
                'description' => 'Logo and app name at the top of every default email.',
                'blocks' => [
                    ['type' => 'header', 'show_logo' => true, 'align' => 'center'],
                ],
            ],
            'default_footer' => [
                'name' => 'Default footer',
                'description' => 'Support link and copyright at the bottom of every default email.',
                'blocks' => [
                    ['type' => 'footer'],
                ],
            ],
            'support_box' => [
                'name' => 'Support box',
                'description' => 'A short note that points the recipient to support.',
                'blocks' => [
                    [
                        'type' => 'text',
                        'text' => 'Need help? Our support team is ready to assist you.',
                        'align' => 'left',
                    ],
                    [
                        'type' => 'button',
                        'text' => 'Contact support',
                        'url' => '{support_url}',
                    ],
                ],
            ],
        ];
    }

    public static function isBuiltin(string $slug): bool
    {
        return isset(self::builtins()[self::normalizeSlug($slug)]);
    }

    public static function normalizeSlug(string $slug): string
    {
        $slug = strtolower(trim($slug));
        $slug = preg_replace('/[^a-z0-9_]+/', '_', $slug) ?? '';
        $slug = trim($slug, '_');
        if ($slug === '' || !preg_match('/^[a-z][a-z0-9_]{0,63}$/', $slug)) {
            return '';
        }

        return $slug;
    }

    public static function slugFromName(string $name): string
    {
        return self::normalizeSlug($name);
    }

    /**
     * @return list<array<string, mixed>>|null
     */
    public static function blocksFor(string $slug): ?array
    {
        $slug = self::normalizeSlug($slug);
        if ($slug === '') {
            return null;
        }

        if (MailComponent::tableReady()) {
            $row = MailComponent::getBySlug($slug);
            if (is_array($row)) {
                $blocks = MailComponent::decodeBlocks((string) ($row['blocks'] ?? ''));
                if ($blocks !== []) {
                    return $blocks;
                }
                $body = (string) ($row['body'] ?? '');
                $spec = MailTemplateHtml::parseSpec($body);
                if ($spec !== null && $spec['blocks'] !== []) {
                    return $spec['blocks'];
                }

                return $spec['blocks'] ?? [];
            }
        }

        $builtin = self::builtins()[$slug] ?? null;

        return is_array($builtin) ? $builtin['blocks'] : null;
    }

    /**
     * The stored or built-in HTML fragment for a slug, without expanding nested
     * components. Returns null when the component does not exist.
     */
    public static function sourceFragment(string $slug): ?string
    {
        $slug = self::normalizeSlug($slug);
        if ($slug === '') {
            return null;
        }

        if (MailComponent::tableReady()) {
            $row = MailComponent::getBySlug($slug);
            if (is_array($row)) {
                $blocks = MailComponent::decodeBlocks((string) ($row['blocks'] ?? ''));
                if ($blocks !== []) {
                    return MailTemplateHtml::stripSpec(MailTemplateHtml::renderBlocks($blocks));
                }
                $body = (string) ($row['body'] ?? '');
                $spec = MailTemplateHtml::parseSpec($body);
                if ($spec !== null && $spec['blocks'] !== []) {
                    return MailTemplateHtml::stripSpec(MailTemplateHtml::renderBlocks($spec['blocks']));
                }
                $fragment = MailTemplateHtml::stripSpec($body);
                if (trim($fragment) !== '') {
                    return $fragment;
                }

                return $fragment;
            }
        }

        $builtin = self::builtins()[$slug] ?? null;
        if (!is_array($builtin)) {
            return null;
        }

        return MailTemplateHtml::stripSpec(MailTemplateHtml::renderBlocks($builtin['blocks']));
    }

    /**
     * Expand `{component:slug}` tokens. Nested components are expanded up to
     * MAX_DEPTH. Cycles and missing components are skipped in sent mail and
     * shown as a monochrome notice when `$forPreview` is true.
     *
     * @param list<string> $stack
     * @param list<string> $missing
     * @param list<string> $cycles
     */
    public static function expand(string $html, bool $forPreview = false, array $stack = [], array &$missing = [], array &$cycles = []): string
    {
        if ($html === '' || !preg_match(MailTemplateHtml::COMPONENT_PATTERN, $html)) {
            return $html;
        }

        if (count($stack) >= self::MAX_DEPTH) {
            $cycles[] = implode(' > ', $stack);

            return $forPreview ? self::notice('Component nesting is too deep.') : '';
        }

        $result = preg_replace_callback(
            MailTemplateHtml::COMPONENT_PATTERN,
            function (array $match) use ($forPreview, $stack, &$missing, &$cycles): string {
                $slug = strtolower(MailTemplateHtml::namedMatch($match));
                if ($slug === '') {
                    return '';
                }
                if (in_array($slug, $stack, true)) {
                    $path = implode(' > ', [...$stack, $slug]);
                    $cycles[] = $path;

                    return $forPreview ? self::notice('Component cycle: ' . $path) : '';
                }

                $fragment = self::sourceFragment($slug);
                if ($fragment === null) {
                    $missing[] = $slug;

                    return $forPreview ? self::notice('Missing component: ' . $slug) : '<!-- missing mail component: ' . htmlspecialchars($slug, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . ' -->';
                }

                $next = [...$stack, $slug];

                return self::expand($fragment, $forPreview, $next, $missing, $cycles);
            },
            $html
        );

        return is_string($result) ? $result : $html;
    }

    /**
     * @param list<array<string, mixed>> $blocks
     *
     * @return list<string>
     */
    public static function slugsInBlocks(array $blocks, int $depth = 0): array
    {
        if ($depth > self::MAX_DEPTH) {
            return [];
        }

        $slugs = [];
        foreach ($blocks as $block) {
            if (($block['type'] ?? '') !== 'component') {
                continue;
            }
            $slug = self::normalizeSlug((string) ($block['slug'] ?? $block['key'] ?? ''));
            if ($slug === '' || in_array($slug, $slugs, true)) {
                continue;
            }
            $slugs[] = $slug;
            foreach (self::slugsInBlocks(self::blocksFor($slug) ?? [], $depth + 1) as $nested) {
                if (!in_array($nested, $slugs, true)) {
                    $slugs[] = $nested;
                }
            }
        }

        return $slugs;
    }

    /**
     * Direct `{component:slug}` tokens and top-level component blocks, not nested usage.
     *
     * @param list<array<string, mixed>> $blocks
     *
     * @return list<string>
     */
    public static function directSlugs(string $html = '', array $blocks = []): array
    {
        $slugs = MailTemplateHtml::extractComponentSlugs($html);
        $spec = MailTemplateHtml::parseSpec($html);
        $allBlocks = $blocks;
        if ($spec !== null) {
            $allBlocks = [...$allBlocks, ...$spec['blocks']];
        }
        foreach ($allBlocks as $block) {
            if (($block['type'] ?? '') !== 'component') {
                continue;
            }
            $slug = self::normalizeSlug((string) ($block['slug'] ?? $block['key'] ?? ''));
            if ($slug !== '' && !in_array($slug, $slugs, true)) {
                $slugs[] = $slug;
            }
        }

        return $slugs;
    }

    /**
     * @return list<string>
     */
    public static function slugsInHtml(string $html): array
    {
        return self::directSlugs($html);
    }

    /**
     * @return list<array{id: int, name: string, kind: string}>
     */
    public static function usages(string $slug): array
    {
        $slug = self::normalizeSlug($slug);
        if ($slug === '') {
            return [];
        }

        $used = [];
        if (Database::tableExists(MailTemplate::getTableName())) {
            foreach (MailTemplate::getAll(false) as $row) {
                if (!is_array($row)) {
                    continue;
                }
                if (in_array($slug, self::slugsInHtml((string) ($row['body'] ?? '')), true)) {
                    $used[] = [
                        'id' => (int) ($row['id'] ?? 0),
                        'name' => (string) ($row['name'] ?? ''),
                        'kind' => 'template',
                    ];
                }
            }
        }

        if (MailComponent::tableReady()) {
            foreach (MailComponent::getAll() as $row) {
                $rowSlug = (string) ($row['slug'] ?? '');
                if ($rowSlug === $slug) {
                    continue;
                }
                $from = self::directSlugs((string) ($row['body'] ?? ''), MailComponent::decodeBlocks((string) ($row['blocks'] ?? '')));
                if (in_array($slug, $from, true)) {
                    $used[] = [
                        'id' => (int) ($row['id'] ?? 0),
                        'name' => $rowSlug,
                        'kind' => 'component',
                    ];
                }
            }
        }

        return $used;
    }

    /**
     * Detect whether adding `$child` into `$parent` would form a cycle.
     */
    public static function wouldCycle(string $parent, string $child): bool
    {
        $parent = self::normalizeSlug($parent);
        $child = self::normalizeSlug($child);
        if ($parent === '' || $child === '') {
            return false;
        }
        if ($parent === $child) {
            return true;
        }

        return in_array($parent, self::referencesOf($child), true);
    }

    /**
     * Nested component slugs referenced by a component, including tokens in text.
     *
     * @return list<string>
     */
    public static function referencesOf(string $slug, int $depth = 0): array
    {
        $slug = self::normalizeSlug($slug);
        if ($slug === '' || $depth > self::MAX_DEPTH) {
            return [];
        }

        $fragment = self::sourceFragment($slug);
        if ($fragment === null) {
            return [];
        }

        $found = self::directSlugs($fragment, self::blocksFor($slug) ?? []);
        $all = $found;
        foreach ($found as $child) {
            if ($child === $slug) {
                continue;
            }
            foreach (self::referencesOf($child, $depth + 1) as $nested) {
                if (!in_array($nested, $all, true)) {
                    $all[] = $nested;
                }
            }
        }

        return $all;
    }

    private static function notice(string $message): string
    {
        $text = htmlspecialchars($message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        return '<tr><td style="padding:16px 32px 0 32px;">'
            . '<div style="background-color:' . MailTemplateHtml::SURFACE . ';border-left:3px solid ' . MailTemplateHtml::TEXT_MUTED . ';border-radius:4px;padding:12px 14px;color:' . MailTemplateHtml::TEXT . ';font-size:13px;line-height:1.5;">'
            . $text
            . '</div></td></tr>';
    }
}
