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

namespace App\Plugins\Builder;

/**
 * Compiles builder blocks into a self-contained iframe page that loads the
 * official FeatherPanel plugin SDK. All user text is escaped here; the small
 * runtime only reads the JSON config embedded in the page.
 */
class PluginBuilderHtml
{
    public const PREVIEW_MARKER = '<!--fpb:preview-->';

    /**
     * @param list<array<string, mixed>> $blocks
     * @param array<string, array{area: string, method: string, path: string}> $routes route id => route
     */
    public static function render(string $identifier, string $title, string $surfaceArea, array $blocks, array $routes, bool $isWidget): string
    {
        /** @var array<string, array<string, mixed>> $actions */
        $actions = [];
        $body = self::renderBlocks($blocks, $actions);
        if ($body === '') {
            $body = '<p class="fpb-muted">This page has no content yet.</p>';
        }

        $config = [
            'plugin' => $identifier,
            'area' => $surfaceArea,
            'widget' => $isWidget,
            'routes' => $routes,
            'blocks' => $actions,
        ];
        $json = json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            $json = '{}';
        }

        $safeTitle = self::e($title !== '' ? $title : $identifier);
        $wrapperClass = $isWidget ? 'fpb-root fpb-widget' : 'fpb-root fpb-page';

        return '<!DOCTYPE html>' . "\n"
            . '<html lang="en">' . "\n"
            . '<head>' . "\n"
            . '<meta charset="UTF-8">' . "\n"
            . '<meta name="viewport" content="width=device-width, initial-scale=1">' . "\n"
            . '<meta name="generator" content="FeatherPanel Plugin Builder">' . "\n"
            . '<title>' . $safeTitle . '</title>' . "\n"
            . '<style>' . self::css() . '</style>' . "\n"
            . self::PREVIEW_MARKER . "\n"
            . '<script src="/components/_sdk/featherpanel-plugin.js"></script>' . "\n"
            . '</head>' . "\n"
            . '<body>' . "\n"
            . '<main class="' . $wrapperClass . '">' . "\n" . $body . "\n</main>\n"
            . '<script type="application/json" id="fpb-config">' . $json . '</script>' . "\n"
            . '<script>' . self::runtime() . '</script>' . "\n"
            . '</body>' . "\n"
            . '</html>' . "\n";
    }

    public static function markdown(string $text): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", trim($text));
        if ($text === '') {
            return '';
        }
        $out = [];
        foreach (preg_split('/\n{2,}/', $text) ?: [] as $paragraph) {
            $html = self::e($paragraph);
            $html = preg_replace('/`([^`\n]+)`/', '<code>$1</code>', $html) ?? $html;
            $html = preg_replace('/\*\*([^*\n]+)\*\*/', '<strong>$1</strong>', $html) ?? $html;
            $html = preg_replace('/(?<![*\w])\*([^*\n]+)\*(?![*\w])/', '<em>$1</em>', $html) ?? $html;
            $html = preg_replace_callback('/\[([^\]\n]+)\]\(([^)\s]+)\)/', static function (array $m): string {
                $url = html_entity_decode($m[2], ENT_QUOTES | ENT_HTML5, 'UTF-8');
                if (!PluginBuilderSpec::isSafeLink($url)) {
                    return $m[0];
                }
                $external = PluginBuilderSpec::isHttpUrl($url) ? ' target="_blank" rel="noopener noreferrer"' : ' target="_top"';

                return '<a href="' . self::e($url) . '"' . $external . '>' . $m[1] . '</a>';
            }, $html) ?? $html;
            $out[] = '<p>' . str_replace("\n", '<br>', $html) . '</p>';
        }

        return implode('', $out);
    }

    /**
     * Small, safe Markdown subset: paragraphs, line breaks, **bold**, *italic*,
     * `code` and [links](https://…). Everything is escaped first.
     */
    /**
     * @param array<string, mixed> $block
     *
     * @return list<array<string, mixed>>
     */
    private static function childBlocks(array $block, int $column): array
    {
        $children = $block['children'] ?? [];
        if (!is_array($children) || !isset($children[$column]) || !is_array($children[$column])) {
            return [];
        }
        $out = [];
        foreach (array_values($children[$column]) as $child) {
            if (is_array($child)) {
                $out[] = $child;
            }
        }

        return $out;
    }

    /**
     * @param list<array<string, mixed>> $blocks
     * @param array<string, array<string, mixed>> $actions
     */
    private static function renderBlocks(array $blocks, array &$actions): string
    {
        $html = '';
        foreach ($blocks as $block) {
            $html .= self::renderBlock($block, $actions) . "\n";
        }

        return rtrim($html);
    }

    /**
     * @param array<string, mixed> $block
     * @param array<string, array<string, mixed>> $actions
     */
    private static function renderBlock(array $block, array &$actions): string
    {
        $p = $block['props'];
        $id = self::e((string) $block['id']);
        $attr = ' data-fpb-id="' . $id . '"';

        switch ($block['type']) {
            case 'section':
                $head = '';
                if ($p['title'] !== '' || $p['description'] !== '') {
                    $head = '<header class="fpb-section-head">'
                        . ($p['title'] !== '' ? '<h2>' . self::e($p['title']) . '</h2>' : '')
                        . ($p['description'] !== '' ? '<p class="fpb-muted">' . self::e($p['description']) . '</p>' : '')
                        . '</header>';
                }

                return '<section class="fpb-card"' . $attr . '>' . $head . '<div class="fpb-stack">' . self::renderBlocks(self::childBlocks($block, 0), $actions) . '</div></section>';
            case 'grid':
                $cols = max(2, min(4, (int) ($p['columns'] ?? 2)));
                $cells = '';
                for ($i = 0; $i < $cols; ++$i) {
                    $cells .= '<div class="fpb-stack">' . self::renderBlocks(self::childBlocks($block, $i), $actions) . '</div>';
                }

                return '<div class="fpb-grid fpb-grid-' . $cols . '"' . $attr . '>' . $cells . '</div>';
            case 'stack':
                $dir = ($p['direction'] ?? 'vertical') === 'horizontal' ? 'horizontal' : 'vertical';
                $gap = self::e((string) ($p['gap'] ?? 'md'));

                return '<div class="fpb-stack fpb-stack-' . $dir . ' fpb-gap-' . $gap . '"' . $attr . '>'
                    . self::renderBlocks(self::childBlocks($block, 0), $actions) . '</div>';
            case 'tabs':
                $tabs = is_array($p['tabs'] ?? null) ? $p['tabs'] : [];
                $nav = '';
                $panels = '';
                foreach ($tabs as $i => $tab) {
                    $tabId = self::e((string) ($tab['id'] ?? $i));
                    $selected = $i === 0 ? 'true' : 'false';
                    $hidden = $i === 0 ? '' : ' hidden';
                    $nav .= '<button type="button" class="fpb-tab" data-fpb-tab="' . $tabId . '" aria-selected="' . $selected . '">' . self::e((string) ($tab['label'] ?? $tabId)) . '</button>';
                    $panels .= '<div class="fpb-tab-panel" data-fpb-tab-panel="' . $tabId . '"' . $hidden . '>'
                        . self::renderBlocks(self::childBlocks($block, $i), $actions) . '</div>';
                }
                $actions[(string) $block['id']] = ['type' => 'tabs'];

                return '<div class="fpb-tabs"' . $attr . '><div class="fpb-tab-list" role="tablist">' . $nav . '</div>' . $panels . '</div>';
            case 'heading':
                $level = (int) $p['level'];

                return '<h' . $level . ' class="fpb-h' . $level . '"' . $attr . '>' . self::e($p['text']) . '</h' . $level . '>';
            case 'text':
                return '<div class="fpb-text"' . $attr . '>' . self::markdown($p['text']) . '</div>';
            case 'stat':
                $actions[(string) $block['id']] = self::bindAction('stat', $p, ['field' => $p['field'] ?? '']);

                return '<div class="fpb-stat"' . $attr . '>'
                    . '<span class="fpb-stat-label">' . self::e($p['label']) . '</span>'
                    . '<strong class="fpb-stat-value" data-fpb-value>' . self::e($p['value']) . '</strong>'
                    . ($p['hint'] !== '' ? '<span class="fpb-muted fpb-small">' . self::e($p['hint']) . '</span>' : '')
                    . '</div>';
            case 'badges':
                $items = '';
                foreach ($p['items'] as $item) {
                    $items .= '<span class="fpb-badge fpb-tone-' . self::e($item['tone']) . '">' . self::e($item['label']) . '</span>';
                }

                return '<div class="fpb-badges"' . $attr . '>' . $items . '</div>';
            case 'table':
                $search = is_array($p['search'] ?? null) ? $p['search'] : ['enabled' => false, 'param' => 'query', 'placeholder' => 'Search…'];
                $rowActions = is_array($p['row_actions'] ?? null) ? $p['row_actions'] : [];
                $actions[(string) $block['id']] = self::bindAction('table', $p, [
                    'columns' => $p['columns'],
                    'empty' => $p['empty'],
                    'search' => $search,
                    'row_actions' => $rowActions,
                ]);
                $head = '';
                foreach ($p['columns'] as $column) {
                    $head .= '<th scope="col">' . self::e($column['label'] !== '' ? $column['label'] : $column['key']) . '</th>';
                }
                if ($rowActions !== []) {
                    $head .= '<th scope="col">Actions</th>';
                }
                $span = max(1, count($p['columns']) + ($rowActions !== [] ? 1 : 0));
                $searchHtml = '';
                if (!empty($search['enabled'])) {
                    $param = self::e((string) ($search['param'] ?? 'query'));
                    $placeholder = self::e((string) ($search['placeholder'] ?? 'Search…'));
                    $searchHtml = '<div class="fpb-table-search">'
                        . '<input type="search" class="fpb-input" data-fpb-search data-fpb-search-param="' . $param . '" placeholder="' . $placeholder . '" />'
                        . '<button type="button" class="fpb-btn fpb-btn-outline" data-fpb-search-go>Search</button>'
                        . '</div>';
                }

                return '<div class="fpb-table-wrap"' . $attr . '>' . $searchHtml
                    . '<table class="fpb-table"><thead><tr>' . $head . '</tr></thead>'
                    . '<tbody data-fpb-rows><tr><td colspan="' . $span . '" class="fpb-muted">Loading…</td></tr></tbody></table></div>';
            case 'keyvalue':
                $rows = '';
                foreach ($p['items'] as $item) {
                    $rows .= '<div class="fpb-kv-row"><dt>' . self::e($item['key']) . '</dt><dd>' . self::e($item['value']) . '</dd></div>';
                }

                return '<dl class="fpb-kv"' . $attr . '>' . $rows . '</dl>';
            case 'alert':
                return '<div class="fpb-alert fpb-tone-' . self::e($p['tone']) . '" role="status"' . $attr . '>'
                    . ($p['title'] !== '' ? '<strong>' . self::e($p['title']) . '</strong>' : '')
                    . ($p['text'] !== '' ? '<p>' . self::e($p['text']) . '</p>' : '')
                    . '</div>';
            case 'divider':
                return '<hr class="fpb-divider"' . $attr . '>';
            case 'spacer':
                return '<div class="fpb-spacer fpb-spacer-' . self::e($p['size']) . '" aria-hidden="true"' . $attr . '></div>';
            case 'code':
                $actions[(string) $block['id']] = self::bindAction('code', $p);

                return '<figure class="fpb-code"' . $attr . '>'
                    . ($p['title'] !== '' ? '<figcaption>' . self::e($p['title']) . '</figcaption>' : '')
                    . '<pre data-fpb-output="' . $id . '">' . self::e($p['text']) . '</pre></figure>';
            case 'embed':
                if (!PluginBuilderSpec::isHttpUrl($p['url'])) {
                    return '';
                }

                return '<iframe class="fpb-embed"' . $attr . ' src="' . self::e($p['url']) . '" title="' . self::e($p['title']) . '" height="' . (int) $p['height'] . '" loading="lazy" referrerpolicy="no-referrer" sandbox="allow-scripts allow-same-origin allow-popups allow-forms"></iframe>';
            case 'button':
                $actions[(string) $block['id']] = [
                    'type' => 'button',
                    'action' => $p['action'],
                    'route' => $p['route'],
                    'graph_id' => $p['graph_id'] ?? '',
                    'command' => $p['command'],
                    'url' => $p['url'],
                    'message' => $p['message'],
                    'confirm' => $p['confirm'],
                    'output' => $p['output'],
                ];

                return '<div class="fpb-actions"><button type="button" class="fpb-btn fpb-btn-' . self::e($p['variant']) . '"' . $attr . '>' . self::e($p['label']) . '</button></div>';
            case 'form':
                $actions[(string) $block['id']] = [
                    'type' => 'form',
                    'target' => $p['target'],
                    'route' => $p['route'],
                    'refresh_table' => (string) ($p['refresh_table'] ?? ''),
                    'fields' => array_column($p['fields'], 'name'),
                ];
                $fields = '';
                foreach ($p['fields'] as $i => $field) {
                    $fields .= self::formField((string) $block['id'], $i, $field);
                }

                return '<form class="fpb-form"' . $attr . ' novalidate>'
                    . ($p['title'] !== '' ? '<h3 class="fpb-h3">' . self::e($p['title']) . '</h3>' : '')
                    . $fields
                    . '<div class="fpb-actions"><button type="submit" class="fpb-btn fpb-btn-primary">' . self::e($p['submit']) . '</button></div>'
                    . '</form>';
            case 'toggle':
                $actions[(string) $block['id']] = ['type' => 'toggle', 'target' => $p['target'], 'setting' => $p['setting'], 'route' => $p['route']];
                $inputId = 'fpb-' . $id;

                return '<div class="fpb-switch-row"' . $attr . '>'
                    . '<div><label for="' . $inputId . '">' . self::e($p['label']) . '</label>'
                    . ($p['description'] !== '' ? '<p class="fpb-muted fpb-small">' . self::e($p['description']) . '</p>' : '')
                    . '</div><input type="checkbox" role="switch" class="fpb-switch" id="' . $inputId . '"></div>';
            case 'select':
                $actions[(string) $block['id']] = ['type' => 'select', 'target' => $p['target'], 'setting' => $p['setting'], 'route' => $p['route']];
                $inputId = 'fpb-' . $id;
                $options = '';
                foreach ($p['options'] as $option) {
                    $options .= '<option value="' . self::e($option) . '">' . self::e($option) . '</option>';
                }

                return '<div class="fpb-field"' . $attr . '><label for="' . $inputId . '">' . self::e($p['label']) . '</label>'
                    . '<select id="' . $inputId . '" class="fpb-input">' . $options . '</select>'
                    . ($p['description'] !== '' ? '<p class="fpb-muted fpb-small">' . self::e($p['description']) . '</p>' : '')
                    . '</div>';
            case 'list':
                $actions[(string) $block['id']] = self::bindAction('list', $p, [
                    'title_key' => $p['title_key'] ?? 'name',
                    'subtitle_key' => $p['subtitle_key'] ?? '',
                    'empty' => $p['empty'] ?? '',
                ]);

                return '<ul class="fpb-list"' . $attr . ' data-fpb-rows><li class="fpb-muted">Loading…</li></ul>';
            case 'chart':
                $actions[(string) $block['id']] = self::bindAction('chart', $p, [
                    'chart' => $p['chart'] ?? 'bar',
                    'label_key' => $p['label_key'] ?? 'label',
                    'value_key' => $p['value_key'] ?? 'value',
                    'empty' => $p['empty'] ?? '',
                ]);

                return '<div class="fpb-chart"' . $attr . '><div class="fpb-chart-bars" data-fpb-chart></div><p class="fpb-muted fpb-small" data-fpb-empty>' . self::e((string) ($p['empty'] ?? '')) . '</p></div>';
            case 'image':
                $src = (string) ($p['src'] ?? '');
                if ($src === '' || (!PluginBuilderSpec::isSafeLink($src) && !PluginBuilderSpec::isHttpUrl($src))) {
                    return '<div class="fpb-image fpb-muted"' . $attr . '>' . self::e((string) (($p['alt'] ?? '') !== '' ? $p['alt'] : 'Image')) . '</div>';
                }

                return '<img class="fpb-image fpb-image-' . self::e((string) ($p['fit'] ?? 'contain')) . '"' . $attr
                    . ' src="' . self::e($src) . '" alt="' . self::e((string) ($p['alt'] ?? '')) . '" style="max-height:' . (int) ($p['height'] ?? 180) . 'px">';
            case 'modal':
                $actions[(string) $block['id']] = ['type' => 'modal'];

                return '<div class="fpb-modal-wrap"' . $attr . '>'
                    . '<button type="button" class="fpb-btn fpb-btn-' . self::e((string) ($p['variant'] ?? 'outline')) . '" data-fpb-modal-open>' . self::e((string) ($p['label'] ?? 'Open')) . '</button>'
                    . '<dialog class="fpb-dialog"><div class="fpb-dialog-head"><strong>' . self::e((string) ($p['title'] ?? '')) . '</strong>'
                    . '<button type="button" class="fpb-btn fpb-btn-outline" data-fpb-modal-close>&times;</button></div>'
                    . '<div class="fpb-stack">' . self::renderBlocks(self::childBlocks($block, 0), $actions) . '</div></dialog></div>';
            case 'file':
                $actions[(string) $block['id']] = self::bindAction('file', $p, [
                    'target' => $p['target'] ?? 'route',
                    'setting' => $p['setting'] ?? '',
                    'multiple' => (bool) ($p['multiple'] ?? false),
                ]);
                $accept = ($p['accept'] ?? '') !== '' ? ' accept="' . self::e((string) $p['accept']) . '"' : '';
                $multi = !empty($p['multiple']) ? ' multiple' : '';

                return '<div class="fpb-field"' . $attr . '><label>' . self::e((string) ($p['label'] ?? 'Choose file')) . '</label>'
                    . '<input type="file" class="fpb-input" data-fpb-file' . $multi . $accept . '></div>';
        }

        return '';
    }

    /**
     * @param array<string, mixed> $p
     * @param array<string, mixed> $extra
     *
     * @return array<string, mixed>
     */
    private static function bindAction(string $type, array $p, array $extra = []): array
    {
        return array_merge([
            'type' => $type,
            'source' => $p['source'] ?? 'static',
            'route' => $p['route'] ?? '',
            'graph_id' => $p['graph_id'] ?? '',
            'field' => $p['field'] ?? '',
        ], $extra);
    }

    /**
     * @param array<string, mixed> $field
     */
    private static function formField(string $blockId, int $index, array $field): string
    {
        $id = 'fpb-' . self::e($blockId) . '-' . $index;
        $name = self::e($field['name']);
        $label = self::e($field['label'] !== '' ? $field['label'] : $field['name']);
        $required = $field['required'] ? ' required' : '';
        $placeholder = $field['placeholder'] !== '' ? ' placeholder="' . self::e($field['placeholder']) . '"' : '';

        if ($field['type'] === 'toggle') {
            return '<div class="fpb-switch-row"><label for="' . $id . '">' . $label . '</label><input type="checkbox" role="switch" class="fpb-switch" id="' . $id . '" name="' . $name . '"></div>';
        }
        if ($field['type'] === 'textarea') {
            $control = '<textarea id="' . $id . '" name="' . $name . '" class="fpb-input" rows="4"' . $placeholder . $required . '></textarea>';
        } elseif ($field['type'] === 'select') {
            $options = '';
            foreach ($field['options'] as $option) {
                $options .= '<option value="' . self::e($option) . '">' . self::e($option) . '</option>';
            }
            $control = '<select id="' . $id . '" name="' . $name . '" class="fpb-input"' . $required . '>' . $options . '</select>';
        } else {
            $control = '<input id="' . $id . '" name="' . $name . '" type="' . self::e($field['type']) . '" class="fpb-input"' . $placeholder . $required . '>';
        }

        return '<div class="fpb-field"><label for="' . $id . '">' . $label . '</label>' . $control . '</div>';
    }

    private static function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }

    private static function css(): string
    {
        return <<<'CSS'
:root{color-scheme:light;--fpb-bg:transparent;--fpb-fg:#0f172a;--fpb-muted:#64748b;--fpb-card:#ffffff;--fpb-border:#e2e8f0;--fpb-subtle:#f8fafc;--fpb-primary:#0f172a;--fpb-primary-fg:#ffffff;--fpb-info:#2563eb;--fpb-success:#16a34a;--fpb-warning:#d97706;--fpb-danger:#dc2626;--fpb-radius:12px}
html.dark{color-scheme:dark;--fpb-fg:#f1f5f9;--fpb-muted:#94a3b8;--fpb-card:#0b1220;--fpb-border:#1e293b;--fpb-subtle:#111a2c;--fpb-primary:#f8fafc;--fpb-primary-fg:#0f172a}
*{box-sizing:border-box}
html,body{margin:0;background:var(--fpb-bg);color:var(--fpb-fg);font:14px/1.55 ui-sans-serif,system-ui,-apple-system,"Segoe UI",Roboto,sans-serif}
.fpb-root{display:flex;flex-direction:column;gap:14px;padding:4px}
.fpb-page{padding:4px 2px 16px}
.fpb-stack{display:flex;flex-direction:column;gap:12px;min-width:0}
.fpb-card{background:var(--fpb-card);border:1px solid var(--fpb-border);border-radius:var(--fpb-radius);padding:16px;display:flex;flex-direction:column;gap:12px}
.fpb-section-head h2{margin:0;font-size:15px;font-weight:600}
.fpb-section-head p{margin:2px 0 0}
.fpb-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px}
@media (max-width:640px){.fpb-grid{grid-template-columns:1fr}}
.fpb-h1{margin:0;font-size:22px;font-weight:700;letter-spacing:-.01em}
.fpb-h2{margin:0;font-size:18px;font-weight:650}
.fpb-h3{margin:0;font-size:15px;font-weight:600}
.fpb-text p{margin:0 0 8px}.fpb-text p:last-child{margin:0}
.fpb-text code,.fpb-code pre{font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;font-size:12.5px}
.fpb-text code{background:var(--fpb-subtle);border:1px solid var(--fpb-border);border-radius:6px;padding:1px 5px}
.fpb-text a{color:inherit;text-decoration:underline;text-underline-offset:2px}
.fpb-muted{color:var(--fpb-muted)}.fpb-small{font-size:12px;margin:0}
.fpb-stat{background:var(--fpb-card);border:1px solid var(--fpb-border);border-radius:var(--fpb-radius);padding:14px 16px;display:flex;flex-direction:column;gap:2px}
.fpb-stat-label{font-size:12px;color:var(--fpb-muted);text-transform:uppercase;letter-spacing:.04em}
.fpb-stat-value{font-size:24px;font-weight:700;letter-spacing:-.01em}
.fpb-badges{display:flex;flex-wrap:wrap;gap:6px}
.fpb-badge{display:inline-flex;align-items:center;gap:6px;border:1px solid var(--fpb-border);border-radius:999px;padding:2px 10px;font-size:12px;font-weight:500}
.fpb-badge::before{content:"";width:6px;height:6px;border-radius:50%;background:var(--fpb-muted)}
.fpb-tone-info.fpb-badge::before{background:var(--fpb-info)}.fpb-tone-success.fpb-badge::before{background:var(--fpb-success)}.fpb-tone-warning.fpb-badge::before{background:var(--fpb-warning)}.fpb-tone-danger.fpb-badge::before{background:var(--fpb-danger)}
.fpb-table-wrap{overflow-x:auto;border:1px solid var(--fpb-border);border-radius:var(--fpb-radius);background:var(--fpb-card)}
.fpb-table-search{display:flex;gap:8px;align-items:center;padding:10px 12px;border-bottom:1px solid var(--fpb-border)}
.fpb-table-search .fpb-input{flex:1;min-width:0}
.fpb-table{width:100%;border-collapse:collapse}
.fpb-table th,.fpb-table td{text-align:left;padding:9px 12px;border-bottom:1px solid var(--fpb-border);white-space:nowrap}
.fpb-table th{font-size:12px;font-weight:600;color:var(--fpb-muted);background:var(--fpb-subtle)}
.fpb-table tr:last-child td{border-bottom:0}
.fpb-row-actions{display:flex;flex-wrap:wrap;gap:6px}
.fpb-btn-sm{padding:4px 10px;font-size:12px}
.fpb-kv{margin:0;border:1px solid var(--fpb-border);border-radius:var(--fpb-radius);background:var(--fpb-card)}
.fpb-kv-row{display:flex;justify-content:space-between;gap:16px;padding:9px 14px;border-bottom:1px solid var(--fpb-border)}
.fpb-kv-row:last-child{border-bottom:0}.fpb-kv dt{color:var(--fpb-muted)}.fpb-kv dd{margin:0;font-weight:500;text-align:right;word-break:break-word}
.fpb-alert{border:1px solid var(--fpb-border);border-left-width:3px;border-radius:var(--fpb-radius);padding:10px 14px;background:var(--fpb-subtle)}
.fpb-alert p{margin:2px 0 0}
.fpb-tone-info.fpb-alert{border-left-color:var(--fpb-info)}.fpb-tone-success.fpb-alert{border-left-color:var(--fpb-success)}.fpb-tone-warning.fpb-alert{border-left-color:var(--fpb-warning)}.fpb-tone-danger.fpb-alert{border-left-color:var(--fpb-danger)}
.fpb-divider{border:0;border-top:1px solid var(--fpb-border);margin:2px 0;width:100%}
.fpb-spacer-sm{height:8px}.fpb-spacer-md{height:20px}.fpb-spacer-lg{height:40px}
.fpb-code{margin:0;border:1px solid var(--fpb-border);border-radius:var(--fpb-radius);overflow:hidden;background:var(--fpb-subtle)}
.fpb-code figcaption{font-size:12px;color:var(--fpb-muted);padding:7px 12px;border-bottom:1px solid var(--fpb-border)}
.fpb-code pre{margin:0;padding:12px;overflow:auto;max-height:360px;white-space:pre-wrap;word-break:break-word}
.fpb-embed{width:100%;border:1px solid var(--fpb-border);border-radius:var(--fpb-radius);background:var(--fpb-card)}
.fpb-actions{display:flex;flex-wrap:wrap;gap:8px}
.fpb-btn{appearance:none;border:1px solid transparent;border-radius:8px;padding:8px 14px;font:inherit;font-weight:500;cursor:pointer;transition:opacity .15s}
.fpb-btn:disabled{opacity:.6;cursor:progress}
.fpb-btn:focus-visible,.fpb-input:focus-visible,.fpb-switch:focus-visible{outline:2px solid var(--fpb-info);outline-offset:2px}
.fpb-btn-primary{background:var(--fpb-primary);color:var(--fpb-primary-fg)}
.fpb-btn-outline{background:transparent;color:var(--fpb-fg);border-color:var(--fpb-border)}
.fpb-btn-danger{background:var(--fpb-danger);color:#fff}
.fpb-form{display:flex;flex-direction:column;gap:12px}
.fpb-field{display:flex;flex-direction:column;gap:5px}
.fpb-field label,.fpb-switch-row label{font-size:13px;font-weight:500}
.fpb-input{width:100%;font:inherit;color:var(--fpb-fg);background:var(--fpb-card);border:1px solid var(--fpb-border);border-radius:8px;padding:8px 10px}
.fpb-switch-row{display:flex;align-items:center;justify-content:space-between;gap:16px;border:1px solid var(--fpb-border);border-radius:var(--fpb-radius);padding:10px 14px;background:var(--fpb-card)}
.fpb-switch{appearance:none;width:36px;height:20px;border-radius:999px;background:var(--fpb-border);position:relative;cursor:pointer;flex:none;margin:0;transition:background .15s}
.fpb-switch::after{content:"";position:absolute;top:2px;left:2px;width:16px;height:16px;border-radius:50%;background:#fff;transition:transform .15s}
.fpb-switch:checked{background:var(--fpb-primary)}.fpb-switch:checked::after{transform:translateX(16px);background:var(--fpb-primary-fg)}
.fpb-grid-3{grid-template-columns:repeat(3,minmax(0,1fr))}
.fpb-grid-4{grid-template-columns:repeat(4,minmax(0,1fr))}
.fpb-stack-horizontal{display:flex;flex-direction:row;flex-wrap:wrap;align-items:flex-start}
.fpb-gap-sm{gap:8px}.fpb-gap-md{gap:14px}.fpb-gap-lg{gap:22px}
.fpb-tabs{display:flex;flex-direction:column;gap:12px}
.fpb-tab-list{display:flex;gap:4px;border-bottom:1px solid var(--fpb-border);padding-bottom:0}
.fpb-tab{background:transparent;border:0;border-bottom:2px solid transparent;color:var(--fpb-muted);padding:8px 12px;cursor:pointer;font:inherit}
.fpb-tab[aria-selected="true"]{color:var(--fpb-fg);border-bottom-color:var(--fpb-primary)}
.fpb-list{list-style:none;margin:0;padding:0;display:flex;flex-direction:column;gap:8px}
.fpb-list li{border:1px solid var(--fpb-border);border-radius:10px;padding:10px 12px;background:var(--fpb-card)}
.fpb-chart{min-height:140px}
.fpb-chart-bars{display:flex;align-items:flex-end;gap:8px;height:140px}
.fpb-chart-bar{flex:1;background:var(--fpb-primary);border-radius:4px 4px 0 0;min-height:2px}
.fpb-image{display:block;max-width:100%;border-radius:12px;border:1px solid var(--fpb-border);object-fit:contain;background:var(--fpb-card)}
.fpb-image-cover{object-fit:cover}
.fpb-dialog{border:1px solid var(--fpb-border);border-radius:16px;background:var(--fpb-bg);color:var(--fpb-fg);padding:16px;max-width:min(560px,92vw)}
.fpb-dialog-head{display:flex;align-items:center;justify-content:space-between;gap:12px;margin-bottom:12px}
@media(max-width:720px){.fpb-grid,.fpb-grid-3,.fpb-grid-4,.fpb-stack-horizontal{grid-template-columns:1fr;flex-direction:column}}
CSS;
    }

    private static function runtime(): string
    {
        return <<<'JS'
(function () {
  'use strict';
  var cfgEl = document.getElementById('fpb-config');
  var cfg = {};
  try { cfg = JSON.parse(cfgEl ? cfgEl.textContent : '{}') || {}; } catch (e) { cfg = {}; }
  var preview = window.__FPB_PREVIEW__ === true;
  var fp = window.FeatherPanelPlugin || null;
  var params = new URLSearchParams(window.location.search);

  function ctx() {
    var c = {};
    try { c = (fp && fp.context && fp.context()) || {}; } catch (e) { c = {}; }
    return {
      serverUuid: c.serverUuid || params.get('serverUuid') || '',
      vdsId: c.vdsId || params.get('vdsId') || '',
      webspaceUuid: c.webspaceUuid || params.get('webspaceUuid') || ''
    };
  }
  function applyTheme(theme) {
    var dark = theme === 'dark';
    document.documentElement.classList.toggle('dark', dark);
  }
  if (preview) { applyTheme(window.__FPB_THEME__ || 'light'); }
  else if (fp) {
    try { applyTheme(fp.getTheme()); fp.onThemeChange(function (t) { applyTheme(t); }); } catch (e) {}
  } else { applyTheme(params.get('theme') || params.get('__theme') || 'light'); }

  function toast(kind, message) {
    if (!message) return;
    if (fp && fp.toast && fp.toast[kind]) { fp.toast[kind](message); return; }
    if (window.console) console.log('[' + kind + '] ' + message);
  }
  function confirmAsk(message) {
    if (!message) return Promise.resolve(true);
    if (fp && fp.confirm) return Promise.resolve(fp.confirm(message, { title: 'Please confirm' }));
    return Promise.resolve(window.confirm(message));
  }
  function fill(text) {
    var c = ctx();
    return String(text || '')
      .replace(/\{serverUuid\}/g, encodeURIComponent(c.serverUuid))
      .replace(/\{vdsId\}/g, encodeURIComponent(c.vdsId))
      .replace(/\{webspaceUuid\}/g, encodeURIComponent(c.webspaceUuid));
  }
  function routeUrl(route) {
    var id = encodeURIComponent(cfg.plugin || '');
    var path = route.path;
    if (route.area === 'admin') return '/api/admin/' + id + '/' + path;
    if (route.area === 'user') return '/api/user/' + id + '/' + path;
    if (route.area === 'server') return '/api/user/servers/' + encodeURIComponent(ctx().serverUuid) + '/addons/' + id + '/' + path;
    return '/api/addons/' + id + '/' + path;
  }
  function sample(route, cols) {
    if (cols && cols.length) {
      var names = ['Alpha', 'Bravo', 'Charlie'];
      return names.map(function (n, i) {
        var row = {};
        cols.forEach(function (c, j) { row[c.key] = j === 0 ? n : (c.key === 'id' ? i + 1 : (c.key.indexOf('status') !== -1 ? ['online', 'idle', 'offline'][i] : (i + 1) * 7 + j)); });
        return row;
      });
    }
    return { ok: true, value: 128, message: 'Preview response' };
  }
  function request(method, url, body, cols) {
    if (preview) {
      return new Promise(function (resolve) {
        setTimeout(function () { resolve({ success: true, message: 'Preview: ' + method + ' ' + url, data: sample(null, cols) }); }, 150);
      });
    }
    var opts = { method: method, credentials: 'include', headers: { Accept: 'application/json' } };
    if (body !== undefined && method !== 'GET') {
      opts.headers['Content-Type'] = 'application/json';
      opts.body = JSON.stringify(body);
    }
    return fetch(url, opts).then(function (res) {
      return res.json().catch(function () { return {}; }).then(function (json) {
        if (!res.ok || json.success === false) {
          var msg = json.error_message || json.message || ('Request failed (' + res.status + ')');
          throw new Error(msg);
        }
        return json;
      });
    });
  }
  function withQuery(url, query) {
    if (!query || typeof query !== 'object') return url;
    var qs = new URLSearchParams();
    Object.keys(query).forEach(function (key) {
      var value = query[key];
      if (value === undefined || value === null || value === '') return;
      qs.set(key, String(value));
    });
    var s = qs.toString();
    if (!s) return url;
    return url + (url.indexOf('?') >= 0 ? '&' : '?') + s;
  }
  function callRoute(routeId, body, cols, query) {
    var route = (cfg.routes || {})[routeId];
    if (!route) return Promise.reject(new Error('Unknown route: ' + routeId));
    var method = String(route.method || 'GET').toUpperCase();
    var url = routeUrl(route);
    if (method === 'GET' || method === 'HEAD') {
      var q = query;
      if (!q && body && typeof body === 'object' && !Array.isArray(body)) q = body;
      return request(method, withQuery(url, q), undefined, cols);
    }
    return request(method, withQuery(url, query), body, cols);
  }
  var tableControllers = {};
  function refreshTable(tableId, query) {
    var ctrl = tableControllers[tableId];
    if (!ctrl || typeof ctrl.reload !== 'function') return Promise.resolve();
    return ctrl.reload(query || {});
  }
  window.__fpbRefreshTable = refreshTable;
  function rowsOf(payload) {
    var data = payload && payload.data !== undefined ? payload.data : payload;
    if (Array.isArray(data)) return data;
    if (data && Array.isArray(data.rows)) return data.rows;
    if (data && Array.isArray(data.items)) return data.items;
    return data && typeof data === 'object' ? [data] : [];
  }
  function pick(obj, path) {
    if (!path) return obj;
    return String(path).split('.').reduce(function (acc, key) { return acc == null ? undefined : acc[key]; }, obj);
  }
  function fmt(value) {
    if (value === null || value === undefined) return '';
    if (typeof value === 'object') return JSON.stringify(value);
    return String(value);
  }
  function settingsRoute() { return cfg.routes && cfg.routes.__settings ? '__settings' : null; }

  var settingsCache = null;
  function loadSettings() {
    if (!settingsRoute()) return Promise.resolve({});
    if (!settingsCache) {
      settingsCache = callRoute(settingsRoute()).then(function (json) { return (json && json.data && json.data.settings) || {}; }).catch(function () { return {}; });
    }
    return settingsCache;
  }
  function saveSettings(values) {
    if (!settingsRoute()) return Promise.reject(new Error('Settings are not available here.'));
    settingsCache = null;
    return request('POST', routeUrl(cfg.routes.__settings), { settings: values });
  }

  function each(selector, fn) { Array.prototype.forEach.call(document.querySelectorAll(selector), fn); }
  var blocks = cfg.blocks || {};

  Object.keys(blocks).forEach(function (id) {
    var b = blocks[id];
    var el = document.querySelector('[data-fpb-id="' + id + '"]');
    if (!el) return;

    if (b.type === 'table') {
      var tbody = el.querySelector('[data-fpb-rows]');
      var cols = b.columns || [];
      var rowActions = Array.isArray(b.row_actions) ? b.row_actions : [];
      var searchCfg = b.search || {};
      var searchInput = el.querySelector('[data-fpb-search]');
      var lastQuery = {};
      var colSpan = Math.max(1, cols.length + (rowActions.length ? 1 : 0));
      var mapBody = function (action, row) {
        var body = {};
        var map = action.map || {};
        Object.keys(map).forEach(function (bodyKey) {
          body[bodyKey] = pick(row, map[bodyKey]);
        });
        return body;
      };
      var render = function (rows) {
        tbody.textContent = '';
        if (!rows.length) {
          var tr = document.createElement('tr'); var td = document.createElement('td');
          td.colSpan = colSpan; td.className = 'fpb-muted'; td.textContent = b.empty || 'Nothing here yet.';
          tr.appendChild(td); tbody.appendChild(tr); return;
        }
        rows.forEach(function (row) {
          var tr = document.createElement('tr');
          cols.forEach(function (col) { var td = document.createElement('td'); td.textContent = fmt(pick(row, col.key)); tr.appendChild(td); });
          if (rowActions.length) {
            var actionsTd = document.createElement('td');
            actionsTd.className = 'fpb-row-actions';
            rowActions.forEach(function (action) {
              if (!action || !action.route) return;
              var btn = document.createElement('button');
              btn.type = 'button';
              btn.className = 'fpb-btn fpb-btn-outline fpb-btn-sm';
              btn.textContent = action.label || 'Run';
              btn.addEventListener('click', function () {
                var run = function () {
                  btn.disabled = true;
                  return callRoute(action.route, mapBody(action, row), cols)
                    .then(function (json) {
                      toast('success', (json && json.message) || 'Done');
                      return reload(lastQuery);
                    })
                    .catch(function (e) { toast('error', e.message); })
                    .then(function () { btn.disabled = false; });
                };
                if (action.confirm) {
                  confirmAsk(action.confirm).then(function (ok) { if (ok) run(); });
                } else {
                  run();
                }
              });
              actionsTd.appendChild(btn);
            });
            tr.appendChild(actionsTd);
          }
          tbody.appendChild(tr);
        });
      };
      var reload = function (query) {
        lastQuery = query && typeof query === 'object' ? query : {};
        if (!b.route) { render([]); return Promise.resolve(); }
        if (searchCfg.enabled) {
          var param = searchCfg.param || 'query';
          if (searchInput && lastQuery[param] === undefined && searchInput.value) {
            lastQuery[param] = searchInput.value;
          }
          if (!lastQuery[param]) {
            render([]);
            return Promise.resolve();
          }
        }
        return callRoute(b.route, undefined, cols.length ? cols : [{ key: 'name' }], lastQuery)
          .then(function (json) { render(rowsOf(json)); })
          .catch(function (e) { render([]); toast('error', e.message); });
      };
      tableControllers[id] = { reload: reload };
      var runSearch = function () {
        if (!searchInput) return;
        var q = {};
        q[searchInput.getAttribute('data-fpb-search-param') || searchCfg.param || 'query'] = searchInput.value;
        reload(q);
      };
      if (searchInput) {
        var go = el.querySelector('[data-fpb-search-go]');
        if (go) go.addEventListener('click', runSearch);
        searchInput.addEventListener('keydown', function (ev) {
          if (ev.key === 'Enter') { ev.preventDefault(); runSearch(); }
        });
        render([]);
      } else {
        reload({});
      }
    }

    if (b.type === 'stat' || b.type === 'code') {
      callRoute(b.route).then(function (json) {
        var data = json && json.data !== undefined ? json.data : json;
        if (b.type === 'stat') { el.querySelector('[data-fpb-value]').textContent = fmt(b.field ? pick(data, b.field) : data); }
        else { el.querySelector('pre').textContent = typeof data === 'string' ? data : JSON.stringify(data, null, 2); }
      }).catch(function (e) { toast('error', e.message); });
    }

    if (b.type === 'button') {
      el.addEventListener('click', function () {
        var run = function () {
          if (b.action === 'toast') { toast('success', b.message || 'Done'); return Promise.resolve(); }
          if (b.action === 'confirm') { return confirmAsk(b.confirm || b.message || 'Are you sure?').then(function (ok) { if (ok) toast('success', b.message || 'Confirmed'); }); }
          if (b.action === 'navigate') {
            var url = fill(b.url);
            if (/^https?:\/\//i.test(url)) { window.open(url, '_blank', 'noopener'); }
            else if (fp && fp.navigate) { fp.navigate(url); }
            else { window.top.location.href = url; }
            return Promise.resolve();
          }
          if (b.action === 'console') {
            var uuid = ctx().serverUuid;
            if (!uuid && !preview) { toast('error', 'Open this from a server to send commands.'); return Promise.resolve(); }
            return request('POST', '/api/user/servers/' + encodeURIComponent(uuid || 'preview') + '/command', { command: b.command })
              .then(function () { toast('success', b.message || 'Command sent'); });
          }
          return callRoute(b.route, {}).then(function (json) {
            toast('success', b.message || (json && json.message) || 'Done');
            if (b.output) {
              var out = document.querySelector('[data-fpb-output="' + b.output + '"]');
              if (out) out.textContent = JSON.stringify(json && json.data !== undefined ? json.data : json, null, 2);
            }
          });
        };
        var ask = (b.action !== 'confirm' && b.confirm) ? confirmAsk(b.confirm) : Promise.resolve(true);
        ask.then(function (ok) {
          if (!ok) return;
          el.disabled = true;
          return run().catch(function (e) { toast('error', e.message); }).then(function () { el.disabled = false; });
        });
      });
    }

    if (b.type === 'form') {
      if (b.target === 'settings') {
        loadSettings().then(function (values) {
          (b.fields || []).forEach(function (name) {
            var input = el.querySelector('[name="' + name + '"]');
            if (!input || values[name] === undefined) return;
            if (input.type === 'checkbox') input.checked = values[name] === 'true'; else input.value = values[name];
          });
        });
      }
      el.addEventListener('submit', function (ev) {
        ev.preventDefault();
        if (!el.checkValidity()) { el.reportValidity(); return; }
        var values = {};
        (b.fields || []).forEach(function (name) {
          var input = el.querySelector('[name="' + name + '"]');
          if (!input) return;
          values[name] = input.type === 'checkbox' ? (input.checked ? 'true' : 'false') : input.value;
        });
        var submit = el.querySelector('button[type="submit"]');
        if (submit) submit.disabled = true;
        var p;
        if (b.target === 'settings') {
          p = saveSettings(values);
        } else if (b.route) {
          p = callRoute(b.route, values);
        } else if (b.refresh_table) {
          p = Promise.resolve({ message: 'Updated' });
        } else {
          p = Promise.reject(new Error('No route configured'));
        }
        p.then(function (json) {
          toast('success', (json && json.message) || 'Saved');
          if (b.refresh_table) return refreshTable(b.refresh_table, values);
        })
          .catch(function (e) { toast('error', e.message); })
          .then(function () { if (submit) submit.disabled = false; });
      });
    }

    if (b.type === 'toggle' || b.type === 'select') {
      var input = el.querySelector('input,select');
      if (b.target === 'setting') {
        loadSettings().then(function (values) {
          if (values[b.setting] === undefined) return;
          if (b.type === 'toggle') input.checked = values[b.setting] === 'true'; else input.value = values[b.setting];
        });
      }
      input.addEventListener('change', function () {
        var value = b.type === 'toggle' ? (input.checked ? 'true' : 'false') : input.value;
        var p;
        if (b.target === 'setting') { var v = {}; v[b.setting] = value; p = saveSettings(v); }
        else { p = callRoute(b.route, { value: value }); }
        p.then(function (json) { toast('success', (json && json.message) || 'Saved'); }).catch(function (e) { toast('error', e.message); });
      });
    }
  });

  if (fp && fp.ready) { try { fp.ready(); } catch (e) {} }
})();

document.querySelectorAll('.fpb-tabs').forEach(function(root){
  root.querySelectorAll('[data-fpb-tab]').forEach(function(btn){
    btn.addEventListener('click', function(){
      var id = btn.getAttribute('data-fpb-tab');
      root.querySelectorAll('[data-fpb-tab]').forEach(function(b){ b.setAttribute('aria-selected', b===btn ? 'true':'false'); });
      root.querySelectorAll('[data-fpb-tab-panel]').forEach(function(p){ p.hidden = p.getAttribute('data-fpb-tab-panel') !== id; });
    });
  });
});
document.querySelectorAll('.fpb-modal-wrap').forEach(function(root){
  var dlg = root.querySelector('dialog');
  var open = root.querySelector('[data-fpb-modal-open]');
  var close = root.querySelector('[data-fpb-modal-close]');
  if (open && dlg) open.addEventListener('click', function(){ dlg.showModal(); });
  if (close && dlg) close.addEventListener('click', function(){ dlg.close(); });
});
JS;
    }
}
