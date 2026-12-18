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

/**
 * Compiles a visual mail-template block list into email-client-safe HTML
 * and round-trips the block spec through an HTML comment so the editor
 * can reopen a default or builder-saved template.
 */
final class MailTemplateHtml
{
    public const SPEC_VERSION = 1;
    public const SPEC_PREFIX = 'fp-mail-builder:1:';

    /**
     * `{component:slug}` or `{{component:slug}}`, with optional whitespace.
     */
    public const COMPONENT_PATTERN = '/\{\{\s*component\s*:\s*(?P<double>[a-z][a-z0-9_]{0,63})\s*\}\}|\{\s*component\s*:\s*(?P<single>[a-z][a-z0-9_]{0,63})\s*\}/i';

    public const PAGE_BG = '#f7f7f8';
    public const CARD_BG = '#ffffff';
    public const BORDER = '#e5e7eb';
    public const TEXT = '#111827';
    public const TEXT_SECONDARY = '#4b5563';
    public const TEXT_MUTED = '#6b7280';
    public const SURFACE = '#f9fafb';
    public const SURFACE_STRONG = '#f3f4f6';

    /**
     * Accent / status colours that must not appear in compiled mail HTML.
     *
     * @var list<string>
     */
    public const ACCENT_HEXES = [
        '#7c3aed',
        '#f59e0b',
        '#ef4444',
        '#22c55e',
        '#3b82f6',
        '#fffbeb',
        '#fef2f2',
        '#f0fdf4',
        '#eff6ff',
        '#92400e',
        '#991b1b',
        '#166534',
        '#1e3a8a',
    ];

    /**
     * @param list<array<string, mixed>> $blocks
     * @param array{title?: string, preheader?: string} $options
     */
    public static function compile(array $blocks, array $options = []): string
    {
        $title = trim((string) ($options['title'] ?? '{app_name}'));
        if ($title === '') {
            $title = '{app_name}';
        }
        $preheader = trim((string) ($options['preheader'] ?? ''));
        $body = self::renderBlocks($blocks);
        $preheaderHtml = self::preheaderMarkup($preheader);

        $html = self::documentMarkup($body, $title, $preheaderHtml);

        return self::embedSpec($html, [
            'version' => self::SPEC_VERSION,
            'options' => [
                'title' => $title,
                'preheader' => $preheader,
            ],
            'blocks' => array_values($blocks),
        ]);
    }

    /**
     * Compile builder blocks as a reusable component fragment (table rows only).
     *
     * @param list<array<string, mixed>> $blocks
     */
    public static function compileFragment(array $blocks): string
    {
        return self::embedSpec(self::renderBlocks($blocks), [
            'version' => self::SPEC_VERSION,
            'options' => [
                'title' => '',
                'preheader' => '',
            ],
            'blocks' => array_values($blocks),
            'fragment' => true,
        ]);
    }

    /**
     * Wrap already-rendered table rows in the monochrome email document.
     *
     * @param array{title?: string, preheader?: string} $options
     */
    public static function wrapDocument(string $innerRows, array $options = []): string
    {
        $title = trim((string) ($options['title'] ?? '{app_name}'));
        if ($title === '') {
            $title = '{app_name}';
        }
        $preheader = trim((string) ($options['preheader'] ?? ''));

        return self::documentMarkup($innerRows, $title, self::preheaderMarkup($preheader));
    }

    public static function componentToken(string $slug): string
    {
        return '{component:' . $slug . '}';
    }

    /**
     * @return list<string>
     */
    public static function extractComponentSlugs(string $html): array
    {
        if ($html === '' || !preg_match_all(self::COMPONENT_PATTERN, $html, $matches, PREG_SET_ORDER)) {
            return [];
        }

        $slugs = [];
        foreach ($matches as $match) {
            $slug = strtolower(self::namedMatch($match));
            if ($slug !== '' && !in_array($slug, $slugs, true)) {
                $slugs[] = $slug;
            }
        }

        return $slugs;
    }

