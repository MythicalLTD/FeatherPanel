using FeatherCli.Installer.Core;
using FeatherCli.Installer.Platform;
using FeatherCli.Installer.Ui;
using Spectre.Console;
using Spectre.Console.Rendering;

namespace FeatherCli.Installer.Tui;

public enum Badge { None, Good, Warn, Bad, Busy }

/// <summary>An action on a page. Runs in normal terminal mode (prompts, step runner), then the TUI comes back.</summary>
public sealed record TuiAction(char Key, string Label, Func<Task> Run, string? Hint = null, bool Danger = false)
{
    /// <summary>Instant actions (start/stop/restart) skip the "press Enter" pause.</summary>
    public bool Quick { get; init; }
}

public sealed class AppState(SystemInfo system, InstallerOptions options, InstallerConfig config)
{
    public SystemInfo System { get; set; } = system;
    public InstallerOptions Options { get; } = options;
    public InstallerConfig Config { get; set; } = config;
}

public sealed record RenderContext(int Frame, int Width, int Height, AppState App);

public abstract class TuiPage(AppState app)
{
    protected AppState App { get; } = app;

    public abstract string Title { get; }
    public abstract string Icon { get; }
    public virtual string Subtitle => "";
    public virtual TimeSpan RefreshEvery => TimeSpan.FromSeconds(15);
    public virtual Badge Badge => Badge.None;

    public DateTime LastLoaded { get; private set; } = DateTime.MinValue;
    public bool Loaded { get; private set; }
    public string? LoadError { get; private set; }
    private Task? _loading;
    public bool IsLoading => _loading is { IsCompleted: false };

    /// <summary>Fetch whatever the page shows. Runs in the background; must not touch the console.</summary>
    protected abstract Task LoadAsync();

    public abstract IRenderable Render(RenderContext ctx);
    public abstract IReadOnlyList<TuiAction> Actions { get; }

    /// <summary>Pages with a list (backups, services) return its length; ↑↓ then moves <see cref="Selected"/>.</summary>
    public virtual int ItemCount => 0;
    public int Selected { get; set; }
    /// <summary>True while the list has keyboard focus, so the page can draw the selection brighter.</summary>
    public bool ItemsFocused { get; set; }

    /// <summary>Which list item a click on screen row <paramref name="y"/> hit, given the plain text of the frame.</summary>
    public virtual int? ItemAt(IReadOnlyList<string> lines, int y) => null;

    public void Refresh(bool force = false)
    {
        if (IsLoading) return;
        if (!force && DateTime.UtcNow - LastLoaded < RefreshEvery) return;
        LastLoaded = DateTime.UtcNow;
        _loading = Task.Run(async () =>
        {
            try
            {
                // Status probes run every few seconds; logging them would bury real install output.
                using (InstallLog.Mute()) await LoadAsync();
                LoadError = null;
            }
            catch (Exception ex)
            {
                LoadError = ex.Message;
                InstallLog.Warn($"TUI {Title}: {ex}");
            }
            finally
            {
                Loaded = true;
            }
        });
    }

    protected static IRenderable Loading(RenderContext ctx, string what = "Loading") =>
        new Markup($"[{Theme.Hex(Theme.At(ctx.Frame / 25.0))}]{Theme.SpinnerFrames[ctx.Frame % Theme.SpinnerFrames.Length]}[/] [grey]{Markup.Escape(what)}…[/]");
}

/// <summary>Small drawing helpers shared by the pages.</summary>
public static class Draw
{
    public static string Dot(Badge b, int frame) => b switch
    {
        Badge.Good => "[green]●[/]",
        Badge.Warn => "[yellow]●[/]",
        Badge.Bad => frame / 5 % 2 == 0 ? "[red]●[/]" : "[maroon]●[/]",
        Badge.Busy => $"[{Theme.Hex(Theme.At(frame / 20.0))}]{Theme.SpinnerFrames[frame % Theme.SpinnerFrames.Length]}[/]",
        _ => "[grey23]●[/]",
    };

    /// <summary>Cuts plain text to one line; Spectre wraps at spaces before it ever applies an ellipsis.</summary>
    public static string Clip(string text, int width) =>
        width <= 1 || text.Length <= width ? text : text[..(width - 1)] + "…";

