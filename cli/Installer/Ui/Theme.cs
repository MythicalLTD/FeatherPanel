using Spectre.Console;

namespace FeatherCli.Installer.Ui;

/// <summary>A named colour scheme: a three-stop gradient for headings and highlights, plus the accent.</summary>
public sealed record Palette(string Name, string Description, Color[] Gradient, Color Accent);

public static class Theme
{
    /// <summary>Colour schemes the TUI can switch between (F9). The first one is the default.</summary>
    public static readonly Palette[] Palettes =
    {
        new("feather", "cyan → blue → violet", new Color[] { new(34, 211, 238), new(59, 130, 246), new(139, 92, 246) }, new(56, 189, 248)),
        new("aurora", "mint → teal → sky", new Color[] { new(134, 239, 172), new(45, 212, 191), new(56, 189, 248) }, new(45, 212, 191)),
        new("sunset", "amber → pink → purple", new Color[] { new(251, 191, 36), new(244, 114, 182), new(168, 85, 247) }, new(251, 146, 60)),
        new("rose", "rose → fuchsia → indigo", new Color[] { new(251, 113, 133), new(232, 121, 249), new(129, 140, 248) }, new(244, 114, 182)),
        new("phosphor", "retro green terminal", new Color[] { new(74, 222, 128), new(34, 197, 94), new(163, 230, 53) }, new(74, 222, 128)),
        new("mono", "quiet greys", new Color[] { new(228, 228, 231), new(161, 161, 170), new(212, 212, 216) }, new(212, 212, 216)),
    };

    public static Palette Current { get; private set; } = Palettes[0];

    public static Color[] Gradient => Current.Gradient;
    public static Color Accent => Current.Accent;
    public static readonly Color Muted = new(113, 113, 122);
    public static readonly Color Good = new(34, 197, 94);
    public static readonly Color Warn = new(234, 179, 8);
    public static readonly Color Bad = new(239, 68, 68);

    /// <summary>Switches the colour scheme by name; unknown names keep the current one.</summary>
    public static bool Apply(string? name)
    {
        var p = Palettes.FirstOrDefault(x => x.Name.Equals(name?.Trim(), StringComparison.OrdinalIgnoreCase));
        if (p == null) return false;
        Current = p;
        return true;
    }

    /// <summary>The scheme after the current one, wrapping around.</summary>
    public static Palette Next() => Palettes[(Array.IndexOf(Palettes, Current) + 1) % Palettes.Length];

    /// <summary>
    /// Exact black or white, whichever reads better on <paramref name="background"/> (WCAG contrast). Named colours like
    /// "black" are remapped by terminal themes, which made highlighted text unreadable, so this returns hex.
    /// </summary>
    public static string Ink(Color background)
    {
        static double Channel(byte v)
        {
            var c = v / 255.0;
            return c <= 0.03928 ? c / 12.92 : Math.Pow((c + 0.055) / 1.055, 2.4);
        }
        var l = 0.2126 * Channel(background.R) + 0.7152 * Channel(background.G) + 0.0722 * Channel(background.B);
        // White wins on mid tones (red, purple, blue) where both pass on paper but dark text reads muddy;
        // black only on light fills (green, yellow, cyan).
        var onWhite = 1.05 / (l + 0.05);
        return onWhite >= 3.5 ? "#ffffff" : "#000000";
    }

    /// <summary>Markup for text on a solid background, with readable ink.</summary>
    public static string Fill(Color background, string escapedText, bool bold = true) =>
        $"[{(bold ? "bold " : "")}{Ink(background)} on {Hex(background)}]{escapedText}[/]";

    public static string Hex(Color c) => $"#{c.R:x2}{c.G:x2}{c.B:x2}";

    /// <summary>Colour at position t (0..1, wraps) along the brand gradient.</summary>
    public static Color At(double t)
    {
        t -= Math.Floor(t);
        // Ping-pong so the animation loops without a hard seam.
        var p = t < 0.5 ? t * 2 : (1 - t) * 2;
        var g = Gradient;
        var scaled = p * (g.Length - 1);
        var i = Math.Min((int)scaled, g.Length - 2);
        var f = scaled - i;
        var a = g[i];
        var b = g[i + 1];
        return new Color(
            (byte)(a.R + (b.R - a.R) * f),
            (byte)(a.G + (b.G - a.G) * f),
            (byte)(a.B + (b.B - a.B) * f));
    }

    /// <summary>A colour pulled toward black, for subtle fills behind text.</summary>
    public static Color Dim(Color c, double amount = 0.75) =>
        new((byte)(c.R * (1 - amount)), (byte)(c.G * (1 - amount)), (byte)(c.B * (1 - amount)));

    /// <summary>Text with a per-character gradient, shifted by phase for animation.</summary>
    public static string GradientText(string text, double phase = 0, bool bold = false)
    {
        if (text.Length == 0) return "";
        var sb = new System.Text.StringBuilder();
        for (var i = 0; i < text.Length; i++)
        {
            var ch = text[i];
            if (char.IsWhiteSpace(ch)) { sb.Append(ch); continue; }
            var c = At(phase + (double)i / Math.Max(text.Length * 2, 1));
            sb.Append('[').Append(bold ? "bold " : "").Append(Hex(c)).Append(']')
              .Append(Markup.Escape(ch.ToString())).Append("[/]");
        }
        return sb.ToString();
    }

    /// <summary>A full-width line of <paramref name="ch"/> that runs through the gradient, drifting with phase.</summary>
    public static string GradientLine(int width, double phase, char ch = '━')
    {
        var sb = new System.Text.StringBuilder();
        // Runs of 4 cells share a colour: keeps the markup small without visible banding.
        for (var i = 0; i < width; i += 4)
        {
            var n = Math.Min(4, width - i);
            sb.Append('[').Append(Hex(At(phase + (double)i / Math.Max(width, 1) / 2))).Append(']')
              .Append(ch, n).Append("[/]");
        }
        return sb.ToString();
    }

    public static bool Interactive =>
        AnsiConsole.Profile.Capabilities.Interactive && !Console.IsOutputRedirected && !Console.IsInputRedirected;

    public static readonly string[] SpinnerFrames = { "⠋", "⠙", "⠹", "⠸", "⠼", "⠴", "⠦", "⠧", "⠇", "⠏" };
}
