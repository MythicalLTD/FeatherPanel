using FeatherCli.Installer.Services;
using Spectre.Console;

namespace FeatherCli.Installer.Ui;

/// <summary>
/// A full-screen reader for long text: scroll with the arrows, PgUp/PgDn, Space, Home/End or the mouse wheel,
/// switch documents with ←/→ or Tab, leave with q, Esc or Enter. Remembers which documents were read to the end.
/// </summary>
public static class Pager
{
    /// <summary>True while the control center owns the alternate screen; the pager then draws inside it.</summary>
    public static bool InsideDashboard { get; set; }

    /// <summary>One document, no "read to the end" tracking (changelogs, help).</summary>
    public static void Show(LegalText doc) => Show(new[] { doc }, 0, null);

    /// <summary>
    /// Full-screen reader with tabs for <paramref name="docs"/>. When <paramref name="readToEnd"/> is given, documents
    /// scrolled to the bottom are added to it and the footer says so (the terms use this).
    /// </summary>
    public static void Show(IReadOnlyList<LegalText> docs, int start, ISet<int>? readToEnd)
    {
        if (docs.Count == 0) return;
        var current = Math.Clamp(start, 0, docs.Count - 1);
        var offsets = new int[docs.Count];
        var cache = new Dictionary<(int Doc, int Width), List<string>>();
        var alt = !InsideDashboard;
        Console.Write((alt ? "\u001b[?1049h" : "") + "\u001b[?25l\u001b[H\u001b[2J");
        TermInput.EnableMouse();
        try
        {
            var size = (W: 0, H: 0);
            while (true)
            {
                size = (Math.Max(40, Console.WindowWidth), Math.Max(12, Console.WindowHeight));
                var textWidth = Math.Min(size.W - 6, 100);
                var lines = LinesFor(current, textWidth);
                var view = size.H - 5;
                var max = Math.Max(0, lines.Count - view);
                offsets[current] = Math.Clamp(offsets[current], 0, max);
                if (offsets[current] >= max) readToEnd?.Add(current);
                Draw(docs, current, lines, offsets[current], view, size.W, readToEnd);

                // Redraw on resize while waiting for a key.
                while (!TermInput.Available)
                {
                    Thread.Sleep(50);
                    if ((Math.Max(40, Console.WindowWidth), Math.Max(12, Console.WindowHeight)) != size) break;
                }
                if (!TermInput.Available)
                {
                    Console.Write("\u001b[H\u001b[2J");
                    continue;
                }

                var input = TermInput.Read();
                var page = Math.Max(1, view - 2);
                if (input is MouseEvent m)
                {
                    if (m.Wheel != 0) offsets[current] += m.Wheel * 3;
                    continue;
                }
                var key = (ConsoleKeyInfo)input;
                if (TermInput.IsIgnored(key)) continue;
                switch (key.Key)
                {
                    case ConsoleKey.UpArrow or ConsoleKey.K: offsets[current]--; break;
                    case ConsoleKey.DownArrow or ConsoleKey.J: offsets[current]++; break;
                    case ConsoleKey.PageUp or ConsoleKey.B: offsets[current] -= page; break;
                    case ConsoleKey.PageDown or ConsoleKey.Spacebar: offsets[current] += page; break;
                    case ConsoleKey.Home or ConsoleKey.G when !key.Modifiers.HasFlag(ConsoleModifiers.Shift): offsets[current] = 0; break;
                    case ConsoleKey.End or ConsoleKey.G: offsets[current] = int.MaxValue / 2; break;
                    case ConsoleKey.RightArrow or ConsoleKey.L or ConsoleKey.Tab when !key.Modifiers.HasFlag(ConsoleModifiers.Shift):
                        current = (current + 1) % docs.Count;
                        Console.Write("\u001b[H\u001b[2J");
                        break;
                    case ConsoleKey.LeftArrow or ConsoleKey.H or ConsoleKey.Tab:
                        current = (current + docs.Count - 1) % docs.Count;
                        Console.Write("\u001b[H\u001b[2J");
                        break;
                    case >= ConsoleKey.D1 and <= ConsoleKey.D9 when key.Key - ConsoleKey.D1 < docs.Count:
                        current = key.Key - ConsoleKey.D1;
                        Console.Write("\u001b[H\u001b[2J");
                        break;
                    case ConsoleKey.Q or ConsoleKey.Escape or ConsoleKey.Enter:
                        return;
                    case ConsoleKey.C when key.Modifiers.HasFlag(ConsoleModifiers.Control):
                        return;
                }
            }
        }
        finally
        {
            TermInput.DisableMouse();
            Console.Write("\u001b[H\u001b[2J\u001b[?25h" + (alt ? "\u001b[?1049l" : ""));
        }

        List<string> LinesFor(int doc, int width)
        {
            if (cache.TryGetValue((doc, width), out var hit)) return hit;
            var d = docs[doc];
            var lines = d.Error != null
                ? new List<string>
                {
                    $"[{Theme.Hex(Theme.Warn)}]Couldn't load this document ({Markup.Escape(d.Error)}).[/]", "",
                    "Read it in your browser:", $"[link={d.Url}][underline]{Markup.Escape(d.Url)}[/][/]",
                }
                : MarkdownText.Render(d.Body, width, d.Markdown);
            cache[(doc, width)] = lines;
            return lines;
        }
    }

