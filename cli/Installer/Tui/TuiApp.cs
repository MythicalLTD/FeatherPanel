using FeatherCli.Core.Update;
using FeatherCli.Installer.Core;
using FeatherCli.Installer.Platform;
using FeatherCli.Installer.Tui.Pages;
using FeatherCli.Installer.Ui;
using Spectre.Console;
using Spectre.Console.Rendering;

namespace FeatherCli.Installer.Tui;

/// <summary>
/// Full-screen dashboard: section sidebar, live page content with its actions, key hints.
/// Actions drop back to the normal terminal (prompts, progress) and return here when done.
/// </summary>
public sealed class TuiApp
{
    private enum Focus { Nav, Items, Actions }
    private bool _compact;
    private int _scroll;
    private Scrollable? _content;
    /// <summary>The content drawn last frame: Total/Viewport are only known after rendering.</summary>
    private Scrollable? _drawn;

    private readonly AppState _app;
    private readonly List<TuiPage> _pages;
    private int _page;
    private int _action;
    private Focus _focus = Focus.Nav;
    private int _frame;
    private string? _toast;
    private DateTime _toastUntil;
    private bool _help;
    private string? _publicIp;
    /// <summary>Last frame drawn and the sidebar width, for turning a click position into a target.</summary>
    private IRenderable? _lastFrame;
    private int _navWidth = 30;

    public TuiApp(AppState app)
    {
        _app = app;
        _pages = new List<TuiPage>
        {
            new OverviewPage(app),
            new PanelPage(app),
            new WingsPage(app),
            new DaemonsPage(app),
            new AccessPage(app),
            new CertificatesPage(app),
            new BackupsPage(app),
            new DatabasesPage(app),
            new SettingsPage(app),
            new HealthPage(app),
            new LogsPage(app),
        };
    }

