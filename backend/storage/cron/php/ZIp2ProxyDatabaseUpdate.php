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

namespace App\Cron;

use App\App;
use App\Config\ConfigInterface;
use App\Cli\Utils\MinecraftColorCodeSupport;
use App\Services\VpnDetection\Ip2ProxyDatabaseUpdater;

/**
 * ZIp2ProxyDatabaseUpdate - downloads the offline IP2Proxy database once a day when an automatic
 * download is selected. The updater keeps its own schedule: Cron would retry failures every minute.
 */
class ZIp2ProxyDatabaseUpdate implements TimeTask
{
    public function run()
    {
        $app = App::getInstance(false, true);
        try {
            $config = $app->getConfig();
            $database = (string) $config->getSetting(ConfigInterface::VPN_DETECTION_IP2PROXY_DOWNLOAD, Ip2ProxyDatabaseUpdater::OFF);
            $token = trim((string) $config->getSetting(ConfigInterface::VPN_DETECTION_IP2PROXY_TOKEN, ''));
            if ($token === '' || !in_array($database, Ip2ProxyDatabaseUpdater::DATABASES, true)) {
                return;
            }

            $updater = new Ip2ProxyDatabaseUpdater();
            if (!$updater->isDue($token, $database) && getenv('FP_CRON_FORCE') !== '1') {
                return;
            }

            $error = $updater->update($token, $database);
            if ($error !== null) {
                $app->getLogger()->error('IP2Proxy database update failed: ' . $error);
            }
            MinecraftColorCodeSupport::sendOutputWithNewLine('&7IP2Proxy database &d' . $database . '&7: ' . ($error === null ? '&aupdated' : '&c' . $error));
        } catch (\Throwable $e) {
            $app->getLogger()->error('Failed to process Ip2ProxyDatabaseUpdate: ' . $e->getMessage());
        }
    }
}
