using System.Text;
using Spectre.Console;
using Spectre.Console.Rendering;

namespace FeatherCli.Installer.Ui;

/// <summary>Thrown when someone presses Esc in a prompt; the caller abandons the action.</summary>
public sealed class PromptCancelledException() : OperationCanceledException("Cancelled");

/// <summary>
/// Inline, keyboard-driven prompts drawn as boxed widgets (used by <see cref="Ask"/> on a terminal).
/// They render below whatever the flow printed, so the context stays on screen, and collapse to a
/// one-line answer when done. Esc cancels the whole action.
/// </summary>
internal static class Widgets
{
    private const int MaxVisible = 10;

    private static int Width => Math.Clamp(AnsiConsole.Profile.Width - 2, 40, 96);

    private static bool Still => Environment.GetEnvironmentVariable("FEATHERCLI_NO_ANIMATION") != null;
    private static double Phase => Still ? 0 : Environment.TickCount64 / 2500.0;

    private static Panel Box(string title, IRenderable body, string keys, Color border) =>
        new Panel(new Rows(body, new Text(""), new Markup($"[grey]{keys}[/]")))
        {
            Width = Width,
            Header = new PanelHeader($" {Theme.GradientText("◆", Phase)} {title} "),
            Border = BoxBorder.Rounded,
            BorderStyle = new Style(border),
            Padding = new Padding(1, 0, 1, 0),
        };

    /// <summary>
    /// Runs a key loop inside a Live region; <paramref name="onKey"/> returns true when done.
    /// <paramref name="onMouse"/> gets clicks and wheel turns with the text of the widget line under the
    /// pointer (null when outside the widget) and that line's cells, so it can tell which button was hit.
    /// </summary>
    private static void Loop(Func<IRenderable> render, Func<ConsoleKeyInfo, bool> onKey, Func<MouseEvent, string?, bool>? onMouse = null)
    {
        Console.Write("\u001b[?25l");
        if (onMouse != null) TermInput.EnableMouse(motion: true);
        _bottom = null;
        try
        {
            AnsiConsole.Live(render()).AutoClear(true).Overflow(VerticalOverflow.Visible).Start(ctx =>
            {
                ctx.Refresh(); // draw before blocking on the first key
                while (true)
                {
                    var input = TermInput.Read();
                    bool done;
                    if (input is MouseEvent mouse)
                    {
                        // Movement comes in bursts: skip to the latest position before redrawing.
                        while (mouse.Motion && TermInput.Available)
                        {
                            var next = TermInput.Read();
                            if (next is MouseEvent { Motion: true } later) { mouse = later; continue; }
                            TermInput.PushBack(next);
                            break;
                        }
                        var hover = mouse.Motion && mouse.Button == 3;
                        if (onMouse == null || (!mouse.LeftClick && mouse.Wheel == 0 && !hover)) continue;
                        done = onMouse(mouse, LineAt(render(), mouse.Y, reuse: hover));
                    }
                    else
                    {
                        var key = (ConsoleKeyInfo)input;
                        if (TermInput.IsIgnored(key)) continue;
                        if (key.Key == ConsoleKey.Escape) throw new PromptCancelledException();
                        if (key.Key == ConsoleKey.C && key.Modifiers.HasFlag(ConsoleModifiers.Control)) throw new PromptCancelledException();
                        done = onKey(key);
                    }
                    ctx.UpdateTarget(render());
                    if (done) return;
                }
            });
        }
        finally
        {
            TermInput.DisableMouse();
            Console.Write("\u001b[?25h");
        }
    }

    /// <summary>Screen row of the widget's last line and its height when last measured; hover reuses it.</summary>
    private static (int Row, int Lines)? _bottom;

