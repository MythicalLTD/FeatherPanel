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

use App\Chat\Node;
use PHPUnit\Framework\TestCase;
use App\Helpers\DaemonCapabilities;
use App\Services\Wings\AllocationFirewallSync;

class AllocationFirewallSettingsTest extends TestCase
{
    public function testBackendFallsBackToAuto(): void
    {
        $this->assertSame('auto', Node::allocationFirewallBackend([]));
        $this->assertSame('auto', Node::allocationFirewallBackend(['allocation_firewall_backend' => 'ufw']));
        $this->assertSame('iptables', Node::allocationFirewallBackend(['allocation_firewall_backend' => ' IPTables ']));
    }

    public function testValidationAcceptsKnownValues(): void
    {
        $this->assertSame([], Node::validateNodeData(['allocation_firewall_enabled' => 1, 'allocation_firewall_backend' => 'iptables']));
        $this->assertSame([], Node::validateNodeData(['allocation_firewall_enabled' => false, 'allocation_firewall_backend' => 'auto']));
    }

    public function testValidationRejectsUnknownValues(): void
    {
        $errors = Node::validateNodeData(['allocation_firewall_enabled' => 'yes', 'allocation_firewall_backend' => 'firewalld']);
        $this->assertCount(2, $errors);
    }

    public function testValidationRejectsExplicitNull(): void
    {
        $this->assertCount(2, Node::validateNodeData(['allocation_firewall_enabled' => null, 'allocation_firewall_backend' => null]));
    }

    public function testSettingsChanged(): void
    {
        $off = ['allocation_firewall_enabled' => 0, 'allocation_firewall_backend' => 'auto'];
        $this->assertFalse(AllocationFirewallSync::settingsChanged($off, $off));
        $this->assertFalse(AllocationFirewallSync::settingsChanged($off, ['allocation_firewall_enabled' => '0']));
        $this->assertTrue(AllocationFirewallSync::settingsChanged($off, ['allocation_firewall_enabled' => 1, 'allocation_firewall_backend' => 'auto']));
        $this->assertTrue(AllocationFirewallSync::settingsChanged($off, ['allocation_firewall_enabled' => 0, 'allocation_firewall_backend' => 'iptables']));
    }

    public function testFeatureOnlyForFeatherWings(): void
    {
        $this->assertTrue(DaemonCapabilities::fromNode(['daemon_type' => 'featherwings'])->supports(DaemonCapabilities::FEATURE_ALLOC_FIREWALL));
        $this->assertFalse(DaemonCapabilities::fromNode(['daemon_type' => 'wings_rs'])->supports(DaemonCapabilities::FEATURE_ALLOC_FIREWALL));
    }

    public function testWingsConfigYamlCarriesToggle(): void
    {
        $node = [
            'uuid' => 'u', 'daemon_token_id' => 'id', 'daemon_token' => 'tok', 'daemonListen' => 8443, 'scheme' => 'https',
            'fqdn' => 'node.example.com', 'upload_size' => 100, 'daemonBase' => '/var/lib/featherpanel/volumes', 'daemonSFTP' => 2022,
            'daemon_type' => 'featherwings', 'allocation_firewall_enabled' => 1, 'allocation_firewall_backend' => 'iptables',
        ];
        $yaml = Node::generateWingsConfigYaml($node, 'https://panel.example.com');
        $this->assertStringContainsString("  allocation_firewall:\n    enabled: true\n    backend: iptables\n", $yaml);

        $node['daemon_type'] = 'wings_rs';
        $this->assertStringNotContainsString('allocation_firewall', Node::generateWingsConfigYaml($node, 'https://panel.example.com'));
    }
}
