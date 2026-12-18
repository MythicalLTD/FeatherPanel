using FeatherCli.Core.Update;
using FeatherCli.Installer.Core;
using FeatherCli.Installer.Platform;
using FeatherCli.Installer.Tui.Pages;
using FeatherCli.Installer.Ui;
using Spectre.Console;
using Spectre.Console.Rendering;

namespace FeatherCli.Installer.Tui;

/// <summary>
/// Full-screen dashboard in a BIOS-like layout: grouped sections on the left, the page with its option menu and
/// a help pane in the middle, an F-key bar at the bottom. Overlays (help, command palette, activity) take the
/// page area. Actions drop back to the normal terminal (prompts, progress) and return here when done.
/// </summary>
public sealed class TuiApp
{
    private enum Focus { Nav, Items, Actions }
    private enum Overlay { None, Help, Palette, Activity, Alerts }
    private enum ToastKind { Info, Good, Bad }

    /// <summary>One line in the command palette: a section to open, an action to run, or an app command.</summary>
    private sealed record PaletteEntry(string Section, string Label, string? Hint, string Key, Func<TuiAction?> Invoke);

    private static readonly (ConsoleKey Key, string Cap, string Label)[] FKeys =
    {
        (ConsoleKey.F1, "F1", "Help"),
        (ConsoleKey.F2, "F2", "Search"),
        (ConsoleKey.F3, "F3", "Activity"),
        (ConsoleKey.F4, "F4", "Alerts"),
        (ConsoleKey.F5, "F5", "Refresh"),
        (ConsoleKey.F9, "F9", "Theme"),
        (ConsoleKey.F10, "F10", "Quit"),
    };

    /// <summary>Sidebar group headings, keyed by the first page title of each group.</summary>
    private static readonly Dictionary<string, string> Groups = new()
    {
        ["Overview"] = "STATUS",
        ["Panel"] = "SERVICES",
        ["Backups"] = "DATA",
        ["Settings"] = "SYSTEM",
    };

    private bool _compact;
    private int _scroll;
    private Scrollable? _content;
    /// <summary>The content drawn last frame: Total/Viewport are only known after rendering.</summary>
    private Scrollable? _drawn;

    private readonly AppState _app;
    private readonly List<TuiPage> _pages;
    private readonly OverviewPage _overview;
    private readonly bool _still = Environment.GetEnvironmentVariable("FEATHERCLI_NO_ANIMATION") != null;
    private int _page;
    private int _action;
    private Focus _focus = Focus.Nav;
    private Overlay _overlay;
    private int _helpTab, _helpScroll, _helpTotal, _helpView = 10;
    private int _frame;
    private string? _toast;
    private ToastKind _toastKind;
    private DateTime _toastUntil;
    private DateTime _escAt = DateTime.MinValue;
    private string? _publicIp;

    private string _query = "";
    private int _paletteIndex;
    private int _paletteScroll;
    private List<(PaletteEntry Entry, List<int> Hits)> _results = new();

    /// <summary>Alerts hidden with d in the F4 list, until they change or the dashboard restarts.</summary>
    private readonly HashSet<string> _dismissed = new();
    private int _alertIndex;

    /// <summary>What the pointer is over (-1 for nothing), for hover highlights.</summary>
    private int _hoverPage = -1, _hoverAction = -1;

    /// <summary>Last frame drawn and the sidebar width, for turning a click position into a target.</summary>
    private IRenderable? _lastFrame;
    private int _navWidth = 30;

    public TuiApp(AppState app)
    {
        _app = app;
        _overview = new OverviewPage(app);
        _pages = new List<TuiPage>
        {
            _overview,
            new PanelPage(app),
            new ServicesPage(app),
            new DaemonsPage(app),
            new AccessPage(app),
            new CertificatesPage(app),
            new BackupsPage(app),
            new DatabasesPage(app),
            new SettingsPage(app),
            new HealthPage(app),
            new LogsPage(app),
        };
        Theme.Apply(InstallerOptions.Env("FEATHERCLI_THEME") ?? app.Config.Get("TUI_THEME"));
    }

    public async Task RunAsync()
    {
        // Ctrl+C inside `docker compose logs -f` etc. should stop that command, not the installer.
        ConsoleCancelEventHandler keepAlive = (_, e) => e.Cancel = true;
        Console.CancelKeyPress += keepAlive;
        _ = Task.Run(async () => { using (InstallLog.Mute()) _publicIp = (await SystemInfo.DetectPublicIpsAsync()).V4; });
        Toast("Welcome · ? explains the section you're in, F2 searches everything", ToastKind.Info, 6);
        try
        {
            while (true)
            {
                var action = await RunScreenAsync();
                if (action == null) return;
                await RunActionAsync(action);
            }
        }
        finally
        {
            Console.CancelKeyPress -= keepAlive;
        }
    }

    private async Task<TuiAction?> RunScreenAsync()
    {
        TuiAction? chosen = null;
        var quit = false;
        Console.Write("\u001b[?1049h\u001b[?25l\u001b[H\u001b[2J");
        Pager.InsideDashboard = true;
        TermInput.EnableMouse(motion: true);
        try
        {
            foreach (var p in _pages) p.Refresh(force: p == Current);
            _lastFrame = Frame();
            await AnsiConsole.Live(_lastFrame)
                .AutoClear(true)
                .Overflow(VerticalOverflow.Crop)
                .Cropping(VerticalOverflowCropping.Bottom)
                .StartAsync(async ctx =>
                {
                    var lastSize = (Console.WindowWidth, Console.WindowHeight);
                    while (chosen == null && !quit)
                    {
                        // Pointer movement arrives in bursts; only the latest position matters.
                        MouseEvent? hover = null;
                        while (TermInput.Available && chosen == null && !quit)
                        {
                            var input = TermInput.Read();
                            if (input is MouseEvent { Motion: true, Wheel: 0 } motion && motion.Button == 3) hover = motion;
                            else if (input is MouseEvent { Motion: true }) continue;
                            else if (input is MouseEvent mouse) (chosen, quit) = HandleMouse(mouse);
                            else (chosen, quit) = HandleKey((ConsoleKeyInfo)input);
                        }
                        if (hover is { } h && chosen == null && !quit) Hover(h);

                        var size = (Console.WindowWidth, Console.WindowHeight);
                        if (size != lastSize)
                        {
                            Console.Write("\u001b[H\u001b[2J");
                            lastSize = size;
                        }

                        Current.Refresh();
                        if (_frame % 33 == 0) _overview.Refresh(); // keeps nav badges and sidebar meters fresh
                        _lastFrame = Frame();
                        // Live redraws relative to where it drew last ("up N lines"). If anything ever scrolls the
                        // screen by a line, every later frame would start one row lower and leave a stale header on
                        // top. Homing the cursor first anchors each frame to the top-left corner.
                        Console.Write("\u001b[H");
                        ctx.UpdateTarget(_lastFrame);
                        _frame++;
                        await Task.Delay(60);
                    }
                });
        }
        finally
        {
            TermInput.DisableMouse();
            Pager.InsideDashboard = false;
            Console.Write("\u001b[?25h\u001b[?1049l");
        }
        return chosen;
    }

    private TuiPage Current => _pages[_page];

    private double Phase(double div) => _still ? 0 : _frame / div;

    private List<Alert> ActiveAlerts => _overview.Alerts.Where(a => !_dismissed.Contains(a.Text)).ToList();

    /// <summary>The worst alert pointing at a section, for its sidebar dot.</summary>
    private Badge AlertBadge(string section)
    {
        var mine = ActiveAlerts.Where(a => a.Section == section).ToList();
        return mine.Any(a => a.Level == Badge.Bad) ? Badge.Bad : mine.Count > 0 ? Badge.Warn : Badge.None;
    }

    // ---- input -----------------------------------------------------------------------------

