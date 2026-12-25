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

    /// <summary>Called before a forced reload (after an action ran, F5): drop throttles so the page reads everything again.</summary>
    protected virtual void OnForcedRefresh() { }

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
        if (force) OnForcedRefresh();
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

/// <summary>Something that needs attention, the section where it can be fixed, and optionally the action that fixes it.</summary>
public sealed record Alert(Badge Level, string Text, string Section, TuiAction? Fix = null);

/// <summary>A rolling window of samples for sparklines; newest last.</summary>
public sealed class History(int capacity = 160)
{
    private readonly List<double> _values = new();
    public IReadOnlyList<double> Values => _values;
    public double Last => _values.Count == 0 ? 0 : _values[^1];
    public double Max => _values.Count == 0 ? 0 : _values.Max();

    public void Add(double value)
    {
        _values.Add(double.IsFinite(value) ? value : 0);
        if (_values.Count > capacity) _values.RemoveAt(0);
    }
}

/// <summary>What ran from the dashboard this session (and earlier ones, when the panel folder exists).</summary>
public sealed record ActivityEntry(DateTime At, string Section, string Action, bool Ok, bool Cancelled, TimeSpan Took);

public static class ActivityLog
{
    private static readonly List<ActivityEntry> Entries = new();
    private static bool _loaded;
    private static string FilePath => Path.Combine(InstallerPaths.PanelRoot, ".feathercli-activity");

    public static IReadOnlyList<ActivityEntry> Recent(int count)
    {
        Load();
        return Entries.AsEnumerable().Reverse().Take(count).ToList();
    }

    public static void Add(ActivityEntry e)
    {
        Load();
        Entries.Add(e);
        if (Entries.Count > 200) Entries.RemoveAt(0);
        if (!Directory.Exists(InstallerPaths.PanelRoot)) return;
        try
        {
            File.WriteAllLines(FilePath, Entries.Select(x => string.Join('\t',
                x.At.ToString("o"), Clean(x.Section), Clean(x.Action), x.Cancelled ? "cancelled" : x.Ok ? "ok" : "failed", ((long)x.Took.TotalMilliseconds).ToString())));
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
        {
            // History is a convenience; never fail an action over it.
        }
    }

    private static string Clean(string s) => s.Replace('\t', ' ').Replace('\n', ' ');

    private static void Load()
    {
        if (_loaded) return;
        _loaded = true;
        try
        {
            if (!File.Exists(FilePath)) return;
            foreach (var line in File.ReadLines(FilePath))
            {
                var f = line.Split('\t');
                if (f.Length != 5 || !DateTime.TryParse(f[0], null, System.Globalization.DateTimeStyles.RoundtripKind, out var at)) continue;
                Entries.Add(new ActivityEntry(at, f[1], f[2], f[3] == "ok", f[3] == "cancelled", TimeSpan.FromMilliseconds(long.TryParse(f[4], out var ms) ? ms : 0)));
            }
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
        {
        }
    }
}

/// <summary>Small drawing helpers shared by the pages.</summary>
public static class Draw
{
    private const string Bars = " ▁▂▃▄▅▆▇█";

    /// <summary>One-row sparkline of the newest <paramref name="width"/> samples, tinted along the theme gradient.</summary>
    public static string Spark(IReadOnlyList<double> values, int width, double max, double phase = 0) =>
        Chart(values, width, 1, max, phase)[0];

    /// <summary>
    /// A bar chart <paramref name="rows"/> cells tall (8 steps per cell), newest sample on the right.
    /// Returns one markup string per row, top row first.
    /// </summary>
    public static string[] Chart(IReadOnlyList<double> values, int width, int rows, double max, double phase = 0)
    {
        width = Math.Max(1, width);
        rows = Math.Max(1, rows);
        max = max <= 0 ? 1 : max;
        // Live-Listen werden vom Hintergrund-Thread weitergeschrieben. Zaehlte man Count und
        // enumerierte danach, konnte values.Skip(...) mehr Elemente liefern als width erlaubt -
        // pad wurde negativ und new string('▁', pad) warf ArgumentOutOfRangeException(count=-1).
        // Deshalb erst einen Schnappschuss ziehen und von dem rechnen.
        var snapshot = values as double[] ?? values.ToArray();
        var take = snapshot.Length <= width ? snapshot : snapshot[(snapshot.Length - width)..];
        var pad = Math.Max(0, width - take.Length);
        var result = new string[rows];
        for (var r = 0; r < rows; r++)
        {
            var level = rows - 1 - r;
            var sb = new System.Text.StringBuilder();
            sb.Append("[grey19]").Append(new string('▁', pad)).Append("[/]");
            for (var i = 0; i < take.Length; i++)
            {
                var eighths = (int)Math.Round(Math.Clamp(take[i] / max, 0, 1) * rows * 8);
                var fill = Math.Clamp(eighths - level * 8, 0, 8);
                var color = Theme.Hex(Theme.At(phase + (double)(pad + i) / width / 2));
                // An empty cell on the bottom row still gets a faint baseline so the chart has a floor.
                if (fill == 0) sb.Append(level == 0 ? "[grey19]▁[/]" : " ");
                else sb.Append('[').Append(color).Append(']').Append(Bars[fill]).Append("[/]");
            }
            result[r] = sb.ToString();
        }
        return result;
    }

    /// <summary>A key cap: the key on an accent block, e.g. for F-key bars and shortcuts.</summary>
    public static string Cap(string key, Color? color = null) =>
        Theme.Fill(color ?? Theme.Accent, $" {Markup.Escape(key)} ");

    /// <summary>A small rounded-looking label on a coloured background.</summary>
    public static string Pill(string text, Color color) =>
        Theme.Fill(color, $" {Markup.Escape(text)} ");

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
        // Empty lines still take a row so tiles side by side keep the same height.
        var body = new Rows(lines.Select(l => (IRenderable)new Markup(l.Length == 0 ? " " : l).Overflow(Overflow.Ellipsis)));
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