    /// <summary>Horizontal gauge, green → yellow → red as it fills.</summary>
    public static string Gauge(double ratio, int width, string? label = null)
    {
        ratio = Math.Clamp(double.IsFinite(ratio) ? ratio : 0, 0, 1);
        var color = ratio > 0.9 ? Theme.Bad : ratio > 0.75 ? Theme.Warn : Theme.Good;
        var cells = ratio * width;
        var full = (int)cells;
        var partials = new[] { "", "▏", "▎", "▍", "▌", "▋", "▊", "▉" };
        var part = partials[(int)((cells - full) * 8)];
        var bar = new string('█', full) + part;
        var rest = Math.Max(0, width - full - (part.Length > 0 ? 1 : 0));
        return $"[{Theme.Hex(color)}]{bar}[/][grey19]{new string('█', rest)}[/]" + (label == null ? "" : $" {label}");
    }

    public static Grid KeyValues(params (string Key, string Value)[] rows)
    {
        var grid = new Grid().AddColumn(new GridColumn().NoWrap().PadRight(2)).AddColumn();
        foreach (var (k, v) in rows) grid.AddRow($"[grey]{Markup.Escape(k)}[/]", v);
        return grid;
    }

    public static string State(bool? ok, string yes, string no, string? unknown = null) => ok switch
    {
        true => $"[green]{Markup.Escape(yes)}[/]",
        false => $"[red]{Markup.Escape(no)}[/]",
        null => $"[grey]{Markup.Escape(unknown ?? "—")}[/]",
    };

    public static IRenderable Tile(string title, Badge badge, int frame, params string[] lines)
    {
        var body = new Rows(lines.Select(l => (IRenderable)new Markup(l).Overflow(Overflow.Ellipsis)));
        var border = badge switch { Badge.Good => Theme.Good, Badge.Warn => Theme.Warn, Badge.Bad => Theme.Bad, _ => Theme.Muted };
        return new Panel(body)
            .Header($" {Dot(badge, frame)} [bold]{Markup.Escape(title)}[/] ")
            .Border(BoxBorder.Rounded)
            .BorderStyle(new Style(border))
            .Padding(1, 0)
            .Expand();
    }

    public static string Ago(DateTime when)
    {
        var d = DateTime.Now - when;
        return d.TotalMinutes < 1 ? "just now" : d.TotalHours < 1 ? $"{(int)d.TotalMinutes}m ago" : d.TotalDays < 1 ? $"{(int)d.TotalHours}h ago" : $"{(int)d.TotalDays}d ago";
    }
}

/// <summary>Renders its child with a fixed height so a full-screen Layout never scrolls the terminal.</summary>
public sealed class FixedHeight(IRenderable inner, int height) : Renderable
{
    protected override Measurement Measure(RenderOptions options, int maxWidth) => inner.Measure(options, maxWidth);

    protected override IEnumerable<Segment> Render(RenderOptions options, int maxWidth) =>
        inner.Render(options with { Height = height }, maxWidth);
}

/// <summary>Lets content take only the height it needs inside a fixed-height Layout region.</summary>
public sealed class Unbounded(IRenderable inner) : Renderable
{
    protected override Measurement Measure(RenderOptions options, int maxWidth) => inner.Measure(options with { Height = null }, maxWidth);

    protected override IEnumerable<Segment> Render(RenderOptions options, int maxWidth) =>
        inner.Render(options with { Height = null }, maxWidth);
}

/// <summary>
/// Shows a window of the inner content starting at <see cref="Offset"/> lines. Records the total height
/// and the visible height so the app can clamp scrolling and show a "more below" hint.
/// </summary>
public sealed class Scrollable(IRenderable inner, int offset) : Renderable
{
    public int Offset { get; private set; } = offset;
    public int Total { get; private set; }
    public int Viewport { get; private set; }

    protected override Measurement Measure(RenderOptions options, int maxWidth) => inner.Measure(options with { Height = null }, maxWidth);

    protected override IEnumerable<Segment> Render(RenderOptions options, int maxWidth)
    {
        var lines = Segment.SplitLines(inner.Render(options with { Height = null }, maxWidth), maxWidth);
        Total = lines.Count;
        Viewport = options.Height ?? lines.Count;
        Offset = Math.Clamp(Offset, 0, Math.Max(0, Total - Viewport));
        var visible = lines.Skip(Offset).Take(Viewport).ToList();
        for (var i = 0; i < visible.Count; i++)
        {
            foreach (var seg in visible[i]) yield return seg;
            if (i < visible.Count - 1) yield return Segment.LineBreak;
        }
    }
}