    private (TuiAction?, bool) HandleKey(ConsoleKeyInfo key)
    {
        if (TermInput.IsIgnored(key)) return (null, false); // media keys and other sequences that mean nothing here
        var ctrl = (key.Modifiers & ConsoleModifiers.Control) != 0;
        if (_overlay == Overlay.Palette) return PaletteKey(key);
        if (_overlay == Overlay.Alerts) return AlertsKey(key);
        if (_overlay == Overlay.Help) return HelpKey(key);
        if (_overlay != Overlay.None)
        {
            // Any key closes help and activity; F-keys still switch between overlays.
            if (FKeys.Any(f => f.Key == key.Key)) return FKey(key.Key);
            _overlay = Overlay.None;
            return (null, false);
        }
        if (FKeys.Any(f => f.Key == key.Key)) return FKey(key.Key);
        if ((ctrl && key.Key == ConsoleKey.K) || key.KeyChar is '/' or ':') return FKey(ConsoleKey.F2);

        var actions = Current.Actions;
        switch (key.Key)
        {
            case ConsoleKey.Q when _focus == Focus.Nav:
                return (null, true);
            case ConsoleKey.Escape when _focus == Focus.Nav:
                // A stray Esc (some terminals send one for keys the CLI doesn't know) must not close everything.
                if (DateTime.UtcNow - _escAt < TimeSpan.FromSeconds(2)) return (null, true);
                _escAt = DateTime.UtcNow;
                Toast("Press Esc again to quit (or q / F10)");
                return (null, false);
            case ConsoleKey.Escape:
            case ConsoleKey.LeftArrow:
                _focus = _focus == Focus.Actions && Current.ItemCount > 0 ? Focus.Items : Focus.Nav;
                return (null, false);
            case ConsoleKey.Tab:
                _focus = NextFocus();
                _action = Math.Clamp(_action, 0, Math.Max(0, actions.Count - 1));
                return (null, false);
            case ConsoleKey.UpArrow or ConsoleKey.K:
                Move(-1);
                return (null, false);
            case ConsoleKey.DownArrow or ConsoleKey.J:
                Move(1);
                return (null, false);
            case ConsoleKey.Home:
                if (_focus == Focus.Nav) SelectPage(0);
                else if (_focus == Focus.Items) Current.Selected = 0;
                else _action = 0;
                return (null, false);
            case ConsoleKey.End:
                if (_focus == Focus.Nav) SelectPage(_pages.Count - 1);
                else if (_focus == Focus.Items) Current.Selected = Math.Max(0, Current.ItemCount - 1);
                else _action = Math.Max(0, actions.Count - 1);
                return (null, false);
            case ConsoleKey.Enter or ConsoleKey.RightArrow or ConsoleKey.Spacebar when _focus != Focus.Actions:
                var next = NextFocus();
                if (next != Focus.Nav)
                {
                    if (next == Focus.Actions) _action = 0;
                    _focus = next;
                }
                return (null, false);
            case ConsoleKey.Enter or ConsoleKey.RightArrow or ConsoleKey.Spacebar:
                return actions.Count > 0 ? (actions[Math.Clamp(_action, 0, actions.Count - 1)], false) : (null, false);
            case ConsoleKey.PageDown:
                Scroll(+1);
                return (null, false);
            case ConsoleKey.PageUp:
                Scroll(-1);
                return (null, false);
        }

        if (key.KeyChar == '?') return FKey(ConsoleKey.F1);
        if (key.KeyChar == 'R') return FKey(ConsoleKey.F5);
        if (_focus == Focus.Nav && key.KeyChar is >= '1' and <= '9' && key.KeyChar - '1' < _pages.Count)
        {
            SelectPage(key.KeyChar - '1');
            return (null, false);
        }
        if (_focus == Focus.Nav && key.KeyChar == '0' && _pages.Count >= 10)
        {
            SelectPage(9);
            return (null, false);
        }

        var shortcut = actions.FirstOrDefault(a => char.ToLowerInvariant(a.Key) == char.ToLowerInvariant(key.KeyChar));
        return shortcut != null ? (shortcut, false) : (null, false);
    }

    /// <summary>The F-key bar. Each key toggles its overlay; the same keys work from the mouse.</summary>
    private (TuiAction?, bool) FKey(ConsoleKey key)
    {
        switch (key)
        {
            case ConsoleKey.F1:
                _overlay = _overlay == Overlay.Help ? Overlay.None : Overlay.Help;
                _helpTab = 0;
                _helpScroll = 0;
                break;
            case ConsoleKey.F2:
                if (_overlay == Overlay.Palette) _overlay = Overlay.None;
                else OpenPalette();
                break;
            case ConsoleKey.F3:
                _overlay = _overlay == Overlay.Activity ? Overlay.None : Overlay.Activity;
                break;
            case ConsoleKey.F4:
                _overlay = _overlay == Overlay.Alerts ? Overlay.None : Overlay.Alerts;
                _alertIndex = 0;
                break;
            case ConsoleKey.F5:
                Current.Refresh(force: true);
                _overview.Refresh(force: true);
                Toast("Refreshing…");
                break;
            case ConsoleKey.F9:
                SetTheme(Theme.Next());
                break;
            case ConsoleKey.F10:
                return (null, true);
        }
        return (null, false);
    }

