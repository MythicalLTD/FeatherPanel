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

    private static Panel Box(string title, IRenderable body, string keys, Color border) =>
        new Panel(new Rows(body, new Text(""), new Markup($"[grey]{keys}[/]")))
        {
            Width = Width,
            Header = new PanelHeader($" {title} "),
            Border = BoxBorder.Rounded,
            BorderStyle = new Style(border),
            Padding = new Padding(1, 0, 1, 0),
        };

    /// <summary>Runs a key loop inside a Live region; <paramref name="onKey"/> returns true when done.</summary>
    private static void Loop(Func<IRenderable> render, Func<ConsoleKeyInfo, bool> onKey)
    {
        Console.Write("\u001b[?25l");
        try
        {
            AnsiConsole.Live(render()).AutoClear(true).Overflow(VerticalOverflow.Visible).Start(ctx =>
            {
                ctx.Refresh(); // draw before blocking on the first key
                while (true)
                {
                    var key = Console.ReadKey(intercept: true);
                    if (key.Key == ConsoleKey.Escape) throw new PromptCancelledException();
                    if (key.Key == ConsoleKey.C && key.Modifiers.HasFlag(ConsoleModifiers.Control)) throw new PromptCancelledException();
                    var done = onKey(key);
                    ctx.UpdateTarget(render());
                    if (done) return;
                }
            });
        }
        finally
        {
            Console.Write("\u001b[?25h");
        }
    }

    private static void Answer(string title, string value) =>
        AnsiConsole.MarkupLine($"[{Theme.Hex(Theme.Good)}]✓[/] [grey]{Markup.Escape(title)}[/] [bold]{Markup.Escape(value)}[/]");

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
                rows.Add(new Markup(i == cursor
                    ? $"[{Theme.Hex(Theme.Accent)} bold]▸ {Markup.Escape(c.Label)}[/]{hint}"
                    : $"  {Markup.Escape(c.Label)}{hint}").Overflow(Overflow.Ellipsis));
            }
            if (visible.Count > top + MaxVisible) rows.Add(new Markup($"[grey]  ↓ {visible.Count - top - MaxVisible} more[/]"));
            return Box($"[bold]{Markup.Escape(title)}[/]", new Rows(rows), "↑↓ move · ⏎ choose · type to filter · esc cancel", Theme.Accent);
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
        });
        Answer(title, choices[cursor].Label);
        return choices[cursor].Value;
    }

    // ---- text ---------------------------------------------------------------------------------

    public static string Text(string title, string? fallback, Func<string, string?>? validate, bool secret, bool danger = false)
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

    // ---- confirm ------------------------------------------------------------------------------

    public static bool Confirm(string title, bool fallback)
    {
        var yes = fallback;
        IRenderable Render()
        {
            string Button(string label, bool on) => on
                ? $"[black on {Theme.Hex(Theme.Accent)}] {label} [/]"
                : $"[grey] {label} [/]";
            return Box($"[bold]{Markup.Escape(title)}[/]", new Markup($"{Button("Yes", yes)}  {Button("No", !yes)}"),
                "←→ choose · y/n · ⏎ confirm · esc cancel", Theme.Accent);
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
        });
        Answer(title, yes ? "yes" : "no");
        return yes;
    }

    public static void Pause(string message)
    {
        AnsiConsole.Markup($"[grey]{Markup.Escape(message)} …[/]");
        var key = Console.ReadKey(intercept: true);
        AnsiConsole.WriteLine();
        if (key.Key == ConsoleKey.C && key.Modifiers.HasFlag(ConsoleModifiers.Control)) throw new PromptCancelledException();
    }
}
