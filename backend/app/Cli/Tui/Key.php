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

namespace App\Cli\Tui;

use PhpTui\Term\Event;
use PhpTui\Term\KeyModifiers;
use PhpTui\Term\Event\CharKeyEvent;
use PhpTui\Term\Event\CodedKeyEvent;

/**
 * One key press: a printable character, or a name such as `enter` or `ctrl+s`.
 */
final class Key
{
    private function __construct(public readonly string $name, public readonly ?string $char)
    {
    }

    public static function fromEvent(Event $event): ?self
    {
        if ($event instanceof CharKeyEvent) {
            return ($event->modifiers & KeyModifiers::CONTROL) !== 0
                ? new self('ctrl+' . strtolower($event->char), null)
                : self::char($event->char);
        }
        if ($event instanceof CodedKeyEvent) {
            return self::named(strtolower($event->code->name));
        }

        return null;
    }

    public static function char(string $char): self
    {
        return new self($char, $char);
    }

    public static function named(string $name): self
    {
        return new self($name, null);
    }

    public function is(string ...$names): bool
    {
        return in_array($this->name, $names, true);
    }
}
