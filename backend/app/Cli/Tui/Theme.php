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

use App\Cli\App;
use PhpTui\Tui\Style\Style;
use PhpTui\Tui\Style\Modifier;
use PhpTui\Tui\Color\AnsiColor;

/**
 * The 16 terminal colours only, so the UI follows the user's own colour scheme.
 */
class Theme
{
    public static function text(): Style
    {
        return Style::default();
    }

    public static function accent(): Style
    {
        return self::color(AnsiColor::Cyan)->addModifier(Modifier::BOLD);
    }

    public static function border(): Style
    {
        return self::color(AnsiColor::DarkGray);
    }

    public static function muted(): Style
    {
        return self::color(AnsiColor::DarkGray);
    }

    public static function success(): Style
    {
        return self::color(AnsiColor::Green);
    }

    public static function warning(): Style
    {
        return self::color(AnsiColor::Yellow);
    }

    public static function danger(): Style
    {
        return self::color(AnsiColor::Red);
    }

    public static function selected(): Style
    {
        return self::hasColor()
            ? Style::default()->fg(AnsiColor::Black)->bg(AnsiColor::Cyan)
            : Style::default()->addModifier(Modifier::REVERSED);
    }

    private static function color(AnsiColor $color): Style
    {
        return self::hasColor() ? Style::default()->fg($color) : Style::default();
    }

    private static function hasColor(): bool
    {
        return App::$isColorEnabled && getenv('NO_COLOR') === false;
    }
}