    /**
     * @return array{version: int, options: array{title?: string, preheader?: string}, blocks: list<array<string, mixed>>, fragment: bool}|null
     */
    public static function parseSpec(string $html): ?array
    {
        if (!preg_match('/<!--\s*' . preg_quote(self::SPEC_PREFIX, '/') . '([A-Za-z0-9+\/=]+)\s*-->/', $html, $match)) {
            return null;
        }

        $json = base64_decode($match[1], true);
        if (!is_string($json) || $json === '') {
            return null;
        }

        $data = json_decode($json, true);
        if (!is_array($data) || !isset($data['blocks']) || !is_array($data['blocks'])) {
            return null;
        }

        $blocks = [];
        foreach ($data['blocks'] as $block) {
            if (is_array($block) && isset($block['type']) && is_string($block['type'])) {
                $blocks[] = $block;
            }
        }

        $options = is_array($data['options'] ?? null) ? $data['options'] : [];

        return [
            'version' => (int) ($data['version'] ?? self::SPEC_VERSION),
            'options' => [
                'title' => (string) ($options['title'] ?? ''),
                'preheader' => (string) ($options['preheader'] ?? ''),
            ],
            'blocks' => $blocks,
            'fragment' => !empty($data['fragment']),
        ];
    }

    public static function hasSpec(string $html): bool
    {
        return self::parseSpec($html) !== null;
    }

    public static function stripSpec(string $html): string
    {
        $stripped = preg_replace('/<!--\s*' . preg_quote(self::SPEC_PREFIX, '/') . '[A-Za-z0-9+\/=]+\s*-->/', '', $html);

        return is_string($stripped) ? trim($stripped) : trim($html);
    }

    public static function matchesSpec(string $html): bool
    {
        $spec = self::parseSpec($html);
        if ($spec === null) {
            return false;
        }

        $compiled = !empty($spec['fragment'])
            ? self::compileFragment($spec['blocks'])
            : self::compile($spec['blocks'], $spec['options']);

        return self::stripSpec($compiled) === self::stripSpec($html);
    }

    public static function sanitizeStoredBody(string $html): string
    {
        if (self::hasSpec($html) && !self::matchesSpec($html)) {
            return self::stripSpec($html);
        }

        return $html;
    }

    /**
     * @param list<array<string, mixed>> $blocks
     */
    public static function renderBlocks(array $blocks): string
    {
        $html = '';
        foreach ($blocks as $block) {
            if (!isset($block['type']) || !is_string($block['type'])) {
                continue;
            }
            $html .= self::renderBlock($block);
        }

        return $html;
    }

    /**
     * @param array<string, mixed> $block
     */
    public static function renderBlock(array $block): string
    {
        return match ($block['type']) {
            'header' => self::headerBlock($block),
            'heading' => self::headingBlock($block),
            'text' => self::textBlock($block),
            'button' => self::buttonBlock($block),
            'info' => self::infoBlock($block),
            'code' => self::codeBlock($block),
            'alert' => self::alertBlock($block),
            'divider' => self::dividerBlock(),
            'spacer' => self::spacerBlock($block),
            'footer' => self::footerBlock($block),
            'component' => self::componentPlaceholder($block),
            default => '',
        };
    }

    /**
     * @param array<string, mixed> $match
     */
    public static function namedMatch(array $match): string
    {
        $double = trim((string) ($match['double'] ?? ''));
        if ($double !== '') {
            return $double;
        }

        return trim((string) ($match['single'] ?? ''));
    }

    /**
     * @param array<string, mixed> $spec
     */
    private static function embedSpec(string $html, array $spec): string
    {
        $json = json_encode($spec, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!is_string($json)) {
            return $html;
        }

        $comment = '<!--' . self::SPEC_PREFIX . base64_encode($json) . '-->';

        return $comment . $html;
    }

    /**
     * @param array<string, mixed> $block
     */
    private static function headerBlock(array $block): string
    {
        $align = self::align($block['align'] ?? null, 'center');
        $showLogo = !isset($block['show_logo']) || $block['show_logo'] !== false;
        $logo = $showLogo ? '{app_logo_html}' : '';

        return self::row(
            $logo
            . '<div style="font-size:20px;font-weight:700;letter-spacing:0.01em;color:' . self::TEXT . ';line-height:1.3;">{app_name}</div>',
            'padding:28px 32px 24px 32px;background-color:' . self::CARD_BG . ';border-bottom:1px solid ' . self::BORDER . ';text-align:' . $align . ';'
        );
    }

    /**
     * @param array<string, mixed> $block
     */
    private static function headingBlock(array $block): string
    {
        $text = self::inlineText((string) ($block['text'] ?? ''));
        $align = self::align($block['align'] ?? null, 'left');

        return self::row(
            '<h1 style="margin:0;font-size:22px;line-height:1.3;font-weight:700;color:' . self::TEXT . ';text-align:' . $align . ';">'
            . $text
            . '</h1>',
            'padding:28px 32px 0 32px;'
        );
    }