    private void SetTheme(Palette palette)
    {
        Theme.Apply(palette.Name);
        try
        {
            _app.Config.Set("TUI_THEME", palette.Name);
            if (Directory.Exists(InstallerPaths.PanelRoot)) _app.Config.Save();
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
        {
            // The theme still applies for this session.
        }
        Toast($"Theme · {palette.Name}", ToastKind.Info, 4);
    }

    /// <summary>
    /// Clicks: a section in the sidebar opens it, an action runs it, a row in a list selects it, an F-key cap
    /// does what the key does. The click position is matched against the text of the last frame, so layout changes
    /// need no bookkeeping.
    /// </summary>
    private (TuiAction?, bool) HandleMouse(MouseEvent m)
    {
        var inNav = m.X < _navWidth;
        if (m.Wheel != 0)
        {
            if (_overlay == Overlay.Palette)
            {
                _paletteIndex = Math.Clamp(_paletteIndex + m.Wheel, 0, Math.Max(0, _results.Count - 1));
                return (null, false);
            }
            if (_overlay == Overlay.Help && !inNav)
            {
                _helpScroll = Math.Clamp(_helpScroll + 3 * m.Wheel, 0, Math.Max(0, _helpTotal - _helpView));
                return (null, false);
            }
            if (inNav) SelectPage(Math.Clamp(_page + m.Wheel, 0, _pages.Count - 1));
            else if (Current.ItemCount > 0)
            {
                Current.Selected = Math.Clamp(Current.Selected + m.Wheel, 0, Current.ItemCount - 1);
                _focus = Focus.Items;
            }
            else _scroll = Math.Clamp((_drawn?.Offset ?? _scroll) + 3 * m.Wheel, 0, Math.Max(0, (_drawn?.Total ?? 0) - (_drawn?.Viewport ?? 0)));
            return (null, false);
        }
        if (!m.LeftClick || _lastFrame == null) return (null, false);

        var lines = Widgets.TextLines(_lastFrame, Console.WindowWidth);
        if (m.Y < 0 || m.Y >= lines.Count) return (null, false);
        var line = lines[m.Y];

        // The bottom bar: F-key caps.
        if (m.Y == lines.Count - 1)
        {
            foreach (var f in FKeys)
                if (Widgets.Hit(line, $"{f.Cap}  {f.Label}", m.X)) return FKey(f.Key);
            return (null, false);
        }

        if (inNav && PageAt(line) is { } index)
        {
            _overlay = Overlay.None;
            if (index == _page && _focus == Focus.Nav) _focus = NextFocus() == Focus.Nav ? Focus.Nav : NextFocus();
            else
            {
                SelectPage(index);
                _focus = Focus.Nav;
            }
            return (null, false);
        }

        if (_overlay == Overlay.Palette)
        {
            if (PaletteRowAt(lines, m.Y) is { } row)
            {
                _paletteIndex = row;
                return RunPaletteEntry();
            }
            return (null, false);
        }
        if (_overlay == Overlay.Alerts)
        {
            var alerts = ActiveAlerts;
            for (var a = 0; a < alerts.Count; a++)
                if (line.Contains(Draw.Clip(alerts[a].Text, 30).TrimEnd('…')))
                {
                    _alertIndex = a;
                    return FixAlert(alerts[a]);
                }
            return (null, false);
        }
        if (_overlay != Overlay.None)
        {
            _overlay = Overlay.None;
            return (null, false);
        }
        if (line.Contains("F4 all alerts"))
        {
            _overlay = Overlay.Alerts;
            _alertIndex = 0;
            return (null, false);
        }

        if (ActionAt(lines, m) is { } i)
        {
            _focus = Focus.Actions;
            _action = i;
            return (Current.Actions[i], false);
        }

        if (Current.ItemCount > 0 && Current.ItemAt(lines, m.Y) is { } item)
        {
            Current.Selected = Math.Clamp(item, 0, Current.ItemCount - 1);
            _focus = Focus.Items;
        }
        return (null, false);
    }

    /// <summary>Pointer movement: light up the section, option or palette row under it.</summary>
    private void Hover(MouseEvent m)
    {
        _hoverPage = _hoverAction = -1;
        if (_lastFrame == null) return;
        var lines = Widgets.TextLines(_lastFrame, Console.WindowWidth);
        if (m.Y < 0 || m.Y >= lines.Count) return;
        if (m.X < _navWidth)
        {
            _hoverPage = PageAt(lines[m.Y]) ?? -1;
            return;
        }
        if (_overlay == Overlay.Palette)
        {
            if (PaletteRowAt(lines, m.Y) is { } row) _paletteIndex = row;
            return;
        }
        if (_overlay == Overlay.None) _hoverAction = ActionAt(lines, m) ?? -1;
    }

    private int? PageAt(string line)
    {
        for (var i = 0; i < _pages.Count; i++)
            if (line.Contains($"{_pages[i].Icon}  {_pages[i].Title}")) return i;
        return null;
    }

    /// <summary>Which option of the menu is at the pointer. Rows read " k  Label" in plain text.</summary>
    private int? ActionAt(IReadOnlyList<string> lines, MouseEvent m)
    {
        var actionsRow = -1;
        for (var i = 0; i < lines.Count; i++)
            if (lines[i].Contains("── actions ─")) actionsRow = i;
        if (actionsRow < 0 || m.Y <= actionsRow) return null;
        var line = lines[m.Y];
        var actions = Current.Actions;
        for (var i = 0; i < actions.Count; i++)
        {
            var a = actions[i];
            var label = a.Label.Length > 10 ? a.Label[..10] : a.Label;
            var k = char.ToLowerInvariant(a.Key);
            if (Widgets.Hit(line, $" {k}  {label}", m.X)) return i;
        }
        return null;
    }

    /// <summary>Which palette result is on screen row y: rows follow the "N matches" rule one per line.</summary>
    private int? PaletteRowAt(IReadOnlyList<string> lines, int y)
    {
        var top = -1;
        for (var i = 0; i < lines.Count; i++)
            if ((lines[i].Contains(" match ─") || lines[i].Contains(" matches ─")) && lines[i].Contains("──")) { top = i; break; }
        if (top < 0 || y <= top) return null;
        var row = y - top - 1 + _paletteScroll;
        return row < _results.Count ? row : null;
    }

    private Focus NextFocus() => _focus switch
    {
        Focus.Nav when Current.ItemCount > 0 => Focus.Items,
        Focus.Nav or Focus.Items when Current.Actions.Count > 0 => Focus.Actions,
        _ => Focus.Nav,
    };

    private void Move(int delta)
    {
        if (_focus == Focus.Nav) SelectPage((_page + delta + _pages.Count) % _pages.Count);
        else if (_focus == Focus.Items) Current.Selected = Math.Clamp(Current.Selected + delta, 0, Math.Max(0, Current.ItemCount - 1));
        else if (Current.Actions.Count > 0) _action = (_action + delta + Current.Actions.Count) % Current.Actions.Count;
    }

    private void SelectPage(int index)
    {
        if (index != _page)
        {
            _scroll = 0;
            _drawn = null;
        }
        _page = index;
        _action = 0;
        Current.Refresh();
    }

    private void Toast(string message, ToastKind kind = ToastKind.Info, int seconds = 3)
    {
        _toast = message;
        _toastKind = kind;
        _toastUntil = DateTime.UtcNow.AddSeconds(seconds);
    }

    private void Scroll(int pages)
    {
        // Clamp against what was drawn last frame; Scrollable clamps again on the next render.
        var step = Math.Max(3, (_drawn?.Viewport ?? 10) - 2);
        var max = Math.Max(0, (_drawn?.Total ?? 0) - (_drawn?.Viewport ?? 0));
        _scroll = Math.Clamp((_drawn?.Offset ?? _scroll) + pages * step, 0, max);
    }

    private Scrollable NextContent(IRenderable content)
    {
        if (_content is { Total: > 0 }) _drawn = _content;
        return _content = new Scrollable(content, _scroll);
    }

    // ---- alerts ----------------------------------------------------------------------------

    private (TuiAction?, bool) AlertsKey(ConsoleKeyInfo key)
    {
        var alerts = ActiveAlerts;
        switch (key.Key)
        {
            case ConsoleKey.UpArrow or ConsoleKey.K:
                _alertIndex = Math.Max(0, _alertIndex - 1);
                return (null, false);
            case ConsoleKey.DownArrow or ConsoleKey.J:
                _alertIndex = Math.Min(Math.Max(0, alerts.Count - 1), _alertIndex + 1);
                return (null, false);
            case ConsoleKey.Enter or ConsoleKey.F when alerts.Count > 0:
                return FixAlert(alerts[Math.Clamp(_alertIndex, 0, alerts.Count - 1)]);
            case ConsoleKey.RightArrow or ConsoleKey.G when alerts.Count > 0:
                GoToAlert(alerts[Math.Clamp(_alertIndex, 0, alerts.Count - 1)]);
                return (null, false);
            case ConsoleKey.D:
                foreach (var a in alerts) _dismissed.Add(a.Text);
                _overlay = Overlay.None;
                Toast($"{alerts.Count} alert(s) hidden until they change");
                return (null, false);
        }
        if (FKeys.Any(f => f.Key == key.Key)) return FKey(key.Key);
        _overlay = Overlay.None;
        return (null, false);
    }

    /// <summary>Runs the alert's fix when it has one; otherwise opens the section that fixes it.</summary>
    private (TuiAction?, bool) FixAlert(Alert alert)
    {
        if (alert.Fix == null)
        {
            GoToAlert(alert);
            return (null, false);
        }
        _overlay = Overlay.None;
        return (alert.Fix, false);
    }

    private void GoToAlert(Alert alert)
    {
        _overlay = Overlay.None;
        var index = _pages.FindIndex(p => p.Title == alert.Section);
        if (index < 0) return;
        SelectPage(index);
        _focus = Focus.Nav;
    }

    private IRenderable AlertsView(int width)
    {
        var alerts = ActiveAlerts;
        var rows = new List<IRenderable>();
        if (alerts.Count == 0)
            rows.Add(new Markup(_dismissed.Count > 0
                ? $"[green]✓[/] [grey]Nothing new. {_dismissed.Count} hidden alert(s) come back when they change or on the next start.[/]"
                : "[green]✓[/] [grey]All good: certificates, backups, disk and services are fine.[/]"));
        _alertIndex = Math.Clamp(_alertIndex, 0, Math.Max(0, alerts.Count - 1));
        for (var i = 0; i < alerts.Count; i++)
        {
            var a = alerts[i];
            var color = a.Level == Badge.Bad ? Theme.Bad : Theme.Warn;
            var page = _pages.FindIndex(p => p.Title == a.Section);
            var where = page < 0 ? "" : $"{_pages[page].Icon} {a.Section}";
            var marker = i == _alertIndex ? $"[{Theme.Hex(Theme.At(Phase(40)))}]▌[/]" : " ";
            var fix = a.Fix == null ? "" : $"⚡ {a.Fix.Label}";
            var text = Draw.Clip(a.Text, Math.Max(10, width - where.Length - fix.Length - 12));
            var line = $"{marker} [{Theme.Hex(color)}]{(a.Level == Badge.Bad ? "✗" : "!")}[/] {Markup.Escape(text)}  " +
                       (fix.Length > 0 ? $"[{Theme.Hex(Theme.Accent)}]{Markup.Escape(fix)}[/]" : $"[grey]→ {Markup.Escape(where)}[/]");
            rows.Add(new Markup(i == _alertIndex ? $"[on grey19]{line}[/]" : line).Overflow(Overflow.Ellipsis));
        }
        rows.Add(new Text(""));
        rows.Add(new Markup(alerts.Any(a => a.Fix != null)
            ? "[grey]↑↓ pick · ⏎ run the ⚡ fix (or open the section) · → g go to the section · d hide these for now · esc close[/]"
            : "[grey]↑↓ pick · ⏎ go to the section that fixes it · d hide these for now · esc close[/]"));
        return new Panel(new Rows(rows))
            .Header($" {Theme.GradientText("⚠ Alerts", Phase(60), bold: true)} [grey]{alerts.Count} open[/] ")
            .Border(BoxBorder.Rounded).BorderStyle(new Style(alerts.Any(a => a.Level == Badge.Bad) ? Theme.Bad : Theme.Accent)).Padding(1, 0).Expand();
    }

    /// <summary>One line above every page while alerts are open; clicking it opens the F4 list.</summary>
    private IRenderable? AlertBanner(int width)
    {
        var alerts = ActiveAlerts;
        if (alerts.Count == 0) return null;
        var first = alerts[0];
        var color = first.Level == Badge.Bad ? Theme.Bad : Theme.Warn;
        var more = alerts.Count > 1 ? $" · +{alerts.Count - 1} more" : "";
        var text = Draw.Clip(first.Text, Math.Max(10, width - more.Length - 28));
        return new Markup($"{Draw.Pill($"⚠ {alerts.Count}", color)} {Markup.Escape(text)}[grey]{more} ·[/] [{Theme.Hex(Theme.Accent)}]F4 all alerts[/]").Overflow(Overflow.Ellipsis);
    }

    // ---- command palette -------------------------------------------------------------------

    private void OpenPalette()
    {
        _overlay = Overlay.Palette;
        _query = "";
        Filter();
    }

    private (TuiAction?, bool) PaletteKey(ConsoleKeyInfo key)
    {
        switch (key.Key)
        {
            case ConsoleKey.Escape or ConsoleKey.F2:
                _overlay = Overlay.None;
                return (null, false);
            case ConsoleKey.Enter:
                return RunPaletteEntry();
            case ConsoleKey.UpArrow:
                _paletteIndex = Math.Max(0, _paletteIndex - 1);
                return (null, false);
            case ConsoleKey.DownArrow or ConsoleKey.Tab:
                _paletteIndex = Math.Min(Math.Max(0, _results.Count - 1), _paletteIndex + 1);
                return (null, false);
            case ConsoleKey.PageUp:
                _paletteIndex = Math.Max(0, _paletteIndex - 8);
                return (null, false);
            case ConsoleKey.PageDown:
                _paletteIndex = Math.Min(Math.Max(0, _results.Count - 1), _paletteIndex + 8);
                return (null, false);
            case ConsoleKey.Backspace:
                if (_query.Length > 0) _query = _query[..^1];
                else _overlay = Overlay.None;
                Filter();
                return (null, false);
        }
        if ((key.Modifiers & ConsoleModifiers.Control) != 0)
        {
            if (key.Key == ConsoleKey.U)
            {
                _query = "";
                Filter();
            }
            return (null, false);
        }
        if (FKeys.Any(f => f.Key == key.Key)) return FKey(key.Key);
        if (!char.IsControl(key.KeyChar) && _query.Length < 40)
        {
            _query += key.KeyChar;
            Filter();
        }
        return (null, false);
    }

    private (TuiAction?, bool) RunPaletteEntry()
    {
        if (_results.Count == 0) return (null, false);
        var entry = _results[Math.Clamp(_paletteIndex, 0, _results.Count - 1)].Entry;
        _overlay = Overlay.None;
        if (entry is { Section: "App", Label: "Quit" }) return (null, true);
        return (entry.Invoke(), false);
    }

    /// <summary>Everything the palette can reach: the current section's actions first, then sections, then the rest.</summary>
    private List<PaletteEntry> PaletteEntries()
    {
        var list = new List<PaletteEntry>();
        void AddActions(int pageIndex)
        {
            var page = _pages[pageIndex];
            IReadOnlyList<TuiAction> actions;
            try { actions = page.Actions; }
            catch (Exception ex) when (ex is InvalidOperationException or NullReferenceException) { return; }
            foreach (var a in actions)
            {
                var action = a;
                list.Add(new PaletteEntry(page.Title, a.Label, a.Hint, char.ToLowerInvariant(a.Key).ToString(), () =>
                {
                    SelectPage(pageIndex);
                    _focus = Focus.Actions;
                    _action = Math.Max(0, Current.Actions.ToList().FindIndex(x => x.Key == action.Key && x.Label == action.Label));
                    return action;
                }));
            }
        }

        AddActions(_page);
        for (var i = 0; i < _pages.Count; i++)
        {
            var index = i;
            var p = _pages[i];
            list.Add(new PaletteEntry("Go to", $"{p.Icon}  {p.Title}", p.Subtitle.Length > 0 ? p.Subtitle : null, i < 9 ? (i + 1).ToString() : "0", () =>
            {
                SelectPage(index);
                _focus = Focus.Nav;
                return null;
            }));
        }
        for (var i = 0; i < _pages.Count; i++)
            if (i != _page) AddActions(i);

        list.Add(new PaletteEntry("App", "Help · this section and all keys", null, "?", () => { _overlay = Overlay.Help; _helpTab = 0; _helpScroll = 0; return null; }));
        list.Add(new PaletteEntry("App", "Activity · what ran", null, "F3", () => { _overlay = Overlay.Activity; return null; }));
        list.Add(new PaletteEntry("App", "Refresh everything", null, "F5", () =>
        {
            foreach (var p in _pages) p.Refresh(force: true);
            Toast("Refreshing…");
            return null;
        }));
        foreach (var palette in Theme.Palettes)
        {
            var p = palette;
            list.Add(new PaletteEntry("Theme", $"Theme: {p.Name}", p.Description + (p == Theme.Current ? " · current" : ""), "F9", () =>
            {
                SetTheme(p);
                return null;
            }));
        }
        list.Add(new PaletteEntry("App", "Quit", null, "F10", () => null));
        return list;
    }

    private void Filter()
    {
        var entries = PaletteEntries();
        if (_query.Trim().Length == 0)
            _results = entries.Select(e => (e, new List<int>())).ToList();
        else
        {
            var scored = new List<(PaletteEntry Entry, List<int> Hits, int Score)>();
            foreach (var e in entries)
            {
                if (FuzzyMatch.Score(e.Label, _query) is { } m) scored.Add((e, m.Hits, m.Score + 20));
                else if (FuzzyMatch.Score($"{e.Section} {e.Label} {e.Hint}", _query) is { } w) scored.Add((e, new List<int>(), w.Score));
            }
            _results = scored.OrderByDescending(x => x.Score).Select(x => (x.Entry, x.Hits)).ToList();
        }
        _paletteIndex = 0;
        _paletteScroll = 0;
    }

    // ---- running actions -------------------------------------------------------------------

    private async Task RunActionAsync(TuiAction action)
    {
        var section = Current.Title;
        AnsiConsole.Clear();
        Banner.Section($"{section} · {action.Label}");
        var ok = true;
        var cancelled = false;
        var started = DateTime.Now;
        try
        {
            await action.Run();
        }
        catch (PromptCancelledException)
        {
            cancelled = true;
        }
        catch (InstallerException ex)
        {
            ok = false;
            AnsiConsole.MarkupLine($"[red]✗ {Markup.Escape(ex.Message)}[/]");
            if (ex.Hint != null) AnsiConsole.MarkupLine($"[yellow]{Markup.Escape(ex.Hint)}[/]");
        }
        catch (Exception ex) when (ex is InvalidOperationException or OperationCanceledException or IOException or UnauthorizedAccessException or HttpRequestException)
        {
            ok = false;
            AnsiConsole.MarkupLine($"[red]✗ {Markup.Escape(ex.Message)}[/]");
            InstallLog.Error(ex.ToString());
        }
        var took = DateTime.Now - started;

        if (!cancelled && (!action.Quick || !ok)) Ask.Pause("Press Enter to go back");
        _app.Config = InstallerConfig.Load();
        foreach (var p in _pages) p.Refresh(force: true);
        if (!action.Quick || !ok) ActivityLog.Add(new ActivityEntry(started, section, action.Label, ok, cancelled, took));
        var duration = took.TotalSeconds >= 2 ? $" · {Duration(took)}" : "";
        if (cancelled) Toast($"{action.Label} cancelled");
        else if (ok) Toast($"✓ {action.Label}{duration}", ToastKind.Good, 5);
        else Toast($"✗ {action.Label} failed · F3 for history", ToastKind.Bad, 8);
    }

    private static Badge Worse(Badge a, Badge b)
    {
        static int Rank(Badge x) => x switch { Badge.Bad => 3, Badge.Warn => 2, Badge.Good => 1, _ => 0 };
        return Rank(b) > Rank(a) ? b : a;
    }

    private static string Duration(TimeSpan t) =>
        t.TotalMinutes >= 1 ? $"{(int)t.TotalMinutes}m {t.Seconds}s" : $"{t.TotalSeconds:0}s";

    // ---- drawing ---------------------------------------------------------------------------

    private IRenderable Frame()
    {
        var width = Console.WindowWidth;
        var height = Math.Max(Console.WindowHeight - 1, 10);
        if (width < 70 || height < 20)
            return new FixedHeight(new Markup($"[yellow]Make the terminal at least 70×21 (now {width}×{height + 1}).[/]\n[grey]q to quit[/]"), height);

        var navWidth = width >= 100 ? 30 : 24;
        _navWidth = navWidth;
        _compact = width < 100;
        var ctx = new RenderContext(_frame, width - navWidth - 2, height - 5, _app);
        var layout = new Layout("root").SplitRows(
            new Layout("header").Size(2),
            new Layout("body").SplitColumns(
                new Layout("nav").Size(navWidth),
                new Layout("main")),
            new Layout("footer").Size(1));

        layout["header"].Update(Header(width));
        layout["nav"].Update(Nav(height - 3));
        layout["main"].Update(_overlay switch
        {
            Overlay.Help => Help(ctx),
            Overlay.Palette => Palette(ctx),
            Overlay.Activity => Activity(ctx),
            Overlay.Alerts => AlertsView(ctx.Width - 4),
            _ => Main(ctx),
        });
        layout["footer"].Update(Footer(width));
        return new FixedHeight(layout, height);
    }

    private IRenderable Header(int width)
    {
        var s = _app.System;
        var left = $" {Theme.GradientText("◆ FeatherPanel", Phase(70), bold: true)}{(width >= 100 ? " [grey]control center[/]" : "")}";
        if (width >= 110)
        {
            var chips = _overview.Chips().ToList();
            if (chips.Count > 0) left += "   " + string.Join("  ", chips.Select(c => $"{Draw.Dot(c.State, _frame)} [grey]{c.Label}[/]"));
        }
        var open = ActiveAlerts;
        if (open.Count > 0)
        {
            var color = open.Any(a => a.Level == Badge.Bad) ? Theme.Bad : Theme.Warn;
            left += $"  [bold {Theme.Hex(color)}]⚠ {open.Count}[/]";
        }
        var parts = new List<string> { Environment.MachineName };
        if (width >= 150) parts.Add(s.OsPrettyName);
        parts.Add(_publicIp ?? "…");
        parts.Add(DateTime.Now.ToString("HH:mm:ss"));
        var right = $"[grey]{Markup.Escape(string.Join(" · ", parts))}[/] ";
        var grid = new Grid().AddColumn(new GridColumn().NoWrap()).AddColumn(new GridColumn().RightAligned().NoWrap());
        grid.AddRow(new Markup(left), new Markup(right));
        return new Rows(grid, new Markup(Theme.GradientLine(width, Phase(160), '─')));
    }

    private IRenderable Nav(int height)
    {
        // Group headings cost a few rows; drop them on short terminals.
        var groups = height >= 30;
        var rows = new List<IRenderable> { new Text("") };
        for (var i = 0; i < _pages.Count; i++)
        {
            var p = _pages[i];
            if (groups && Groups.TryGetValue(p.Title, out var heading))
            {
                if (i > 0) rows.Add(new Text(""));
                rows.Add(new Markup($" [grey35]{heading}[/]"));
            }
            var selected = i == _page;
            var num = i < 9 ? (i + 1).ToString() : i == 9 ? "0" : " ";
            var badge = p.IsLoading && !p.Loaded ? Badge.Busy : Worse(p.Badge, AlertBadge(p.Title));
            var title = Markup.Escape(p.Title);
            var pad = new string(' ', Math.Max(1, _navWidth - 13 - title.Length));
            if (selected)
            {
                var bar = _focus == Focus.Nav && _overlay == Overlay.None ? $"[{Theme.Hex(Theme.At(Phase(30)))}]▌[/]" : "[grey]▌[/]";
                var fill = _focus == Focus.Nav ? Theme.Hex(Theme.Dim(Theme.Accent, 0.72)) : "grey15";
                rows.Add(new Markup($"{bar}[bold {Theme.Hex(Theme.Accent)} on {fill}] {p.Icon}  {title}{pad}[/]{Draw.Dot(badge, _frame)}"));
            }
            else if (i == _hoverPage)
            {
                rows.Add(new Markup($" [on grey19][grey]{num}[/] {p.Icon}  {title}{pad[..Math.Max(0, pad.Length - 1)]}[/]{Draw.Dot(badge, _frame)}"));
            }
            else
            {
                rows.Add(new Markup($" [grey]{num}[/] {p.Icon}  {title} {Draw.Dot(badge, _frame)}"));
            }
        }

        var bottom = new List<IRenderable>();
        var spark = Math.Max(6, _navWidth - 15);
        if (_overview.Cpu.Values.Count > 0)
        {
            bottom.Add(new Markup($" [grey]cpu[/] {Draw.Spark(_overview.Cpu.Values, spark, 100, Phase(120))} [bold]{_overview.Cpu.Last,3:0}%[/]"));
            bottom.Add(new Markup($" [grey]ram[/] {Draw.Spark(_overview.Mem.Values, spark, 100, Phase(120) + 0.25)} [bold]{_overview.Mem.Last,3:0}%[/]"));
            if (!_compact) bottom.Add(new Markup($" [green]↓[/][grey]{LiveStats.Rate(_overview.Rx.Last),10}[/] [{Theme.Hex(Theme.Accent)}]↑[/][grey]{LiveStats.Rate(_overview.Tx.Last),10}[/]"));
            bottom.Add(new Text(""));
        }
        bottom.Add(new Markup($" [grey]feathercli {Markup.Escape(UpdateService.CurrentVersion.Split('+')[0])}[/]"));
        bottom.Add(new Markup($" [grey]theme[/] {Theme.GradientText(Theme.Current.Name, Phase(90))} [grey35]F9[/]"));

        var inner = height - 2;
        IRenderable body = rows.Count + bottom.Count <= inner
            ? new Layout("navroot").SplitRows(
                new Layout("navtop").Update(new Rows(rows)),
                new Layout("navbottom").Size(bottom.Count).Update(new Rows(bottom)))
            : new Rows(rows);
        var active = _focus == Focus.Nav && _overlay == Overlay.None;
        return new Panel(body).Border(BoxBorder.Rounded).BorderStyle(new Style(active ? Theme.Accent : Theme.Muted)).Expand();
    }

    private IRenderable Main(RenderContext ctx)
    {
        var page = Current;
        page.ItemsFocused = _focus == Focus.Items;
        page.Selected = Math.Clamp(page.Selected, 0, Math.Max(0, page.ItemCount - 1));
        if (_focus == Focus.Items && page.ItemCount == 0) _focus = Focus.Nav;

        // BIOS-style: the options sit right under the page content as a vertical menu,
        // and a help pane beside them explains whatever is highlighted.
        var actions = page.Actions;
        _action = Math.Clamp(_action, 0, Math.Max(0, actions.Count - 1));
        if (_hoverAction >= actions.Count) _hoverAction = -1;
        var menuRows = actions.Count == 0 ? 0 : actions.Count + 1;
        // The help pane sits beside the menu only, so tables above keep the full width.
        var helpWidth = !_compact && ctx.Width >= 70 ? Math.Min(38, ctx.Width * 2 / 5) : 0;
        var inner = ctx.Width - 2;
        var menuWidth = inner - (helpWidth > 0 ? helpWidth + 1 : 0);
        var menuHeight = Math.Max(menuRows, helpWidth > 0 && actions.Count > 0 ? 9 : 0);
        var pageCtx = ctx with { Height = Math.Max(6, ctx.Height - menuHeight) };

        // The alert banner takes a row from the page.
        var banner = AlertBanner(ctx.Width - 2);
        if (banner != null) pageCtx = pageCtx with { Height = Math.Max(6, pageCtx.Height - 1) };

        IRenderable content;
        if (!page.Loaded) content = Skeleton(ctx);
        else if (page.LoadError != null) content = new Markup($"[red]Could not load: {Markup.Escape(page.LoadError)}[/]");
        else
        {
            try { content = page.Render(pageCtx); }
            catch (Exception ex) { content = new Markup($"[red]{Markup.Escape(ex.Message)}[/]"); }
        }

        if (banner != null) content = new Rows(banner, content);

        IRenderable body;
        if (actions.Count == 0) body = NextContent(content);
        else
        {
            // Short pages get exactly their height so the menu follows them instead of hugging the bottom.
            var contentLines = Widgets.TextLines(content, Math.Max(10, inner)).Count;
            var contentRows = Math.Max(1, Math.Min(contentLines, ctx.Height - menuHeight));
            var menu = new Layout("menu").Update(new Unbounded(Menu(actions, menuWidth)));
            var bottom = helpWidth == 0 ? menu : new Layout("bottom").SplitColumns(
                menu,
                new Layout("gap").Size(1).Update(new Text("")),
                new Layout("help").Size(helpWidth).Update(new FixedHeight(HelpPane(page, actions), menuHeight)));
            body = new Layout("page").SplitRows(
                new Layout("content").Size(contentRows).Update(NextContent(content)),
                bottom);
        }

        var subtitle = page.Subtitle.Length > 0 ? $" [grey]{Markup.Escape(page.Subtitle)}[/]" : "";
        var busy = !page.Loaded || page.IsLoading
            ? $" [{Theme.Hex(Theme.At(Phase(25)))}]{Theme.SpinnerFrames[_frame % Theme.SpinnerFrames.Length]}[/]"
            : "";
        return new Panel(body)
            .Header($" {page.Icon} [bold]{Markup.Escape(page.Title)}[/]{subtitle}{busy} ")
            .Border(BoxBorder.Rounded)
            .BorderStyle(new Style(_focus != Focus.Nav ? Theme.Accent : Theme.Muted))
            .Padding(1, 0)
            .Expand();
    }

    /// <summary>Placeholder bars while a section loads for the first time, so the layout does not jump.</summary>
    private IRenderable Skeleton(RenderContext ctx)
    {
        var rows = new List<IRenderable>();
        var shimmer = _still ? 0 : _frame / 3;
        for (var i = 0; i < 5; i++)
        {
            var w = Math.Max(8, ctx.Width * (i % 2 == 0 ? 3 : 2) / 5 - i * 3);
            var color = (i + shimmer) % 5 == 0 ? "grey23" : "grey15";
            rows.Add(new Markup($"[{color}]{new string('▆', w)}[/]"));
        }
        return new Rows(rows);
    }

    /// <summary>
    /// The options as a vertical menu, one per row: key cap, label, hint. The highlighted row fills the whole width;
    /// the row under the pointer gets a faint fill. Rows read " k  Label" in plain text, which is what
    /// <see cref="ActionAt"/> matches.
    /// </summary>
    private IRenderable Menu(IReadOnlyList<TuiAction> actions, int width)
    {
        var rows = new List<IRenderable>
        {
            new Rule("[grey]actions[/]").LeftJustified().RuleStyle(new Style(Theme.Muted)),
        };
        var labelWidth = Math.Min(Math.Max(12, width / 2), actions.Max(a => a.Label.Length) + 2);
        for (var i = 0; i < actions.Count; i++)
        {
            var a = actions[i];
            var k = char.ToLowerInvariant(a.Key);
            var label = a.Label.Length > labelWidth ? a.Label[..(labelWidth - 1)] + "…" : a.Label.PadRight(labelWidth);
            var hint = a.Hint ?? "";
            var room = Math.Max(0, width - labelWidth - 7);
            if (hint.Length > room) hint = room > 1 ? hint[..(room - 1)] + "…" : "";
            if (_focus == Focus.Actions && i == _action && _overlay == Overlay.None)
            {
                var line = $" {k}  {label}  {hint}".PadRight(Math.Max(0, width - 1));
                rows.Add(new Markup(Theme.Fill(a.Danger ? Theme.Bad : Theme.Accent, Markup.Escape(line))).Overflow(Overflow.Crop));
                continue;
            }
            var cap = a.Danger ? Theme.Hex(Theme.Bad) : Theme.Hex(Theme.Accent);
            var text = $"{Theme.Fill(a.Danger ? Theme.Bad : Theme.Accent, $" {k} ", bold: false)} [{(a.Danger ? Theme.Hex(Theme.Bad) : "default")}]{Markup.Escape(label)}[/]  [grey]{Markup.Escape(hint)}[/]";
            if (i == _hoverAction)
            {
                var fill = new string(' ', Math.Max(0, width - 1 - (5 + labelWidth + 2 + hint.Length)));
                text = $"[on grey19]{text}{fill}[/]";
            }
            rows.Add(new Markup(text).Overflow(Overflow.Crop));
        }
        return new Rows(rows);
    }

    /// <summary>The pane beside the menu: explains the highlighted (or hovered) option, or how to use the section.</summary>
    private IRenderable HelpPane(TuiPage page, IReadOnlyList<TuiAction> actions)
    {
        var rows = new List<IRenderable>();
        var shown = _hoverAction >= 0 ? _hoverAction : _focus == Focus.Actions ? _action : -1;
        if (shown >= 0 && shown < actions.Count)
        {
            var a = actions[shown];
            var color = a.Danger ? Theme.Bad : Theme.Accent;
            rows.Add(new Markup($"[bold {Theme.Hex(color)}]{Markup.Escape(a.Label)}[/]"));
            if (a.Hint != null) rows.Add(new Markup($"[grey]{Markup.Escape(a.Hint)}[/]"));
            rows.Add(new Text(""));
            if (page.ItemCount > 0) rows.Add(new Markup("[grey]Runs on the highlighted row of the list.[/]"));
            if (a.Danger)
            {
                rows.Add(new Markup("[red]⚠ Changes or removes data.[/]"));
                rows.Add(new Markup("[grey]Make a backup first if unsure.[/]"));
            }
            else if (a.Quick) rows.Add(new Markup("[grey]Runs right away.[/]"));
            rows.Add(new Text(""));
            rows.Add(new Markup($"[grey]key[/] {Draw.Cap(char.ToLowerInvariant(a.Key).ToString(), color)}  [grey]⏎ run · esc back[/]"));
        }
        else
        {
            rows.Add(new Markup($"[bold]{page.Icon} {Markup.Escape(page.Title)}[/]"));
            if (page.Subtitle.Length > 0) rows.Add(new Markup($"[grey]{Markup.Escape(page.Subtitle)}[/]"));
            rows.Add(new Text(""));
            if (_focus == Focus.Items)
            {
                rows.Add(new Markup("[grey]↑↓[/] pick a row"));
                rows.Add(new Markup("[grey]⏎[/]  go to its actions"));
                rows.Add(new Markup("[grey]letter[/] run an action on it"));
            }
            else
            {
                rows.Add(new Markup($"[grey]{actions.Count} actions · ⏎ or → to pick one, or press its letter.[/]"));
            }
            rows.Add(new Text(""));
            rows.Add(new Markup($"{Draw.Cap("?")} [grey]what this section and its actions do[/]"));
            rows.Add(new Markup($"{Draw.Cap("F2")} [grey]search all sections[/]"));
        }
        return new Panel(new Rows(rows))
            .Header(" [grey]help[/] ")
            .Border(BoxBorder.Rounded)
            .BorderStyle(new Style(Theme.Muted))
            .Padding(1, 0)
            .Expand();
    }

    private IRenderable Palette(RenderContext ctx)
    {
        var width = ctx.Width - 4;
        var cursor = _still || _frame / 8 % 2 == 0 ? $"[{Theme.Hex(Theme.Accent)}]▏[/]" : " ";
        var query = _query.Length == 0
            ? $"{cursor}[grey]type to search sections, actions, themes…[/]"
            : $"[bold]{Markup.Escape(_query)}[/]{cursor}";
        var rows = new List<IRenderable>
        {
            new Markup($"[{Theme.Hex(Theme.Accent)}]›[/] {query}"),
            new Rule($"[grey]{_results.Count} match{(_results.Count == 1 ? "" : "es")}[/]").LeftJustified().RuleStyle(new Style(Theme.Muted)),
        };

        var visible = Math.Max(3, ctx.Height - 4);
        _paletteIndex = Math.Clamp(_paletteIndex, 0, Math.Max(0, _results.Count - 1));
        if (_paletteIndex < _paletteScroll) _paletteScroll = _paletteIndex;
        if (_paletteIndex >= _paletteScroll + visible) _paletteScroll = _paletteIndex - visible + 1;
        _paletteScroll = Math.Clamp(_paletteScroll, 0, Math.Max(0, _results.Count - visible));

        if (_results.Count == 0)
            rows.Add(new Markup($"[grey]Nothing matches “{Markup.Escape(_query)}”. Backspace to widen the search.[/]"));

        const int sectionWidth = 13;
        for (var i = _paletteScroll; i < Math.Min(_results.Count, _paletteScroll + visible); i++)
        {
            var (e, hits) = _results[i];
            var selected = i == _paletteIndex;
            var label = Draw.Clip(e.Label, Math.Max(8, width - sectionWidth - 8));
            var hintRoom = width - sectionWidth - label.Length - 9;
            var hint = e.Hint == null || hintRoom < 6 ? "" : Draw.Clip(e.Hint, hintRoom);
            var section = Draw.Clip(e.Section, sectionWidth - 1).PadRight(sectionWidth);
            var keyCap = e.Key.PadLeft(3);
            var plain = 2 + sectionWidth + label.Length + (hint.Length > 0 ? 2 + hint.Length : 0);
            var gap = new string(' ', Math.Max(1, width - plain - keyCap.Length - 1));

            var labelMarkup = new System.Text.StringBuilder();
            for (var c = 0; c < label.Length; c++)
            {
                var ch = Markup.Escape(label[c].ToString());
                labelMarkup.Append(hits.Contains(c) ? $"[bold underline {Theme.Hex(Theme.Accent)}]{ch}[/]" : ch);
            }
            var sectionColor = e.Section switch { "Go to" => "grey70", "App" or "Theme" => "grey50", _ => Theme.Hex(Theme.Accent) };
            var marker = selected ? $"[{Theme.Hex(Theme.At(Phase(40)))}]▌[/]" : " ";
            var line = $"{marker} [{sectionColor}]{Markup.Escape(section)}[/]{labelMarkup}"
                       + (hint.Length > 0 ? $"  [grey]{Markup.Escape(hint)}[/]" : "") + $"{gap}[grey50]{Markup.Escape(keyCap)}[/] ";
            rows.Add(new Markup(selected ? $"[bold on grey19]{line}[/]" : line).Overflow(Overflow.Crop));
        }

        return new Panel(new Rows(rows))
            .Header($" {Theme.GradientText("⌕ Search everything", Phase(60), bold: true)} [grey]↑↓ pick · ⏎ run · esc close[/] ")
            .Border(BoxBorder.Rounded)
            .BorderStyle(new Style(Theme.Accent))
            .Padding(1, 0)
            .Expand();
    }

    private IRenderable Activity(RenderContext ctx)
    {
        var entries = ActivityLog.Recent(Math.Max(3, ctx.Height - 7));
        IRenderable body;
        if (entries.Count == 0)
            body = new Markup("[grey]Nothing has run from the dashboard yet. Actions you start here are listed with their result and how long they took.[/]");
        else
        {
            var table = new Table().Border(TableBorder.Simple).BorderColor(Theme.Muted).Expand()
                .AddColumn("[grey]when[/]").AddColumn("[grey]section[/]").AddColumn("[grey]action[/]").AddColumn("[grey]result[/]")
                .AddColumn(new TableColumn("[grey]took[/]").RightAligned());
            foreach (var e in entries)
            {
                var result = e.Cancelled ? "[grey]– cancelled[/]" : e.Ok ? "[green]✓ ok[/]" : "[red]✗ failed[/]";
                var when = e.At.Date == DateTime.Today ? e.At.ToString("HH:mm:ss") : e.At.ToString("MMM d HH:mm");
                table.AddRow($"[grey]{when}[/]", Markup.Escape(e.Section), Markup.Escape(e.Action), result, $"[grey]{Duration(e.Took)}[/]");
            }
            var failed = entries.Count(e => !e.Ok && !e.Cancelled);
            body = new Rows(table, new Markup(failed > 0
                ? $"[grey]{failed} failed · full output in[/] {Markup.Escape(InstallLog.Path)} [grey]· Logs section (0)[/]"
                : "[grey]Full output of every run is in the Logs section (0).[/]"));
        }
        return new Panel(body)
            .Header($" {Theme.GradientText("⟲ Activity", Phase(60), bold: true)} [grey]any key closes[/] ")
            .Border(BoxBorder.Rounded).BorderStyle(new Style(Theme.Accent)).Padding(1, 0).Expand();
    }

    /// <summary>BIOS-style bottom bar: F-key caps on the left, a coloured notice or the scroll hint on the right.</summary>
    private IRenderable Footer(int width)
    {
        var context = _overlay switch
        {
            Overlay.Palette => "[grey]type · ↑↓ · ⏎[/]",
            Overlay.Help => "[grey]↑↓ · tab · letter · esc[/]",
            Overlay.Alerts => "[grey]↑↓ · ⏎ fix · g · d · esc[/]",
            Overlay.None => _focus switch
            {
                Focus.Nav => "[grey]↑↓ · ⏎ · 1-0[/]",
                Focus.Items => "[grey]↑↓ · ⏎ · esc[/]",
                _ => "[grey]↑↓ · ⏎ · letter · esc[/]",
            },
            _ => "[grey]any key closes[/]",
        };
        var keys = _compact ? FKeys.Where(f => f.Key is ConsoleKey.F1 or ConsoleKey.F2 or ConsoleKey.F10) : FKeys;
        var bar = " " + string.Join(" ", keys.Select(f =>
        {
            var on = f.Key switch
            {
                ConsoleKey.F1 => _overlay == Overlay.Help,
                ConsoleKey.F2 => _overlay == Overlay.Palette,
                ConsoleKey.F3 => _overlay == Overlay.Activity,
                ConsoleKey.F4 => _overlay == Overlay.Alerts,
                _ => false,
            };
            var cap = on ? Theme.Fill(Theme.Accent, $" {f.Cap} ") : Draw.Cap(f.Cap);
            return $"{cap}[{(on ? "bold" : "grey")}] {f.Label}[/]";
        }));
        // The F-keys always fit; the context hint and the notice share whatever is left.
        var barWidth = 1 + keys.Sum(f => f.Cap.Length + f.Label.Length + 4);
        var contextWidth = Markup.Remove(context).Length + 4;

        var notice = "";
        var noticeWidth = 0;
        if (_toast != null && DateTime.UtcNow < _toastUntil)
        {
            var color = _toastKind switch { ToastKind.Good => Theme.Good, ToastKind.Bad => Theme.Bad, _ => Theme.Accent };
            var room = Math.Max(10, width - barWidth - 4);
            var text = Draw.Clip(_toast, room);
            notice = Draw.Pill(text, color) + " ";
            noticeWidth = text.Length + 3;
        }
        else if (_overlay == Overlay.None && _drawn is { } c && c.Total > c.Viewport && c.Viewport > 0)
        {
            var below = c.Total - c.Viewport - c.Offset;
            notice = below > 0 ? $"[{Theme.Hex(Theme.Accent)}]↓ {below} more[/] [grey]PgDn[/] " : "[grey]PgUp ↑[/] ";
            noticeWidth = 18;
        }
        if (!_compact && barWidth + contextWidth + noticeWidth < width) bar = $" {context} [grey35]│[/]{bar}";

        var grid = new Grid().AddColumn(new GridColumn().NoWrap()).AddColumn(new GridColumn().RightAligned().NoWrap());
        grid.AddRow(new Markup(bar), new Markup(notice));
        return grid;
    }

    private static readonly (string Key, string Does)[] KeyRows =
    {
        ("↑ ↓  j k", "move between sections, list rows or actions"),
        ("⏎  →  tab", "go into a section: its list, then its actions"),
        ("letters", "run an action directly (the key cap left of each action)"),
        ("1 … 9, 0", "jump to a section"),
        ("esc  ←", "back out; esc twice on the sections quits"),
        ("?  F1", "help for the section you are in, and this list of keys"),
        ("F2  /  :  Ctrl+K", "search every section and action, then ⏎ to run it"),
        ("F3", "activity: what ran, the result and how long it took"),
        ("F4", "alerts: expiring certificates, old backups, full disk, stopped services, updates; ⏎ runs the fix"),
        ("F5  R", "refresh the current section"),
        ("F9", "next colour theme"),
        ("F10  q", "quit"),
        ("PgUp PgDn", "scroll long sections (health, certificates, logs)"),
        ("Ctrl+C", "stops a running log follow, not the installer"),
        ("mouse", "click sections, rows, actions and F-keys; wheel scrolls; rows light up on hover"),
    };

    private (TuiAction?, bool) HelpKey(ConsoleKeyInfo key)
    {
        var page = Math.Max(1, _helpView - 2);
        switch (key.Key)
        {
            case ConsoleKey.Tab or ConsoleKey.LeftArrow or ConsoleKey.RightArrow:
                _helpTab ^= 1;
                _helpScroll = 0;
                return (null, false);
            case ConsoleKey.UpArrow or ConsoleKey.K: _helpScroll--; break;
            case ConsoleKey.DownArrow or ConsoleKey.J: _helpScroll++; break;
            case ConsoleKey.PageUp: _helpScroll -= page; break;
            case ConsoleKey.PageDown or ConsoleKey.Spacebar: _helpScroll += page; break;
            case ConsoleKey.Home: _helpScroll = 0; break;
            case ConsoleKey.End: _helpScroll = int.MaxValue / 2; break;
            case ConsoleKey.Escape or ConsoleKey.Q or ConsoleKey.Enter or ConsoleKey.Backspace:
                _overlay = Overlay.None;
                return (null, false);
            default:
                if (key.KeyChar == '?')
                {
                    _overlay = Overlay.None;
                    return (null, false);
                }
                if (FKeys.Any(f => f.Key == key.Key)) return FKey(key.Key);
                // Read about an action, then press its letter to run it.
                if (_helpTab == 0 && char.IsLetter(key.KeyChar)
                    && Current.Actions.FirstOrDefault(a => char.ToLowerInvariant(a.Key) == char.ToLowerInvariant(key.KeyChar)) is { } action)
                {
                    _overlay = Overlay.None;
                    return (action, false);
                }
                return (null, false);
        }
        _helpScroll = Math.Clamp(_helpScroll, 0, Math.Max(0, _helpTotal - _helpView));
        return (null, false);
    }

    /// <summary>
    /// The ? overlay: what the current section is for and what each of its actions does (tab 1), or every key (tab 2).
    /// Lines are wrapped here so scrolling can count them.
    /// </summary>
    private IRenderable Help(RenderContext ctx)
    {
        var width = Math.Max(30, ctx.Width - 4);
        var lines = _helpTab == 0 ? SectionHelp(Current, width) : KeysHelp(width);
        _helpView = Math.Max(3, ctx.Height - 2);
        _helpTotal = lines.Count;
        _helpScroll = Math.Clamp(_helpScroll, 0, Math.Max(0, _helpTotal - _helpView));

        var tabs = new[] { $"{Current.Icon} This section", "⌨ Keys" }
            .Select((t, i) => i == _helpTab ? Theme.Fill(Theme.Accent, Markup.Escape($" {t} ")) : $"[grey] {Markup.Escape(t)} [/]");
        var position = _helpTotal <= _helpView ? "" : $"{_helpScroll + 1}–{Math.Min(_helpTotal, _helpScroll + _helpView)} of {_helpTotal}{(_helpScroll + _helpView < _helpTotal ? " ↓" : "")}";
        var head = string.Join(" ", tabs);
        var gap = Math.Max(1, width - Markup.Remove(head).Length - position.Length);
        var rows = new List<IRenderable> { new Markup($"{head}{new string(' ', gap)}[grey]{position}[/]") };
        // An empty Markup takes no row at all; a space keeps the line count right.
        rows.AddRange(lines.Skip(_helpScroll).Take(_helpView).Select(l => new Markup(l.Length == 0 ? " " : l)));
        for (var i = Math.Min(_helpView, _helpTotal - _helpScroll); i < _helpView; i++) rows.Add(new Markup(" "));
        rows.Add(new Markup(_helpTab == 0
            ? "[grey]↑↓ PgUp PgDn scroll · tab all keys · a letter runs that action · esc closes[/]"
            : "[grey]↑↓ PgUp PgDn scroll · tab this section · esc closes[/]"));
        return new Panel(new Rows(rows))
            .Header($" {Theme.GradientText("? Help", Phase(50), bold: true)} [grey]{Markup.Escape(Current.Title)}[/] ")
            .Border(BoxBorder.Rounded).BorderStyle(new Style(Theme.Accent)).Padding(1, 0).Expand();
    }

    private static List<string> SectionHelp(TuiPage page, int width)
    {
        var lines = new List<string> { "" };
        var title = $"{page.Icon} {page.Title}";
        lines.Add($"[bold]{Markup.Escape(title)}[/]{(page.Subtitle.Length > 0 && title.Length + page.Subtitle.Length + 3 < width ? $"  [grey]{Markup.Escape(page.Subtitle)}[/]" : "")}");
        var about = HelpText.About(page.Title);
        if (about.Length > 0) lines.AddRange(MarkdownText.Render(about, width));
        lines.Add("");

        var actions = page.Actions;
        if (actions.Count == 0)
        {
            lines.Add("[grey]Nothing to do here right now.[/]");
            return lines;
        }
        lines.Add($"[{Theme.Hex(Theme.Dim(Theme.Accent, 0.5))}]{new string('─', width)}[/]");
        if (page.ItemCount > 0) lines.Add("[grey]Actions work on the row selected in the list; ↑↓ there picks another.[/]");
        lines.Add("");
        foreach (var a in actions)
        {
            var color = a.Danger ? Theme.Bad : Theme.Accent;
            var label = a.Label.Length > width - 6 ? a.Label[..(width - 7)] + "…" : a.Label;
            lines.Add($"{Draw.Cap(char.ToLowerInvariant(a.Key).ToString(), color)} [bold]{Markup.Escape(label)}[/]");
            var text = HelpText.Action(page.Title, a) ?? a.Hint ?? "";
            if (text.Length > 0) lines.AddRange(MarkdownText.Render(text, width - 4).Select(l => "    " + l));
            var tags = new List<string>();
            if (a.Danger) tags.Add($"[{Theme.Hex(Theme.Bad)}]⚠ changes or removes data, asks first[/]");
            if (a.Quick) tags.Add("[grey]runs right away[/]");
            if (HelpText.Action(page.Title, a) != null && a.Hint != null && a.Hint.Length < width - 10) tags.Add($"[grey]{Markup.Escape(a.Hint)}[/]");
            if (tags.Count > 0) lines.Add("    " + string.Join("[grey] · [/]", tags));
            lines.Add("");
        }
        return lines;
    }

    private static List<string> KeysHelp(int width)
    {
        var lines = new List<string> { "" };
        const int keyWidth = 18;
        foreach (var (k, v) in KeyRows)
        {
            var desc = MarkdownText.Render(v, Math.Max(20, width - keyWidth - 1));
            for (var i = 0; i < desc.Count; i++)
                lines.Add(i == 0 ? $"[bold]{Markup.Escape(k.PadRight(keyWidth))}[/] {desc[i]}" : new string(' ', keyWidth + 1) + desc[i]);
        }
        lines.Add("");
        lines.Add($"[grey]Themes: {Markup.Escape(string.Join(", ", Theme.Palettes.Select(p => p.Name)))}.[/]");
        foreach (var note in new[]
                 {
                     "FEATHERCLI_THEME=<name> picks a theme for one run · FEATHERCLI_NO_MOUSE=1 keeps your terminal's own text selection · FEATHERCLI_NO_ANIMATION=1 stops the colour drift.",
                     $"Everything is logged to {InstallLog.Path}. install.bash stays the supported installer while this one is experimental.",
                 })
            lines.AddRange(MarkdownText.Render(note, width).Select(l => $"[grey]{Markup.Escape(Markup.Remove(l))}[/]"));
        return lines;
    }
}