    /// <summary>
    /// Plain text of the widget line at screen row <paramref name="screenY"/>, or null if the row is outside it.
    /// With <paramref name="reuse"/> the last measured position is used while the widget keeps its height, so
    /// pointer movement does not query the terminal for every cell it crosses.
    /// </summary>
    private static string? LineAt(IRenderable widget, int screenY, bool reuse = false)
    {
        var lines = TextLines(widget, AnsiConsole.Profile.Width);
        int cursorRow;
        if (reuse && _bottom is { } b && b.Lines == lines.Count) cursorRow = b.Row;
        else
        {
            try
            {
                // Live leaves the cursor on the widget's last line.
                cursorRow = Console.GetCursorPosition().Top;
                _bottom = (cursorRow, lines.Count);
            }
            catch (IOException)
            {
                return null;
            }
        }
        var row = screenY - (cursorRow - (lines.Count - 1));
        return row >= 0 && row < lines.Count ? lines[row] : null;
    }

    /// <summary>Renders to plain text lines, the way they appear on screen.</summary>
    internal static List<string> TextLines(IRenderable renderable, int width)
    {
        var options = RenderOptions.Create(AnsiConsole.Console, AnsiConsole.Console.Profile.Capabilities);
        return Segment.SplitLines(renderable.Render(options, width), width)
            .Select(line => string.Concat(line.Where(seg => !seg.IsControlCode).Select(seg => seg.Text)))
            .ToList();
    }

    /// <summary>Screen column where <paramref name="text"/> starts in <paramref name="line"/> (wide glyphs counted as two cells).</summary>
    internal static int Column(string line, int index) => new Segment(line[..index]).CellCount();

    /// <summary>True when <paramref name="x"/> falls on <paramref name="needle"/> in the line.</summary>
    internal static bool Hit(string line, string needle, int x)
    {
        for (var i = line.IndexOf(needle, StringComparison.Ordinal); i >= 0; i = line.IndexOf(needle, i + 1, StringComparison.Ordinal))
        {
            var start = Column(line, i);
            if (x >= start && x < start + new Segment(needle).CellCount()) return true;
        }
        return false;
    }

    private static void Answer(string title, string value) =>
        AnsiConsole.MarkupLine($" [{Theme.Hex(Theme.Good)}]✓[/] [grey]{Markup.Escape(title)}[/] [bold {Theme.Hex(Theme.Accent)}]{Markup.Escape(value)}[/]");

    // ---- select -------------------------------------------------------------------------------

