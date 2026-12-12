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

use App\App;
use App\Chat\MailList;
use App\Chat\MailQueue;
use App\Chat\MailTemplate;
use App\Config\ConfigInterface;

/**
 * Shared rendering, global placeholders, and queueing for mail templates.
 */
final class MailTemplateSupport
{
    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $extra
     *
     * @return array<string, mixed>
     */
    public static function values(array $data, array $extra = []): array
    {
        $globals = self::globalValues($data);
        $merged = array_merge($globals, $extra);
        foreach ($data as $key => $value) {
            if (!array_key_exists($key, $merged)) {
                $merged[$key] = $value;
            }
        }

        $appUrl = rtrim((string) ($merged['app_url'] ?? ''), '/');
        if ($appUrl !== '') {
            $merged['app_url'] = $appUrl;
            if (($merged['dashboard_url'] ?? '') === '') {
                $merged['dashboard_url'] = self::joinUrl($appUrl, 'dashboard');
            }
            if (($merged['support_url'] ?? '') === '' && ($merged['app_support_url'] ?? '') !== '') {
                $merged['support_url'] = (string) $merged['app_support_url'];
            }
        }

        foreach (['app_url', 'dashboard_url', 'support_url', 'app_support_url', 'panel_url', 'server_url', 'action_url'] as $urlKey) {
            if (isset($merged[$urlKey]) && is_string($merged[$urlKey]) && $merged[$urlKey] !== '') {
                $merged[$urlKey] = self::normalizeUrl($merged[$urlKey]);
            }
        }

        if (($merged['app_logo_html'] ?? '') === '') {
            $merged['app_logo_html'] = self::logoHtml(
                (string) ($merged['app_logo'] ?? ''),
                (string) ($merged['app_name'] ?? 'WorkBestGames')
            );
        }

        foreach (MailTemplateCatalog::globalPlaceholders() as $placeholder) {
            $key = $placeholder['key'];
            if (!array_key_exists($key, $merged)) {
                $merged[$key] = '';
            }
        }

        return $merged;
    }

