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
        $preheaderHtml = '';
        if ($preheader !== '') {
            $preheaderHtml = '<div style="display:none;font-size:1px;line-height:1px;max-height:0;max-width:0;opacity:0;overflow:hidden;">'
                . self::inlineText($preheader)
                . '</div>';
        }

        $html = '<!DOCTYPE html>'
            . '<html lang="en">'
            . '<head>'
            . '<meta charset="UTF-8">'
            . '<meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<meta http-equiv="X-UA-Compatible" content="IE=edge">'
            . '<title>' . self::inlineText($title) . '</title>'
            . '</head>'
            . '<body style="margin:0;padding:0;background-color:#f4f5f7;">'
            . $preheaderHtml
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color:#f4f5f7;margin:0;padding:0;width:100%;">'
            . '<tr><td align="center" style="padding:32px 16px;">'
            . '<table role="presentation" width="600" cellpadding="0" cellspacing="0" border="0" style="width:100%;max-width:600px;background-color:#ffffff;border:1px solid #e5e7eb;border-radius:12px;overflow:hidden;">'
            . $body
            . '</table>'
            . '</td></tr></table>'
            . '</body></html>';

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
     * @return array{version: int, options: array{title?: string, preheader?: string}, blocks: list<array<string, mixed>>}|null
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

        $compiled = self::compile($spec['blocks'], $spec['options']);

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
            default => '',
        };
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
        $align = self::align($block['align'] ?? 'center');
        $showLogo = !isset($block['show_logo']) || $block['show_logo'] !== false;
        $logo = $showLogo ? '{app_logo_html}' : '';

        return self::row(
            $logo
            . '<div style="font-size:20px;font-weight:700;letter-spacing:0.02em;color:#ffffff;line-height:1.3;">{app_name}</div>',
            'padding:28px 32px;background-color:#111827;text-align:' . $align . ';'
        );
    }

    /**
     * @param array<string, mixed> $block
     */
    private static function headingBlock(array $block): string
    {
        $text = self::inlineText((string) ($block['text'] ?? ''));
        $align = self::align($block['align'] ?? 'left');

        return self::row(
            '<h1 style="margin:0;font-size:22px;line-height:1.3;font-weight:700;color:#111827;text-align:' . $align . ';">'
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
        $align = self::align($block['align'] ?? 'left');

        return self::row(
            '<p style="margin:0;font-size:15px;line-height:1.7;color:#374151;text-align:' . $align . ';">'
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
            . '<tr><td align="center" bgcolor="#7c3aed" style="border-radius:8px;background-color:#7c3aed;">'
            . '<a href="' . $href . '" target="_blank" style="display:inline-block;padding:13px 28px;font-size:15px;font-weight:600;color:#ffffff;text-decoration:none;border-radius:8px;">'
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
            $border = $index === 0 ? '' : 'border-top:1px solid #e5e7eb;';
            $inner .= '<tr>'
                . '<td style="padding:10px 0;width:40%;font-size:13px;color:#6b7280;vertical-align:top;' . $border . '">'
                . $label
                . '</td>'
                . '<td style="padding:10px 0;font-size:14px;color:#111827;font-weight:600;vertical-align:top;' . $border . '">'
                . $value
                . '</td>'
                . '</tr>';
        }

        if ($inner === '') {
            return '';
        }

        return self::row(
            '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color:#f9fafb;border:1px solid #e5e7eb;border-radius:8px;padding:4px 16px;">'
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
            ? '<div style="margin:0 0 10px 0;font-size:12px;letter-spacing:0.08em;text-transform:uppercase;color:#9ca3af;">'
            . self::inlineText($label)
            . '</div>'
            : '';

        return self::row(
            $labelHtml
            . '<div style="font-family:ui-monospace,SFMono-Regular,Menlo,Monaco,Consolas,monospace;font-size:28px;letter-spacing:0.2em;font-weight:700;color:#111827;background-color:#f3f4f6;border:1px dashed #d1d5db;border-radius:8px;padding:16px 12px;text-align:center;">'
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
        $styles = match ($tone) {
            'warning' => ['bg' => '#fffbeb', 'border' => '#f59e0b', 'text' => '#92400e'],
            'danger' => ['bg' => '#fef2f2', 'border' => '#ef4444', 'text' => '#991b1b'],
            'success' => ['bg' => '#f0fdf4', 'border' => '#22c55e', 'text' => '#166534'],
            default => ['bg' => '#eff6ff', 'border' => '#3b82f6', 'text' => '#1e3a8a'],
        };
        $text = self::multiline((string) ($block['text'] ?? ''));

        return self::row(
            '<div style="background-color:' . $styles['bg'] . ';border-left:4px solid ' . $styles['border'] . ';border-radius:6px;padding:14px 16px;color:' . $styles['text'] . ';font-size:14px;line-height:1.6;">'
            . $text
            . '</div>',
            'padding:20px 32px 0 32px;'
        );
    }

    private static function dividerBlock(): string
    {
        return self::row(
            '<hr style="border:none;border-top:1px solid #e5e7eb;margin:0;">',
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
            ? '<p style="margin:0 0 10px 0;color:#6b7280;font-size:13px;line-height:1.6;">' . self::multiline($custom) . '</p>'
            : '';

        return self::row(
            $extra
            . '<p style="margin:0 0 8px 0;color:#6b7280;font-size:13px;line-height:1.6;">This email was sent to <strong>{email}</strong>.</p>'
            . '<p style="margin:0 0 8px 0;color:#6b7280;font-size:13px;line-height:1.6;">&copy; {year} {app_name}. All rights reserved.</p>'
            . '<p style="margin:0;font-size:13px;line-height:1.6;"><a href="{support_url}" style="color:#7c3aed;text-decoration:none;">Contact support</a></p>',
            'padding:28px 32px;background-color:#f9fafb;border-top:1px solid #e5e7eb;text-align:center;'
        );
    }

    private static function row(string $inner, string $tdStyle): string
    {
        return '<tr><td style="' . $tdStyle . '">' . $inner . '</td></tr>';
    }

    private static function align(mixed $value): string
    {
        $align = is_string($value) ? $value : 'left';

        return in_array($align, ['left', 'center', 'right'], true) ? $align : 'left';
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