    public static T Select<T>(string title, IReadOnlyList<Choice<T>> choices, int start)
    {
        var filter = "";
        var cursor = Math.Clamp(start, 0, choices.Count - 1);
        var top = 0;
        List<int> Visible() => choices.Select((c, i) => (c, i))
            .Where(x => filter.Length == 0 || x.c.Label.Contains(filter, StringComparison.OrdinalIgnoreCase)
                                          || (x.c.Hint?.Contains(filter, StringComparison.OrdinalIgnoreCase) ?? false))
            .Select(x => x.i).ToList();

        IRenderable Render()
        {
            var visible = Visible();
            var pos = Math.Max(0, visible.IndexOf(cursor));
            if (pos < top) top = pos;
            if (pos >= top + MaxVisible) top = pos - MaxVisible + 1;
            var rows = new List<IRenderable>();
            if (choices.Count > 6 || filter.Length > 0)
                rows.Add(new Markup(filter.Length == 0 ? "[grey]type to filter[/]" : $"[grey]filter:[/] [bold]{Markup.Escape(filter)}[/][{Theme.Hex(Theme.Accent)}]▏[/]"));
            if (visible.Count == 0) rows.Add(new Markup("[grey]no match[/]"));
            if (top > 0) rows.Add(new Markup($"[grey]  ↑ {top} more[/]"));
            foreach (var i in visible.Skip(top).Take(MaxVisible))
            {
                var c = choices[i];
                var hint = c.Hint != null ? $" [grey]{Markup.Escape(c.Hint)}[/]" : "";
                // The current row fills like the dashboard's menus; its text keeps "▸ Label" for click matching.
                rows.Add(new Markup(i == cursor
                    ? $"{Theme.Fill(Theme.Accent, $"▸ {Markup.Escape(c.Label)} ")}{hint}"
                    : $"  {Markup.Escape(c.Label)}{hint}").Overflow(Overflow.Ellipsis));
            }
            if (visible.Count > top + MaxVisible) rows.Add(new Markup($"[grey]  ↓ {visible.Count - top - MaxVisible} more[/]"));
            return Box($"[bold]{Markup.Escape(title)}[/]", new Rows(rows), (Environment.GetEnvironmentVariable("FEATHERCLI_NO_MOUSE") != "1" ? "click or " : "") + "↑↓ move · ⏎ choose · type to filter · esc cancel", Theme.Accent);
        }

        Loop(Render, key =>
        {
            var visible = Visible();
            var pos = visible.IndexOf(cursor);
            switch (key.Key)
            {
                case ConsoleKey.UpArrow when visible.Count > 0:
                    cursor = visible[pos <= 0 ? visible.Count - 1 : pos - 1];
                    return false;
                case ConsoleKey.DownArrow when visible.Count > 0:
                    cursor = visible[pos < 0 || pos >= visible.Count - 1 ? 0 : pos + 1];
                    return false;
                case ConsoleKey.PageUp when visible.Count > 0:
                    cursor = visible[Math.Max(0, pos - MaxVisible)];
                    return false;
                case ConsoleKey.PageDown when visible.Count > 0:
                    cursor = visible[Math.Min(visible.Count - 1, Math.Max(0, pos) + MaxVisible)];
                    return false;
                case ConsoleKey.Home when visible.Count > 0:
                    cursor = visible[0];
                    return false;
                case ConsoleKey.End when visible.Count > 0:
                    cursor = visible[^1];
                    return false;
                case ConsoleKey.Enter:
                    return visible.Contains(cursor);
                case ConsoleKey.Backspace:
                    if (filter.Length > 0) filter = filter[..^1];
                    break;
                default:
                    if (!char.IsControl(key.KeyChar)) filter += key.KeyChar;
                    break;
            }
            var now = Visible();
            if (now.Count > 0 && !now.Contains(cursor)) cursor = now[0];
            top = 0;
            return false;
        }, (mouse, line) =>
        {
            var visible = Visible();
            if (visible.Count == 0) return false;
            if (mouse.Wheel != 0)
            {
                var pos = Math.Max(0, visible.IndexOf(cursor));
                cursor = visible[Math.Clamp(pos + mouse.Wheel, 0, visible.Count - 1)];
                return false;
            }
            if (line == null) return false;
            // A row reads "▸ Label hint" or "  Label hint"; the label decides which choice was hit.
            // Hovering moves the highlight; a click chooses.
            foreach (var i in visible.Skip(top).Take(MaxVisible))
            {
                var label = choices[i].Label;
                if (line.Contains($"▸ {label}") || line.Contains($"  {label}"))
                {
                    cursor = i;
                    return mouse.LeftClick;
                }
            }
            return false;
        });
        Answer(title, choices[cursor].Label);
        return choices[cursor].Value;
    }

    // ---- text ---------------------------------------------------------------------------------

