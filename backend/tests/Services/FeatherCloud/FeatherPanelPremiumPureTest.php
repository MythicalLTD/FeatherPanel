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

namespace App\Tests\Services\FeatherCloud;

use PHPUnit\Framework\TestCase;
use App\Services\FeatherCloud\FeatherPanelPremium;

class FeatherPanelPremiumPureTest extends TestCase
{
    public function testFeatureKeysAndDefaultsAreAllFalse(): void
    {
        $defaults = FeatherPanelPremium::defaultFeatures();

        $this->assertSame(FeatherPanelPremium::FEATURE_KEYS, array_keys($defaults));
        foreach ($defaults as $enabled) {
            $this->assertFalse($enabled);
        }
        $this->assertContains('remove_branding', FeatherPanelPremium::FEATURE_KEYS);
        $this->assertContains('custom_sidebar', FeatherPanelPremium::FEATURE_KEYS);
    }

    public function testNormalizeFeaturesCastsAndIgnoresUnknownKeys(): void
    {
        $features = FeatherPanelPremium::normalizeFeatures([
            'remove_branding' => 'true',
            'rename_ai_agent' => 1,
            'custom_sidebar' => false,
            'not_a_feature' => true,
        ]);

        $this->assertTrue($features['remove_branding']);
        $this->assertTrue($features['rename_ai_agent']);
        $this->assertFalse($features['custom_sidebar']);
        $this->assertFalse($features['higher_limits']);
        $this->assertArrayNotHasKey('not_a_feature', $features);
    }

    public function testFreeClaimConstantsAndMythicBase(): void
    {
        $this->assertSame(['star', 'share'], FeatherPanelPremium::FREE_CLAIM_METHODS);
        $this->assertSame(30 * 24 * 60 * 60, FeatherPanelPremium::FREE_CLAIM_SECONDS);
        $this->assertSame(7 * 24 * 60 * 60, FeatherPanelPremium::CACHE_GRACE_SECONDS);
        $this->assertSame('https://my.mythicalsystems.org', FeatherPanelPremium::MYTHIC_APP_BASE);
    }
}