    /**
     * Values taken from the current panel settings, then overlaid with $data.
     *
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    public static function globalValues(array $data = []): array
    {
        $settings = self::settings();
        $appName = self::pick($data, 'app_name', $settings['app_name']);
        $appUrl = rtrim(self::pick($data, 'app_url', $settings['app_url']), '/');
        $support = self::pick($data, 'support_url', self::pick($data, 'app_support_url', $settings['support_url']));
        $logo = self::pick($data, 'app_logo', $settings['app_logo']);

        return [
            'app_name' => $appName,
            'app_url' => $appUrl,
            'app_support_url' => $support,
            'support_url' => $support,
            'dashboard_url' => self::pick($data, 'dashboard_url', $appUrl !== '' ? self::joinUrl($appUrl, 'dashboard') : ''),
            'app_logo' => $logo,
            'app_logo_html' => self::logoHtml($logo, $appName),
            'year' => self::pick($data, 'year', (string) date('Y')),
            'current_date' => self::pick($data, 'current_date', date('Y-m-d')),
            'current_time' => self::pick($data, 'current_time', date('H:i')),
            'first_name' => self::pick($data, 'first_name', ''),
            'last_name' => self::pick($data, 'last_name', ''),
            'email' => self::pick($data, 'email', ''),
            'username' => self::pick($data, 'username', ''),
        ];
    }

    public static function joinUrl(string $base, string $path = ''): string
    {
        $base = rtrim(trim($base), '/');
        $path = ltrim($path, '/');
        if ($base === '') {
            return $path === '' ? '' : '/' . $path;
        }

        return $path === '' ? $base : $base . '/' . $path;
    }

    public static function normalizeUrl(string $url): string
    {
        $url = trim($url);
        if ($url === '') {
            return '';
        }
        if (!preg_match('~^(https?://)([^?#]*)(.*)$~i', $url, $match)) {
            return $url;
        }

        return $match[1] . preg_replace('#/+#', '/', $match[2]) . $match[3];
    }

    public static function serverUrl(string $appUrl, ?string $uuidShort = null): string
    {
        $short = trim((string) $uuidShort);

        return $short !== ''
            ? self::joinUrl($appUrl, 'server/' . rawurlencode($short))
            : self::joinUrl($appUrl, 'dashboard');
    }

    public static function logoHtml(string $url, string $appName): string
    {
        $url = trim($url);
        if ($url === '' || !preg_match('#^https?://#i', $url)) {
            return '';
        }

        $safeUrl = htmlspecialchars($url, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $safeAlt = htmlspecialchars($appName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        return '<img src="' . $safeUrl . '" alt="' . $safeAlt . '" width="140" style="max-height:40px;max-width:180px;height:auto;display:block;margin:0 auto 12px auto;border:0;">';
    }

    /**
     * @param array<string, mixed> $data
     * @param list<string> $extraRawKeys
     */
    public static function parseHtml(string $name, string $template, array $data, array $extraRawKeys = []): string
    {
        $raw = array_values(array_unique(array_merge(MailTemplateCatalog::rawHtmlKeys($name), $extraRawKeys)));
        $template = MailTemplateComponents::expand($template, false);

        return MailTemplateRenderer::renderHtml($template, $data, $raw);
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $extra
     */
    public static function renderBody(string $name, array $data, array $extra = []): string
    {
        $row = MailTemplate::getByName($name);
        $body = is_array($row) ? (string) ($row['body'] ?? '') : '';
        if ($body === '') {
            return '';
        }

        return self::parseHtml($name, $body, self::values($data, $extra));
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $extra
     */
    public static function renderSubject(string $name, array $data, array $extra = [], string $fallback = ''): string
    {
        $row = MailTemplate::getByName($name);
        $subject = is_array($row) ? (string) ($row['subject'] ?? '') : '';
        if ($subject === '') {
            $subject = $fallback;
        }
        if ($subject === '') {
            return '';
        }

        return MailTemplateRenderer::renderText($subject, self::values($data, $extra), MailTemplateCatalog::rawHtmlKeys($name));
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $extra
     * @param array{hide_in_panel?: bool, fallback_subject?: string, required?: list<string>} $options
     */
    public static function queue(string $name, array $data, array $extra = [], array $options = []): void
    {
        if (($data['enabled'] ?? null) === 'false') {
            return;
        }

        $uuid = (string) ($data['uuid'] ?? '');
        $email = (string) ($data['email'] ?? '');
        if ($uuid === '' || $email === '') {
            return;
        }

        foreach ($options['required'] ?? [] as $key) {
            $source = array_key_exists($key, $extra) ? $extra[$key] : ($data[$key] ?? null);
            if ($source === null || (is_string($source) && trim($source) === '')) {
                return;
            }
        }

        $subject = self::renderSubject($name, $data, $extra, (string) ($options['fallback_subject'] ?? $data['subject'] ?? ''));
        $body = self::renderBody($name, $data, $extra);
        if ($subject === '' || $body === '') {
            return;
        }

        if (!empty($options['hide_in_panel'])) {
            $body = MailQueue::ONE_TIME_CODE_MARKER . $body;
        }

        $id = MailQueue::create([
            'user_uuid' => $uuid,
            'subject' => $subject,
            'body' => $body,
        ]);
        if ($id === false || $id === true) {
            return;
        }

        MailList::create([
            'queue_id' => $id,
            'user_uuid' => $uuid,
        ]);
    }

    /**
     * @param array<string, mixed> $values
     * @param list<string> $rawHtmlKeys
     * @param list<string> $knownKeys
     *
     * @return array{subject: string, html: string, text: string, placeholders: list<string>, unknown: list<string>, missing: list<string>, missing_components: list<string>, component_cycles: list<string>}
     */
    public static function preview(string $subject, string $body, array $values, array $rawHtmlKeys = [], array $knownKeys = [], bool $forPreview = true): array
    {
        $missingComponents = [];
        $cycles = [];
        $expanded = MailTemplateComponents::expand($body, $forPreview, [], $missingComponents, $cycles);
        $renderedSubject = MailTemplateRenderer::renderText($subject, $values, $rawHtmlKeys);
        $renderedHtml = MailTemplateRenderer::renderHtml($expanded, $values, $rawHtmlKeys);
        $analysis = MailTemplateRenderer::analyze($subject . "\n" . $expanded, $values, $knownKeys);

        return [
            'subject' => $renderedSubject,
            'html' => $renderedHtml,
            'text' => MailTemplateRenderer::renderText($expanded, $values, $rawHtmlKeys),
            'placeholders' => $analysis['placeholders'],
            'unknown' => $analysis['unknown'],
            'missing' => $analysis['missing'],
            'missing_components' => array_values(array_unique($missingComponents)),
            'component_cycles' => array_values(array_unique($cycles)),
        ];
    }

    /**
     * Fill a subject/body with global and user fields, for mass or test mail.
     *
     * @param array<string, mixed> $user
     * @param array<string, mixed> $extra
     *
     * @return array{subject: string, body: string, unknown: list<string>}
     */
    public static function personalize(string $subject, string $body, array $user = [], array $extra = []): array
    {
        $values = self::values($user, $extra);
        $known = array_keys($values);
        $preview = self::preview($subject, $body, $values, MailTemplateCatalog::rawHtmlKeys((string) ($extra['template_name'] ?? '')), $known, false);

        return [
            'subject' => $preview['subject'],
            'body' => $preview['html'],
            'unknown' => $preview['unknown'],
        ];
    }

    /**
     * @return array{app_name: string, app_url: string, support_url: string, app_logo: string}
     */
    private static function settings(): array
    {
        $defaults = [
            'app_name' => 'WorkBestGames',
            'app_url' => '',
            'support_url' => '',
            'app_logo' => '',
        ];

        try {
            $config = App::getInstance(true)->getConfig();
            $logoWhite = trim((string) $config->getSetting(ConfigInterface::APP_LOGO_WHITE, ''));
            $logoDark = trim((string) $config->getSetting(ConfigInterface::APP_LOGO_DARK, ''));

            $appUrl = rtrim((string) $config->getSetting(ConfigInterface::APP_URL, ''), '/');
            $logo = $logoWhite !== '' ? $logoWhite : $logoDark;
            // Mail clients need absolute URLs: resolve panel-relative logos (e.g. /images/...) against the app URL.
            if (str_starts_with($logo, '/') && !str_starts_with($logo, '//') && $appUrl !== '') {
                $logo = $appUrl . $logo;
            }

            return [
                'app_name' => (string) $config->getSetting(ConfigInterface::APP_NAME, 'WorkBestGames'),
                'app_url' => $appUrl,
                'support_url' => (string) $config->getSetting(ConfigInterface::APP_SUPPORT_URL, ''),
                'app_logo' => $logo,
            ];
        } catch (\Throwable) {
            return $defaults;
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function pick(array $data, string $key, string $fallback): string
    {
        if (!array_key_exists($key, $data) || $data[$key] === null) {
            return $fallback;
        }

        return (string) $data[$key];
    }
}