    /// <param name="live">Optional extra line drawn under the field from the current value (a strength meter, a preview).</param>
    public static string Text(string title, string? fallback, Func<string, string?>? validate, bool secret, bool danger = false,
        Func<string, string?>? live = null)
    {
        var value = new StringBuilder();
        var caret = 0;
        string? error = null;
        var accent = danger ? Theme.Bad : Theme.Accent;

        IRenderable Render()
        {
            var shown = secret ? new string('•', value.Length) : value.ToString();
            var before = Markup.Escape(shown[..caret]);
            var at = caret < shown.Length ? Markup.Escape(shown[caret].ToString()) : " ";
            var after = caret < shown.Length ? Markup.Escape(shown[(caret + 1)..]) : "";
            var field = value.Length == 0 && fallback != null && !secret
                ? $"[invert] [/][grey]{Markup.Escape(fallback)}[/]"
                : $"{before}[invert]{at}[/]{after}";
            var rows = new List<IRenderable> { new Markup($"[{Theme.Hex(accent)}]›[/] {field}") };
            if (live?.Invoke(value.ToString()) is { } extra) rows.Add(new Markup(extra));
            if (error != null) rows.Add(new Markup($"[red]{Markup.Escape(error)}[/]"));
            else if (fallback != null && !secret && value.Length == 0) rows.Add(new Markup("[grey]Enter keeps the suggested value[/]"));
            return Box($"[bold]{Markup.Escape(title)}[/]", new Rows(rows),
                fallback != null && !secret ? "⏎ confirm · tab use suggestion · esc cancel" : "⏎ confirm · esc cancel", accent);
        }

        string result = "";
        Loop(Render, key =>
        {
            switch (key.Key)
            {
                case ConsoleKey.Enter:
                    var candidate = value.Length == 0 && fallback != null ? fallback : value.ToString().Trim();
                    error = validate?.Invoke(candidate);
                    if (error != null) return false;
                    result = candidate;
                    return true;
                case ConsoleKey.Tab when fallback != null && value.Length == 0 && !secret:
                    value.Append(fallback);
                    caret = value.Length;
                    break;
                case ConsoleKey.Backspace when caret > 0:
                    value.Remove(--caret, 1);
                    break;
                case ConsoleKey.Delete when caret < value.Length:
                    value.Remove(caret, 1);
                    break;
                case ConsoleKey.LeftArrow when caret > 0:
                    caret--;
                    break;
                case ConsoleKey.RightArrow when caret < value.Length:
                    caret++;
                    break;
                case ConsoleKey.Home:
                    caret = 0;
                    break;
                case ConsoleKey.End:
                    caret = value.Length;
                    break;
                case ConsoleKey.U when key.Modifiers.HasFlag(ConsoleModifiers.Control):
                    value.Clear();
                    caret = 0;
                    break;
                default:
                    if (!char.IsControl(key.KeyChar))
                    {
                        value.Insert(caret++, key.KeyChar);
                        error = null;
                    }
                    break;
            }
            return false;
        });
        Answer(title, secret ? new string('•', Math.Min(result.Length, 12)) : result);
        return result;
    }

    // ---- toggles ------------------------------------------------------------------------------

    /// <summary>A checkbox list: space or click flips a row, Enter accepts. Returns the values that are on.</summary>
    public static List<T> Toggles<T>(string title, IReadOnlyList<Choice<T>> choices, ISet<T> on)
    {
        var cursor = 0;
        var state = choices.Select(c => on.Contains(c.Value)).ToArray();
        const string done = " Done ";

        IRenderable Render()
        {
            var rows = new List<IRenderable>();
            for (var i = 0; i < choices.Count; i++)
            {
                var c = choices[i];
                var box = state[i] ? $"[{Theme.Hex(Theme.Good)}]●[/]" : "[grey]○[/]";
                var hint = c.Hint != null ? $" [grey]{Markup.Escape(c.Hint)}[/]" : "";
                rows.Add(new Markup(i == cursor
                    ? $"{box} {Theme.Fill(Theme.Accent, $" {Markup.Escape(c.Label)} ")}{hint}"
                    : $"{box}  {Markup.Escape(c.Label)} {hint}").Overflow(Overflow.Ellipsis));
            }
            rows.Add(new Text(""));
            rows.Add(new Markup(cursor == choices.Count
                ? $"{Theme.Fill(Theme.Accent, done)} [grey]{state.Count(x => x)} of {choices.Count} on[/]"
                : $"[grey on grey19]{done}[/] [grey]{state.Count(x => x)} of {choices.Count} on[/]"));
            return Box($"[bold]{Markup.Escape(title)}[/]", new Rows(rows), "click or space toggle · ↑↓ move · a all · ⏎ done · esc cancel", Theme.Accent);
        }

        Loop(Render, key =>
        {
            switch (key.Key)
            {
                case ConsoleKey.UpArrow:
                    cursor = cursor == 0 ? choices.Count : cursor - 1;
                    return false;
                case ConsoleKey.DownArrow or ConsoleKey.Tab:
                    cursor = cursor == choices.Count ? 0 : cursor + 1;
                    return false;
                case ConsoleKey.Spacebar when cursor < choices.Count:
                    state[cursor] = !state[cursor];
                    return false;
                case ConsoleKey.A:
                    var all = state.All(x => x);
                    for (var i = 0; i < state.Length; i++) state[i] = !all;
                    return false;
                case ConsoleKey.Enter:
                    return true;
            }
            return false;
        }, (mouse, line) =>
        {
            if (mouse.Wheel != 0)
            {
                cursor = Math.Clamp(cursor + mouse.Wheel, 0, choices.Count);
                return false;
            }
            if (line == null) return false;
            if (Hit(line, done, mouse.X))
            {
                cursor = choices.Count;
                return mouse.LeftClick;
            }
            for (var i = 0; i < choices.Count; i++)
            {
                if (!line.Contains($" {choices[i].Label} ")) continue;
                cursor = i;
                if (mouse.LeftClick) state[i] = !state[i];
                return false;
            }
            return false;
        });
        var picked = choices.Where((_, i) => state[i]).ToList();
        Answer(title, picked.Count == 0 ? "none" : string.Join(", ", picked.Select(c => c.Label)));
        return picked.Select(c => c.Value).ToList();
    }