    /**
     * @param array<string, mixed> $block
     */
    private static function textBlock(array $block): string
    {
        $text = self::multiline((string) ($block['text'] ?? ''));
        $align = self::align($block['align'] ?? null, 'left');

        return self::row(
            '<p style="margin:0;font-size:15px;line-height:1.7;color:' . self::TEXT_SECONDARY . ';text-align:' . $align . ';">'
            . $text
            . '</p>',
            'padding:16px 32px 0 32px;'
        );
    }

    /**
     * @param array<string, mixed> $block
     */
    private static function buttonBlock(array $block): string
    {
        $label = self::inlineText((string) ($block['text'] ?? 'Open'));
        $url = trim((string) ($block['url'] ?? '{dashboard_url}'));
        if ($url === '') {
            $url = '{dashboard_url}';
        }
        $href = htmlspecialchars($url, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        return self::row(
            '<table role="presentation" cellpadding="0" cellspacing="0" border="0" align="center" style="margin:0 auto;">'
            . '<tr><td align="center" bgcolor="' . self::TEXT . '" style="border-radius:6px;background-color:' . self::TEXT . ';">'
            . '<a href="' . $href . '" target="_blank" style="display:inline-block;padding:13px 28px;font-size:15px;font-weight:600;color:#ffffff;text-decoration:none;border-radius:6px;">'
            . $label
            . '</a></td></tr></table>',
            'padding:24px 32px 8px 32px;text-align:center;'
        );
    }

    /**
     * @param array<string, mixed> $block
     */
    private static function infoBlock(array $block): string
    {
        $rows = is_array($block['rows'] ?? null) ? $block['rows'] : [];
        $inner = '';
        foreach ($rows as $index => $row) {
            if (!is_array($row)) {
                continue;
            }
            $label = self::inlineText((string) ($row['label'] ?? ''));
            $value = self::inlineText((string) ($row['value'] ?? ''));
            $border = $index === 0 ? '' : 'border-top:1px solid ' . self::BORDER . ';';
            $inner .= '<tr>'
                . '<td style="padding:10px 0;width:40%;font-size:13px;color:' . self::TEXT_MUTED . ';vertical-align:top;' . $border . '">'
                . $label
                . '</td>'
                . '<td style="padding:10px 0;font-size:14px;color:' . self::TEXT . ';font-weight:600;vertical-align:top;' . $border . '">'
                . $value
                . '</td>'
                . '</tr>';
        }

        if ($inner === '') {
            return '';
        }

        return self::row(
            '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color:' . self::SURFACE . ';border:1px solid ' . self::BORDER . ';border-radius:6px;padding:4px 16px;">'
            . $inner
            . '</table>',
            'padding:20px 32px 0 32px;'
        );
    }

    /**
     * @param array<string, mixed> $block
     */
    private static function codeBlock(array $block): string
    {
        $label = trim((string) ($block['label'] ?? ''));
        $value = self::inlineText((string) ($block['value'] ?? ''));
        $labelHtml = $label !== ''
            ? '<div style="margin:0 0 10px 0;font-size:12px;letter-spacing:0.08em;text-transform:uppercase;color:' . self::TEXT_MUTED . ';">'
            . self::inlineText($label)
            . '</div>'
            : '';

        return self::row(
            $labelHtml
            . '<div style="font-family:ui-monospace,SFMono-Regular,Menlo,Monaco,Consolas,monospace;font-size:28px;letter-spacing:0.2em;font-weight:700;color:' . self::TEXT . ';background-color:' . self::SURFACE_STRONG . ';border:1px dashed ' . self::BORDER . ';border-radius:6px;padding:16px 12px;text-align:center;">'
            . $value
            . '</div>',
            'padding:20px 32px 0 32px;text-align:center;'
        );
    }

    /**
     * @param array<string, mixed> $block
     */
    private static function alertBlock(array $block): string
    {
        $tone = (string) ($block['tone'] ?? 'info');
        $label = match ($tone) {
            'warning' => 'Warning',
            'danger' => 'Important',
            'success' => 'Notice',
            default => 'Notice',
        };
        $border = in_array($tone, ['warning', 'danger'], true) ? self::TEXT : self::TEXT_MUTED;
        $text = self::multiline((string) ($block['text'] ?? ''));

        return self::row(
            '<div style="background-color:' . self::SURFACE . ';border-left:3px solid ' . $border . ';border-radius:4px;padding:14px 16px;color:' . self::TEXT . ';font-size:14px;line-height:1.6;">'
            . '<div style="margin:0 0 6px 0;font-size:12px;font-weight:700;letter-spacing:0.04em;text-transform:uppercase;color:' . self::TEXT . ';">'
            . $label
            . '</div>'
            . $text
            . '</div>',
            'padding:20px 32px 0 32px;'
        );
    }

    private static function dividerBlock(): string
    {
        return self::row(
            '<hr style="border:none;border-top:1px solid ' . self::BORDER . ';margin:0;">',
            'padding:24px 32px 0 32px;'
        );
    }

    /**
     * @param array<string, mixed> $block
     */
    private static function spacerBlock(array $block): string
    {
        $height = (int) ($block['height'] ?? 16);
        if ($height < 4) {
            $height = 4;
        }
        if ($height > 80) {
            $height = 80;
        }

        return '<tr><td style="height:' . $height . 'px;line-height:' . $height . 'px;font-size:1px;">&nbsp;</td></tr>';
    }

    /**
     * @param array<string, mixed> $block
     */
    private static function footerBlock(array $block): string
    {
        $custom = trim((string) ($block['text'] ?? ''));
        $extra = $custom !== ''
            ? '<p style="margin:0 0 10px 0;color:' . self::TEXT_MUTED . ';font-size:13px;line-height:1.6;">' . self::multiline($custom) . '</p>'
            : '';

        return self::row(
            $extra
            . '<p style="margin:0 0 8px 0;color:' . self::TEXT_MUTED . ';font-size:13px;line-height:1.6;">This email was sent to <strong>{email}</strong>.</p>'
            . '<p style="margin:0 0 8px 0;color:' . self::TEXT_MUTED . ';font-size:13px;line-height:1.6;">&copy; {year} {app_name}. All rights reserved.</p>'
            . '<p style="margin:0;font-size:13px;line-height:1.6;"><a href="{support_url}" style="color:' . self::TEXT . ';text-decoration:underline;">Contact support</a></p>',
            'padding:28px 32px 32px 32px;background-color:' . self::CARD_BG . ';border-top:1px solid ' . self::BORDER . ';text-align:center;'
        );
    }

    /**
     * @param array<string, mixed> $block
     */
    private static function componentPlaceholder(array $block): string
    {
        $slug = strtolower(trim((string) ($block['slug'] ?? $block['key'] ?? '')));
        if ($slug === '' || !preg_match('/^[a-z][a-z0-9_]{0,63}$/', $slug)) {
            return '';
        }

        return self::componentToken($slug);
    }

    private static function preheaderMarkup(string $preheader): string
    {
        if ($preheader === '') {
            return '';
        }

        return '<div style="display:none;font-size:1px;line-height:1px;max-height:0;max-width:0;opacity:0;overflow:hidden;">'
            . self::inlineText($preheader)
            . '</div>';
    }

    private static function documentMarkup(string $innerRows, string $title, string $preheaderHtml): string
    {
        return '<!DOCTYPE html>'
            . '<html lang="en">'
            . '<head>'
            . '<meta charset="UTF-8">'
            . '<meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<meta http-equiv="X-UA-Compatible" content="IE=edge">'
            . '<title>' . self::inlineText($title) . '</title>'
            . '</head>'
            . '<body style="margin:0;padding:0;background-color:' . self::PAGE_BG . ';">'
            . $preheaderHtml
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color:' . self::PAGE_BG . ';margin:0;padding:0;width:100%;">'
            . '<tr><td align="center" style="padding:32px 16px;">'
            . '<table role="presentation" width="600" cellpadding="0" cellspacing="0" border="0" style="width:100%;max-width:600px;background-color:' . self::CARD_BG . ';border:1px solid ' . self::BORDER . ';border-radius:8px;overflow:hidden;">'
            . $innerRows
            . '</table>'
            . '</td></tr></table>'
            . '</body></html>';
    }

    private static function row(string $inner, string $tdStyle): string
    {
        return '<tr><td style="' . $tdStyle . '">' . $inner . '</td></tr>';
    }

    private static function align(mixed $value, string $default = 'left'): string
    {
        return is_string($value) && in_array($value, ['left', 'center', 'right'], true) ? $value : $default;
    }

    private static function inlineText(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private static function multiline(string $text): string
    {
        return nl2br(self::inlineText($text), false);
    }
}