    public async Task RunAsync()
    {
        // Ctrl+C inside `docker compose logs -f` etc. should stop that command, not the installer.
        ConsoleCancelEventHandler keepAlive = (_, e) => e.Cancel = true;
        Console.CancelKeyPress += keepAlive;
        _ = Task.Run(async () => { using (InstallLog.Mute()) _publicIp = (await SystemInfo.DetectPublicIpsAsync()).V4; });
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
        TermInput.EnableMouse();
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
                        while (TermInput.Available && chosen == null && !quit)
                        {
                            var input = TermInput.Read();
                            if (input is MouseEvent mouse) chosen = HandleMouse(mouse);
                            else (chosen, quit) = HandleKey((ConsoleKeyInfo)input);
                        }

                        var size = (Console.WindowWidth, Console.WindowHeight);
                        if (size != lastSize)
                        {
                            Console.Write("\u001b[H\u001b[2J");
                            lastSize = size;
                        }

                        Current.Refresh();
                        if (_frame % 50 == 0) _pages[0].Refresh(); // keeps nav badges fresh
                        _lastFrame = Frame();
                        ctx.UpdateTarget(_lastFrame);
                        _frame++;
                        await Task.Delay(60);
                    }
                });
        }
        finally
        {
            TermInput.DisableMouse();
            Console.Write("\u001b[?25h\u001b[?1049l");
        }
        return chosen;
    }

    private TuiPage Current => _pages[_page];

    private (TuiAction?, bool) HandleKey(ConsoleKeyInfo key)
    {
        if (_help)
        {
            _help = false;
            return (null, false);
        }

        var actions = Current.Actions;
        switch (key.Key)
        {
            case ConsoleKey.Q when _focus == Focus.Nav:
            case ConsoleKey.Escape when _focus == Focus.Nav:
                return (null, true);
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
            case ConsoleKey.F5:
                Current.Refresh(force: true);
                Toast("Refreshing…");
                return (null, false);
        }

        if (key.KeyChar == '?')
        {
            _help = true;
            return (null, false);
        }
        if (key.KeyChar == 'R')
        {
            Current.Refresh(force: true);
            Toast("Refreshing…");
            return (null, false);
        }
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

    /// <summary>
    /// Clicks: a section in the sidebar opens it, an action runs it, a row in a list selects it.
    /// The click position is matched against the text of the last frame, so layout changes need no bookkeeping.
    /// </summary>
    private TuiAction? HandleMouse(MouseEvent m)
    {
        if (_help)
        {
            if (m.LeftClick) _help = false;
            return null;
        }
        var inNav = m.X < _navWidth;
        if (m.Wheel != 0)
        {
            if (inNav) SelectPage(Math.Clamp(_page + m.Wheel, 0, _pages.Count - 1));
            else if (Current.ItemCount > 0)
            {
                Current.Selected = Math.Clamp(Current.Selected + m.Wheel, 0, Current.ItemCount - 1);
                _focus = Focus.Items;
            }
            else _scroll = Math.Clamp((_drawn?.Offset ?? _scroll) + 3 * m.Wheel, 0, Math.Max(0, (_drawn?.Total ?? 0) - (_drawn?.Viewport ?? 0)));
            return null;
        }
        if (!m.LeftClick || _lastFrame == null) return null;

        var lines = Widgets.TextLines(_lastFrame, Console.WindowWidth);
        if (m.Y < 0 || m.Y >= lines.Count) return null;
        var line = lines[m.Y];

        if (inNav)
        {
            for (var i = 0; i < _pages.Count; i++)
            {
                if (!line.Contains($"{_pages[i].Icon}  {_pages[i].Title}")) continue;
                if (i == _page && _focus == Focus.Nav) _focus = NextFocus() == Focus.Nav ? Focus.Nav : NextFocus();
                else
                {
                    SelectPage(i);
                    _focus = Focus.Nav;
                }
                return null;
            }
            return null;
        }

        var actionsRow = lines.FindIndex(l => l.Contains("── actions ─"));
        var actions = Current.Actions;
        if (actionsRow >= 0 && m.Y > actionsRow)
        {
            for (var i = 0; i < actions.Count; i++)
            {
                var a = actions[i];
                var label = a.Label.Length > 10 ? a.Label[..10] : a.Label;
                var k = char.ToLowerInvariant(a.Key);
                // Drawn as a key cap plus label (" i  Install …"), or filled when selected (" i Install …").
                if (!Widgets.Hit(line, $" {k}  {label}", m.X) && !Widgets.Hit(line, $" {k} {label}", m.X)) continue;
                _focus = Focus.Actions;
                _action = i;
                return a;
            }
            return null;
        }

        if (Current.ItemCount > 0 && Current.ItemAt(lines, m.Y) is { } item)
        {
            Current.Selected = Math.Clamp(item, 0, Current.ItemCount - 1);
            _focus = Focus.Items;
        }
        return null;
    }

    private Scrollable NextContent(IRenderable content)
    {
        if (_content is { Total: > 0 }) _drawn = _content;
        return _content = new Scrollable(content, _scroll);
    }

    private void Scroll(int pages)
    {
        // Clamp against what was drawn last frame; Scrollable clamps again on the next render.
        var step = Math.Max(3, (_drawn?.Viewport ?? 10) - 2);
        var max = Math.Max(0, (_drawn?.Total ?? 0) - (_drawn?.Viewport ?? 0));
        _scroll = Math.Clamp((_drawn?.Offset ?? _scroll) + pages * step, 0, max);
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

    private void Toast(string message, int seconds = 3)
    {
        _toast = message;
        _toastUntil = DateTime.UtcNow.AddSeconds(seconds);
    }

    private async Task RunActionAsync(TuiAction action)
    {
        AnsiConsole.Clear();
        Banner.Section($"{Current.Title} · {action.Label}");
        var ok = true;
        var cancelled = false;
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

        if (!cancelled && (!action.Quick || !ok)) Ask.Pause("Press Enter to go back");
        _app.Config = InstallerConfig.Load();
        foreach (var p in _pages) p.Refresh(force: true);
        Toast(cancelled ? $"{action.Label} cancelled" : ok ? $"✓ {action.Label}" : $"✗ {action.Label} failed", 4);
    }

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
        layout["nav"].Update(Nav());
        layout["main"].Update(_help ? Help() : Main(ctx));
        layout["footer"].Update(Footer());
        return new FixedHeight(layout, height);
    }

    private IRenderable Header(int width)
    {
        var s = _app.System;
        var left = $" {Theme.GradientText("◆ FeatherPanel", _frame / 70.0, bold: true)}{(width >= 100 ? " [grey]control center[/]" : "")}";
        var parts = new List<string> { Environment.MachineName };
        if (width >= 110) parts.Add(s.OsPrettyName);
        parts.Add(_publicIp ?? "…");
        parts.Add(DateTime.Now.ToString("HH:mm:ss"));
        var right = $"[grey]{Markup.Escape(string.Join(" · ", parts))}[/] ";
        var grid = new Grid().AddColumn(new GridColumn().NoWrap()).AddColumn(new GridColumn().RightAligned().NoWrap());
        grid.AddRow(new Markup(left), new Markup(right));
        var rule = new Rule().RuleStyle(new Style(Theme.Muted));
        return new Rows(grid, rule);
    }

    private IRenderable Nav()
    {
        var rows = new List<IRenderable> { new Text("") };
        for (var i = 0; i < _pages.Count; i++)
        {
            var p = _pages[i];
            var selected = i == _page;
            var num = i < 9 ? (i + 1).ToString() : i == 9 ? "0" : " ";
            var badge = p.IsLoading && !p.Loaded ? Badge.Busy : p.Badge;
            var title = Markup.Escape(p.Title);
            if (selected)
            {
                var bar = _focus == Focus.Nav ? $"[{Theme.Hex(Theme.At(_frame / 30.0))}]▌[/]" : "[grey]▌[/]";
                var fill = _focus == Focus.Nav ? "grey23" : "grey15";
                var pad = new string(' ', Math.Max(1, _navWidth - 13 - title.Length));
                rows.Add(new Markup($"{bar}[bold {Theme.Hex(Theme.Accent)} on {fill}] {p.Icon}  {title}{pad}[/]{Draw.Dot(badge, _frame)}"));
            }
            else
            {
                rows.Add(new Markup($" [grey]{num}[/] {p.Icon}  {title} {Draw.Dot(badge, _frame)}"));
            }
        }
        rows.Add(new Text(""));
        rows.Add(new Markup($" [grey]feathercli {Markup.Escape(UpdateService.CurrentVersion.Split('+')[0])}[/]"));
        rows.Add(new Markup(_compact ? " [grey]experimental[/]" : " [grey]experimental installer[/]"));
        return new Panel(new Rows(rows)).Border(BoxBorder.Rounded).BorderStyle(new Style(_focus == Focus.Nav ? Theme.Accent : Theme.Muted)).Expand();
    }

    private IRenderable Main(RenderContext ctx)
    {
        var page = Current;
        page.ItemsFocused = _focus == Focus.Items;
        page.Selected = Math.Clamp(page.Selected, 0, Math.Max(0, page.ItemCount - 1));
        if (_focus == Focus.Items && page.ItemCount == 0) _focus = Focus.Nav;
        IRenderable content;
        if (!page.Loaded) content = new Markup("[grey]…[/]");
        else if (page.LoadError != null) content = new Markup($"[red]Could not load: {Markup.Escape(page.LoadError)}[/]");
        else
        {
            try { content = page.Render(ctx); }
            catch (Exception ex) { content = new Markup($"[red]{Markup.Escape(ex.Message)}[/]"); }
        }
        if (!page.Loaded || page.IsLoading)
            content = new Rows(content, new Text(""), new Markup($"[{Theme.Hex(Theme.At(_frame / 25.0))}]{Theme.SpinnerFrames[_frame % Theme.SpinnerFrames.Length]}[/] [grey]updating…[/]"));

        var actions = page.Actions;
        var list = new List<IRenderable>();
        if (actions.Count > 0)
        {
            list.Add(new Rule($"[grey]actions[/]").LeftJustified().RuleStyle(new Style(Theme.Muted)));
            var grid = new Grid().AddColumn(new GridColumn().NoWrap()).AddColumn(new GridColumn().NoWrap());
            var half = (actions.Count + 1) / 2;
            for (var i = 0; i < half; i++)
            {
                var a = ActionCell(actions, i);
                var b = i + half < actions.Count ? ActionCell(actions, i + half) : "";
                grid.AddRow(new Markup(a).Overflow(Overflow.Ellipsis), new Markup(b).Overflow(Overflow.Ellipsis));
            }
            list.Add(grid);
        }

        var subtitle = page.Subtitle.Length > 0 ? $" [grey]{Markup.Escape(page.Subtitle)}[/]" : "";
        var body = new Layout("page").SplitRows(
            new Layout("content").Update(NextContent(content)),
            new Layout("actions").Size(actions.Count == 0 ? 0 : (actions.Count + 1) / 2 + 1).Update(new Unbounded(new Rows(list))));

        return new Panel(body)
            .Header($" {page.Icon} [bold]{Markup.Escape(page.Title)}[/]{subtitle} ")
            .Border(BoxBorder.Rounded)
            .BorderStyle(new Style(_focus != Focus.Nav ? Theme.Accent : Theme.Muted))
            .Padding(1, 0)
            .Expand();
    }

    /// <summary>An action as a small button: a key cap, then the label. Selected actions fill with the accent.</summary>
    private string ActionCell(IReadOnlyList<TuiAction> actions, int i)
    {
        var a = actions[i];
        var selected = _focus == Focus.Actions && i == _action;
        var keyChar = char.ToLowerInvariant(a.Key);
        var label = Markup.Escape(a.Label);
        var hint = a.Hint != null && !_compact ? $" [grey]{Markup.Escape(a.Hint)}[/]" : "";
        var cap = a.Danger ? Theme.Hex(Theme.Bad) : Theme.Hex(Theme.Accent);
        if (selected)
            return $"[black on {Theme.Hex(Theme.At(_frame / 40.0))}] {keyChar} {label} [/]{hint}  ";
        return $"[black on {cap}] {keyChar} [/][{(a.Danger ? "red" : "default")} on grey15] {label} [/]{hint}  ";
    }

    private IRenderable Footer()
    {
        var keys = (_focus, _compact) switch
        {
            (Focus.Nav, false) => "[grey]↑↓[/] sections  [grey]⏎/tab[/] actions  [grey]1-0[/] jump  [grey]R[/] refresh  [grey]?[/] help  [grey]q[/] quit",
            (Focus.Nav, true) => "[grey]↑↓[/] move  [grey]⏎[/] actions  [grey]?[/] help  [grey]q[/] quit",
            (Focus.Items, false) => "[grey]↑↓[/] select  [grey]⏎/tab[/] actions  [grey]letter[/] run on selected  [grey]esc[/] back  [grey]?[/] help",
            (Focus.Items, true) => "[grey]↑↓[/] select  [grey]⏎[/] actions  [grey]esc[/] back",
            (_, false) => "[grey]↑↓[/] choose  [grey]⏎[/] run  [grey]letter[/] shortcut  [grey]esc/←[/] back  [grey]?[/] help",
            (_, true) => "[grey]↑↓[/] choose  [grey]⏎[/] run  [grey]esc[/] back",
        };
        var toast = _toast != null && DateTime.UtcNow < _toastUntil ? $"[bold]{Markup.Escape(_toast)}[/] " : "";
        if (toast.Length == 0 && _drawn is { } c && c.Total > c.Viewport && c.Viewport > 0)
        {
            var below = c.Total - c.Viewport - c.Offset;
            toast = below > 0 ? $"[{Theme.Hex(Theme.Accent)}]↓ {below} more[/] [grey]PgDn[/] " : "[grey]PgUp ↑[/] ";
        }
        if (TermInput.MouseEnabled) keys += _compact ? "  [grey]🖱[/] click" : "  [grey]🖱[/] click anything";
        var grid = new Grid().AddColumn().AddColumn(new GridColumn().RightAligned().NoWrap());
        grid.AddRow(new Markup(" " + keys), new Markup(toast));
        return grid;
    }

    private IRenderable Help()
    {
        var t = new Table().Border(TableBorder.Simple).BorderColor(Theme.Muted).AddColumn("key").AddColumn("does");
        foreach (var (k, v) in new[]
                 {
                     ("↑ ↓  j k", "move between sections or actions"),
                     ("⏎  →  tab", "open the action list of a section"),
                     ("letters", "run an action directly (shown left of each action)"),
                     ("1 … 9, 0", "jump to a section"),
                     ("esc  ←", "back to the sections"),
                     ("R  F5", "refresh the current section"),
                     ("PgUp PgDn", "scroll long sections (health, certificates, logs)"),
                     ("Ctrl+C", "stops a running log follow, not the installer"),
                     ("mouse", "click a section, a list row or an action; wheel scrolls (FEATHERCLI_NO_MOUSE=1 turns it off)"),
                     ("q", "quit"),
                 })
            t.AddRow($"[bold]{Markup.Escape(k)}[/]", v);
        return new Panel(new Rows(
                new Markup(Theme.GradientText("Keyboard", _frame / 50.0, bold: true)), t,
                new Markup("[grey]Everything is logged to /var/www/featherpanel/install.log. install.bash stays the supported installer while this one is experimental.[/]"),
                new Text(""), new Markup("[grey]press any key[/]")))
            .Border(BoxBorder.Rounded).BorderStyle(new Style(Theme.Accent)).Padding(2, 1).Expand();
    }
}