    // ---- confirm ------------------------------------------------------------------------------

    public static bool Confirm(string title, bool fallback, string yesLabel = "Yes", string noLabel = "No", bool danger = false)
    {
        var yes = fallback;
        bool? hover = null;
        var accent = danger ? Theme.Bad : Theme.Accent;
        string Plain(string label) => $" {label} ";
        IRenderable Render()
        {
            string Button(string label, bool on, bool isYes) => on
                ? Theme.Fill(isYes ? accent : Theme.Muted, Markup.Escape(Plain(label)))
                : hover == isYes
                    ? $"[#ffffff on #52525b]{Markup.Escape(Plain(label))}[/]"
                    : $"[#d4d4d8 on #27272a]{Markup.Escape(Plain(label))}[/]";
            return Box($"[bold]{Markup.Escape(title)}[/]", new Markup($"{Button(yesLabel, yes, true)}   {Button(noLabel, !yes, false)}"),
                $"click a button · ←→ choose · y/n · ⏎ confirm · esc cancel", accent);
        }
        Loop(Render, key =>
        {
            switch (key.Key)
            {
                case ConsoleKey.LeftArrow or ConsoleKey.RightArrow or ConsoleKey.Tab or ConsoleKey.UpArrow or ConsoleKey.DownArrow:
                    yes = !yes;
                    return false;
                case ConsoleKey.Y:
                    yes = true;
                    return true;
                case ConsoleKey.N:
                    yes = false;
                    return true;
                case ConsoleKey.Enter:
                    return true;
            }
            return false;
        }, (mouse, line) =>
        {
            bool? over = line == null ? null : Hit(line, Plain(yesLabel), mouse.X) ? true : Hit(line, Plain(noLabel), mouse.X) ? false : null;
            if (!mouse.LeftClick)
            {
                hover = over;
                return false;
            }
            if (over is not { } choice) return false;
            yes = choice;
            return true;
        });
        Answer(title, yes ? yesLabel.ToLowerInvariant() : noLabel.ToLowerInvariant());
        return yes;
    }

    public static void Pause(string message)
    {
        AnsiConsole.Markup($"[grey]{Markup.Escape(message)} …[/]");
        TermInput.EnableMouse();
        try
        {
            while (true)
            {
                var input = TermInput.Read();
                if (input is MouseEvent m)
                {
                    if (m.LeftClick) break;
                    continue;
                }
                var key = (ConsoleKeyInfo)input;
                if (TermInput.IsIgnored(key)) continue;
                if (key.Key == ConsoleKey.C && key.Modifiers.HasFlag(ConsoleModifiers.Control)) throw new PromptCancelledException();
                break;
            }
        }
        finally
        {
            TermInput.DisableMouse();
            AnsiConsole.WriteLine();
        }
    }
}