    private static void Draw(IReadOnlyList<LegalText> docs, int current, List<string> lines, int offset, int view, int width, ISet<int>? read)
    {
        var d = docs[current];
        var max = Math.Max(0, lines.Count - view);
        var pct = max == 0 ? 100 : (int)(100.0 * offset / max);

        // Row 1: tabs for every document, the current one filled.
        var tabs = string.Join(" ", docs.Select((x, i) =>
        {
            var label = $" {i + 1} {Short(x.Title)}{(read?.Contains(i) == true ? " ✓" : "")} ";
            return i == current ? Theme.Fill(Theme.Accent, Markup.Escape(label)) : $"[grey]{Markup.Escape(label)}[/]";
        }));
        At(1, $" {Theme.GradientText("◆", 0)} {tabs}");

        // Row 2: title, subtitle and position.
        var right = $"{pct,3}%  {Math.Min(lines.Count, offset + 1)}–{Math.Min(lines.Count, offset + view)} of {lines.Count}";
        var head = $"{d.Title}{(d.Subtitle != null ? " · " + d.Subtitle : "")}";
        head = Clip(head, Math.Max(10, width - right.Length - 6));
        At(2, $"  [bold]{Markup.Escape(head)}[/]{new string(' ', Math.Max(1, width - 4 - head.Length - right.Length))}[grey]{right}[/]");
        At(3, $"[{Theme.Hex(Theme.Dim(Theme.Accent, 0.45))}]{new string('─', width)}[/]");

        // Body and a scrollbar on the right edge.
        var thumb = lines.Count <= view ? view : Math.Max(1, view * view / lines.Count);
        var thumbAt = max == 0 ? 0 : (int)Math.Round((double)offset / max * (view - thumb));
        for (var r = 0; r < view; r++)
        {
            var i = offset + r;
            At(4 + r, i < lines.Count ? "   " + lines[i] : "");
            Console.Write($"\u001b[{4 + r};{width}H");
            AnsiConsole.Markup(lines.Count <= view ? " " : r >= thumbAt && r < thumbAt + thumb ? $"[{Theme.Hex(Theme.Accent)}]┃[/]" : "[grey23]│[/]");
        }

        // Footer: keys, and whether this one has been read to the end.
        var done = read == null ? "" : read.Contains(current) ? $"[{Theme.Hex(Theme.Good)}]✓ read to the end[/]" : "[grey]scroll to the end to mark it read[/]";
        At(view + 4, $"[{Theme.Hex(Theme.Dim(Theme.Accent, 0.45))}]{new string('─', width)}[/]");
        var keys = width >= 110
            ? $" {Key("↑↓")} scroll  {Key("PgUp PgDn")} page  {Key("Home End")}  {(docs.Count > 1 ? $"{Key("←→")} document  " : "")}{Key("q")} back   {done}"
            : $" {Key("↑↓ PgUp PgDn")}  {Key("←→")} doc  {Key("q")} back  {done}";
        At(view + 5, Markup.Remove(keys).Length < width ? keys : $" {Key("↑↓ ←→ q")}");
    }

    private static string Key(string k) => $"[bold]{Markup.Escape(k)}[/]";

    private static void At(int row, string markup)
    {
        Console.Write($"\u001b[{row};1H\u001b[2K");
        AnsiConsole.Markup(markup);
    }

    private static string Short(string title) => title switch
    {
        _ when title.StartsWith("Terms", StringComparison.OrdinalIgnoreCase) => "Terms",
        _ when title.StartsWith("Privacy", StringComparison.OrdinalIgnoreCase) => "Privacy",
        _ when title.Contains("License Agreement", StringComparison.OrdinalIgnoreCase) || title.StartsWith("End User", StringComparison.OrdinalIgnoreCase) => "EULA",
        _ when title.Contains("License", StringComparison.OrdinalIgnoreCase) => "License",
        _ => title.Length > 14 ? title[..13] + "…" : title,
    };

    private static string Clip(string s, int width) => s.Length <= width ? s : s[..Math.Max(1, width - 1)] + "…";
}
