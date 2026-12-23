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

namespace App\Tests\Mail;

use App\App;
use App\Chat\User;
use App\Mail\MailDelivery;
use App\Plugins\PluginEvents;
use App\Chat\UserNotification;
use App\Config\ConfigInterface;
use PHPUnit\Framework\TestCase;
use App\Mail\MailTemplateCatalog;
use App\Mail\templates\ServerDeleted;
use Symfony\Component\HttpFoundation\Request;
use App\Services\Notifications\ExternalNotifier;
use App\Controllers\Admin\MailTemplatesController;

class MailDeliveryTest extends TestCase
{
    private const ADMIN_UUID = '7c1f0d52-3f0e-4c58-9a51-2f6f0f3f9b11';
    private ?string $original = null;

    protected function setUp(): void
    {
        App::getInstance(false, true, true);
        $this->original = App::getInstance(true)->getConfig()->getSetting(MailDelivery::SETTING_KEY, null);
        App::getInstance(true)->getConfig()->setSetting(MailDelivery::SETTING_KEY, null);
        if (!User::getUserByUuid(self::ADMIN_UUID)) {
            User::createUser([
                'uuid' => self::ADMIN_UUID,
                'username' => 'maildeliveryadmin',
                'first_name' => 'Mail',
                'last_name' => 'Delivery',
                'email' => 'maildelivery@example.com',
                'password' => password_hash('TestPassword123', PASSWORD_BCRYPT),
                'role_id' => 4,
                'avatar' => 'https://example.com/a.png',
                'remember_token' => bin2hex(random_bytes(16)),
            ]);
        }
    }

    protected function tearDown(): void
    {
        $admin = User::getUserByUuid(self::ADMIN_UUID);
        if ($admin) {
            User::hardDeleteUser($admin['id']);
        }
        App::getInstance(true)->getConfig()->setSetting(MailDelivery::SETTING_KEY, $this->original);
    }

    public function testEveryTemplateAndEventIsListedOnce(): void
    {
        $expected = [...array_keys(ExternalNotifier::EVENTS), MailDelivery::SERVER_INACTIVE, ...array_keys(MailTemplateCatalog::all())];
        // A shared key would make one switch control two different mails.
        $this->assertSame($expected, array_values(array_unique($expected)));
        $this->assertCount(count($expected), MailDelivery::types());
        foreach (MailDelivery::REQUIRED as $type) {
            $this->assertArrayHasKey($type, MailDelivery::types());
        }
    }

    public function testDecodeIgnoresBrokenAndRequiredEntries(): void
    {
        $this->assertSame([], MailDelivery::decode(''));
        $this->assertSame([], MailDelivery::decode('{broken'));
        $this->assertSame(['server_crashed'], MailDelivery::decode('["server_crashed","server_crashed",5,"verify_email"]'));
    }

    public function testApplyOnlyChangesGivenTypes(): void
    {
        $this->assertSame(
            ['backup_failed', 'server_crashed'],
            MailDelivery::apply(['backup_failed', 'vds_down'], ['vds_down' => true, 'server_crashed' => false, 'forgot_password' => false])
        );
    }

    public function testEndpointTurnsCrashMailsOffAndOnAgain(): void
    {
        $this->assertTrue(MailDelivery::isEnabled('server_crashed'));

        $this->assertSame(200, $this->patch(['server_crashed' => false])->getStatusCode());
        $this->assertFalse(MailDelivery::isEnabled('server_crashed'));
        $this->assertTrue(MailDelivery::isEnabled('backup_failed'));
        $this->assertTrue(MailDelivery::isEnabled('some_plugin_template'));

        $response = (new MailTemplatesController())->delivery(Request::create('/', 'GET'));
        $types = array_column(json_decode((string) $response->getContent(), true)['data']['types'], 'enabled', 'key');
        $this->assertFalse($types['server_crashed']);
        $this->assertTrue($types['ticket_replied']);

        $this->patch(['server_crashed' => true]);
        $this->assertTrue(MailDelivery::isEnabled('server_crashed'));
    }

    public function testEndpointRejectsRequiredAndUnknownTypes(): void
    {
        $this->assertSame(400, $this->patch(['server_crashed' => false, 'forgot_password' => false])->getStatusCode());
        $this->assertSame(400, $this->patch(['nope' => false])->getStatusCode());
        $this->assertSame([], MailDelivery::disabled());
    }

    public function testTurnedOffMailsNeverReachTheQueue(): void
    {
        $config = App::getInstance(true)->getConfig();
        $smtp = $config->getSetting(ConfigInterface::SMTP_ENABLED, null);
        $config->setSetting(ConfigInterface::SMTP_ENABLED, 'true');
        $subjects = [];
        // Runs right before the insert; returning false keeps the test from sending anything.
        $listener = static function (array $mail) use (&$subjects): bool {
            $subjects[] = $mail['subject'];

            return false;
        };
        PluginEvents::getInstance()->on('onMailSending', $listener);
        $user = ['uuid' => 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee', 'email' => 'ada@example.com', 'first_name' => 'Ada'];
        $send = static function () use ($user): void {
            ExternalNotifier::deliver($user, UserNotification::KIND_SERVER_CRASHED, ['server_name' => 'Survival'], '/server/x');
            ServerDeleted::send($user + ['enabled' => 'true', 'server_name' => 'Survival']);
        };

        try {
            $send();
            $this->assertCount(2, $subjects);

            MailDelivery::update(['server_crashed' => false, 'server_deleted' => false]);
            $send();
            $this->assertCount(2, $subjects);
        } finally {
            PluginEvents::getInstance()->removeListener('onMailSending', $listener);
            $config->setSetting(ConfigInterface::SMTP_ENABLED, $smtp);
        }
    }

    private function patch(array $types): \Symfony\Component\HttpFoundation\Response
    {
        $request = Request::create('/', 'PATCH', [], [], [], ['CONTENT_TYPE' => 'application/json'], (string) json_encode(['types' => $types]));
        $request->attributes->set('user', ['uuid' => self::ADMIN_UUID]);

        return (new MailTemplatesController())->updateDelivery($request);
    }
}
