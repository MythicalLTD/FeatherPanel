using Spectre.Console;

namespace FeatherCli.Installer.Ui;

public static class Theme
{
    // Brand gradient: cyan -> blue -> violet.
    public static readonly Color[] Gradient =
    {
        new(34, 211, 238),
        new(59, 130, 246),
        new(139, 92, 246),
    };

    public static readonly Color Accent = new(56, 189, 248);
    public static readonly Color Muted = new(113, 113, 122);
    public static readonly Color Good = new(34, 197, 94);
    public static readonly Color Warn = new(234, 179, 8);
    public static readonly Color Bad = new(239, 68, 68);

    public static string Hex(Color c) => $"#{c.R:x2}{c.G:x2}{c.B:x2}";

    /// <summary>Colour at position t (0..1, wraps) along the brand gradient.</summary>
    public static Color At(double t)
    {
        t -= Math.Floor(t);
        // Ping-pong so the animation loops without a hard seam.
        var p = t < 0.5 ? t * 2 : (1 - t) * 2;
        var scaled = p * (Gradient.Length - 1);
        var i = Math.Min((int)scaled, Gradient.Length - 2);
        var f = scaled - i;
        var a = Gradient[i];
        var b = Gradient[i + 1];
        return new Color(
            (byte)(a.R + (b.R - a.R) * f),
            (byte)(a.G + (b.G - a.G) * f),
            (byte)(a.B + (b.B - a.B) * f));
    }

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

    public static bool Interactive =>
        AnsiConsole.Profile.Capabilities.Interactive && !Console.IsOutputRedirected && !Console.IsInputRedirected;

    public static readonly string[] SpinnerFrames = { "⠋", "⠙", "⠹", "⠸", "⠼", "⠴", "⠦", "⠧", "⠇", "⠏" };
}
