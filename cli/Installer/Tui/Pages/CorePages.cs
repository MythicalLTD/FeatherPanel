using FeatherCli.Installer.Core;
using FeatherCli.Installer.Flows;
using FeatherCli.Installer.Platform;
using FeatherCli.Installer.Services;
using FeatherCli.Installer.Ui;
using Spectre.Console;
using Spectre.Console.Rendering;

namespace FeatherCli.Installer.Tui.Pages;

/// <summary>One step of the getting-started checklist on the overview.</summary>
public sealed record SetupStep(string Label, bool Done, string Hint, Func<Task> Run, bool Optional = false);

/// <summary>Live dashboard: host charts, a getting-started checklist, and a tile per component.</summary>
public sealed class OverviewPage(AppState app) : TuiPage(app)
{
    public override string Title => "Overview";
    public override string Icon => "◈";
    public override string Subtitle => "live";
    public override TimeSpan RefreshEvery => TimeSpan.FromSeconds(2);

    private HostStats? _host;
    private (double cpu, double mem, double disk) _shown;
    private IReadOnlyList<ContainerStat> _containers = Array.Empty<ContainerStat>();
    private bool _wings, _wingsActive, _wingsConfigured, _tunnel;
    private TunnelStatus? _tunnelStatus;
    private readonly Dictionary<Daemon, DaemonStatus> _daemons = new();
    private CertInfo? _nextCert;
    private IReadOnlyList<CertInfo> _certs = Array.Empty<CertInfo>();
    private IReadOnlyList<ServiceRow> _units = Array.Empty<ServiceRow>();
    private int _certCount;
    private bool _domainHasCert;
    private ArchiveFile? _lastBackup;
    private Schedule _backupSchedule;
    private bool _offsite;
    private string? _domain;
    private DateTime _slowRefresh = DateTime.MinValue;
    private DateTime _panelRefresh = DateTime.MinValue;
    private PanelDb.Counts? _counts;
    private string? _panelVersion, _panelName;
    private IReadOnlyList<PanelRelease> _releases = Array.Empty<PanelRelease>();
    private bool _devImages;
    private readonly Dictionary<string, History> _containerCpu = new();

    /// <summary>Samples every refresh (2 s), so the charts cover the last ~5 minutes. The sidebar reads them too.</summary>
    public History Cpu { get; } = new();
    public History Mem { get; } = new();
    public History Rx { get; } = new();
    public History Tx { get; } = new();

    public bool PanelInstalled => DockerPanelService.IsInstalled || SourcePanelService.Mode() == "source";
    public int Running => _containers.Count(c => c.State == "running");

    public override Badge Badge => !PanelInstalled ? Badge.None
        : _containers.Count > 0 && Running == _containers.Count ? Badge.Good
        : Running > 0 ? Badge.Warn : SourcePanelService.Mode() == "source" ? Badge.Good : Badge.Bad;

    /// <summary>Short status words for the header: panel, wings and certificates.</summary>
    public IEnumerable<(string Label, Badge State)> Chips()
    {
        if (_host == null) yield break;
        yield return ("panel", Badge);
        if (_wings) yield return ("wings", _wingsActive ? Badge.Good : Badge.Bad);
        if (_tunnelStatus?.CloudflaredInstalled == true) yield return ("tunnel", _tunnel ? Badge.Good : Badge.Bad);
        if (_nextCert != null) yield return ("tls", _nextCert.DaysLeft > 14 ? Badge.Good : _nextCert.DaysLeft > 0 ? Badge.Warn : Badge.Bad);
    }

    // After an action (first-run setup, backup, renewal) the slow parts must not wait out their 15 s / 60 s throttle,
    // or the checklist and the panel card keep showing the old state.
    protected override void OnForcedRefresh() => _slowRefresh = _panelRefresh = DateTime.MinValue;

    protected override async Task LoadAsync()
    {
        _host = LiveStats.Host();
        var (rx, tx) = LiveStats.Network();
        Cpu.Add(_host.CpuPercent);
        Mem.Add(_host.MemTotalMb == 0 ? 0 : 100.0 * _host.MemUsedMb / _host.MemTotalMb);
        Rx.Add(rx);
        Tx.Add(tx);
        if (DateTime.UtcNow - _slowRefresh < TimeSpan.FromSeconds(15)) return;
        _slowRefresh = DateTime.UtcNow;
        _containers = await LiveStats.PanelContainersAsync();
        foreach (var c in _containers)
        {
            if (!_containerCpu.TryGetValue(c.Service, out var hist)) _containerCpu[c.Service] = hist = new History(24);
            hist.Add(ParsePercent(c.Cpu));
        }
        if (Running > 0 && DateTime.UtcNow - _panelRefresh > TimeSpan.FromSeconds(60))
        {
            _panelRefresh = DateTime.UtcNow;
            _counts = await PanelDb.CountsAsync() ?? _counts;
            try
            {
                using var api = new PanelApi(App.Config.PanelPort);
                using var cts = new CancellationTokenSource(TimeSpan.FromSeconds(4));
                var settings = await api.PublicSettingsAsync(cts.Token);
                _panelVersion = settings.GetValueOrDefault("app_version") ?? _panelVersion;
                _panelName = settings.GetValueOrDefault("app_name") ?? _panelName;
            }
            catch (Exception ex) when (ex is HttpRequestException or OperationCanceledException or System.Text.Json.JsonException)
            {
                // The API is still booting; keep what we had.
            }
            _devImages = DockerPanelService.ComposeUsesDev();
            if (!_devImages) _releases = await ChangelogService.ReleasesAsync(); // cached for an hour, never throws on network errors
        }
        _wings = WingsService.IsInstalled;
        _wingsActive = _wings && await Shell.ServiceActiveAsync("featherwings");
        _wingsConfigured = File.Exists(WingsBackupService.ConfigFile);
        _tunnelStatus = await CloudflareService.StatusAsync();
        _tunnel = _tunnelStatus.ServiceActive;
        foreach (var d in Daemon.All.Where(d => d != Daemon.Cli)) _daemons[d] = await DaemonService.StatusAsync(d);
        var certs = CertificateService.List();
        _certs = certs;
        _units = await ServiceControl.UnitsAsync();
        _certCount = certs.Count;
        _nextCert = certs.OrderBy(c => c.NotAfter).FirstOrDefault();
        _lastBackup = PanelBackupService.List().FirstOrDefault(a => a.Kind == ArchiveKind.Backup);
        _domain = ReverseProxyService.FindConfiguredDomain() ?? EnvFile.Get("CF_HOSTNAME");
        _domainHasCert = _domain != null && certs.Any(c => c.DaysLeft > 0 && (c.Name == _domain || c.Names.Contains(_domain)));
        _backupSchedule = MaintenanceService.Current(App.Config, MaintenanceService.Backup);
        _offsite = OffsiteService.Configured(App.Config) != null;
    }

    /// <summary>
    /// What needs attention: certificates expiring within 14 days or expired, no recent backup, a nearly full disk,
    /// stopped services. Worst first. The dashboard shows them as a banner, red dots and the F4 list.
    /// </summary>
    public IReadOnlyList<Alert> Alerts
    {
        get
        {
            var list = new List<Alert>();
            if (_host is not { } h) return list;
            if (h.DiskTotalGb > 0)
            {
                var pct = 100.0 * h.DiskUsedGb / h.DiskTotalGb;
                if (pct >= 90) list.Add(new Alert(Badge.Bad, $"Disk {pct:0}% full ({h.DiskTotalGb - h.DiskUsedGb} GB free)", "Health"));
            }
            if (h.MemTotalMb > 0 && 100.0 * h.MemUsedMb / h.MemTotalMb >= 95) list.Add(new Alert(Badge.Warn, "Memory almost full", "Health"));

            var renew = RenewAction;
            var expired = _certs.Where(c => c.DaysLeft < 0).OrderByDescending(c => c.NotAfter).ToList();
            if (expired.Count == 1) list.Add(new Alert(Badge.Bad, $"Certificate {expired[0].Name} expired {-expired[0].DaysLeft}d ago", "Certificates", renew));
            else if (expired.Count > 1) list.Add(new Alert(Badge.Bad, $"{expired.Count} certificates expired ({string.Join(", ", expired.Take(2).Select(c => c.Name))}{(expired.Count > 2 ? ", …" : "")})", "Certificates", renew));
            foreach (var c in _certs.Where(c => c.DaysLeft is >= 0 and <= CertificateService.DueDays).OrderBy(c => c.DaysLeft))
                list.Add(new Alert(c.DaysLeft <= 3 ? Badge.Bad : Badge.Warn, $"Certificate {c.Name} expires in {c.DaysLeft}d", "Certificates", renew));
            if (UpdateAvailable is { } upd)
                list.Add(new Alert(upd.Security ? Badge.Bad : Badge.Warn,
                    $"FeatherPanel {upd.Latest} is out (this server runs {ChangelogService.Display(_panelVersion!)}){(upd.Security ? " · security fixes" : "")}", "Panel",
                    new TuiAction('u', $"Update to {upd.Latest}", () => Ops.UpdatePanelAsync(App))));

            if (PanelInstalled)
            {
                var backup = new TuiAction('b', "Back up panel now", () => Ops.PanelArchiveAsync(ArchiveKind.Backup));
                if (_lastBackup == null) list.Add(new Alert(Badge.Warn, "No panel backup yet", "Backups", backup));
                else if (DateTime.Now - _lastBackup.Created > TimeSpan.FromDays(7))
                    list.Add(new Alert(Badge.Warn, $"Last panel backup is {(int)(DateTime.Now - _lastBackup.Created).TotalDays} days old", "Backups", backup));
                var down = _containers.Where(c => c.State != "running").Select(c => c.Service).ToList();
                if (down.Count > 0 && SourcePanelService.Mode() != "source")
                    list.Add(new Alert(Badge.Bad, $"Panel container{(down.Count > 1 ? "s" : "")} down: {string.Join(", ", down)}", "Services",
                        new TuiAction('s', "Start the panel containers", () => Ops.ComposeAsync("up"))));
            }
            if (_wings && !_wingsActive)
                list.Add(new Alert(Badge.Bad, "Wings is stopped", "Daemons",
                    new TuiAction('r', "Start Wings", () => Shell.RunAsync("systemctl", new[] { "start", "featherwings" }))));
            if (!PanelInstalled && HostIntegrationService.UpdaterInstalled)
                list.Add(new Alert(Badge.Warn, "Host updater still installed without a panel; Panel → Remove leftovers", "Panel"));
            foreach (var u in _units.Where(u => u.State == "failed"))
                list.Add(new Alert(Badge.Bad, $"{u.ShortName} failed", "Services"));
            return list.OrderBy(a => a.Level == Badge.Bad ? 0 : 1).ToList();
        }
    }

    /// <summary>Renews every expired or soon-expiring certificate; shown on the overview and as the alerts' fix.</summary>
    private TuiAction RenewAction
    {
        get
        {
            var due = CertificateService.Due(_certs);
            var expired = due.Count(c => c.DaysLeft < 0);
            return new TuiAction('r', due.Count == 1 ? $"Renew {due[0].Name}" : $"Renew {due.Count} certificates",
                CertificateFlow.RenewDueAsync, expired > 0 ? $"{expired} expired" : "expiring soon");
        }
    }

    /// <summary>The newest stable release when it is newer than the running docker panel (not on dev images).</summary>
    public (string Latest, bool Security)? UpdateAvailable
    {
        get
        {
            if (_devImages || _panelVersion == null || _releases.Count == 0 || !DockerPanelService.IsInstalled) return null;
            var newer = ChangelogService.Newer(_releases, _panelVersion);
            if (newer.Count == 0 || ChangelogService.Key(_panelVersion) == null) return null;
            return (_releases[0].Version, newer.Any(r => r.Security));
        }
    }

    /// <summary>The getting-started steps, in the order a new server needs them.</summary>
    public IReadOnlyList<SetupStep> Steps => new List<SetupStep>
    {
        new("Install the panel", PanelInstalled, "docker or from source", () => Ops.InstallPanelAsync(App)),
        new("Create the admin account", !PanelInstalled ? false : _counts == null || _counts.Users > 0, "name, admin, features",
            () => OobeFlow.RunFromDashboardAsync(App.Config)),
        new("Give it a domain", _domain != null || _tunnel, "nginx, apache or a tunnel", () => InstallerApp.WebServerMenuAsync(App.Config), Optional: true),
        new("Turn on HTTPS", _tunnel || _domainHasCert, "free Let's Encrypt", async () => await CertificateFlow.IssueAsync(dns: false, domain: _domain), Optional: true),
        new("Add a Wings node", _wings && _wingsConfigured, "runs the game servers", () => _wings
            ? WingsFlow.ConfigureAsync(null)
            : WingsFlow.InstallAsync(App.System, App.Options, configure: true)),
        new("Schedule backups", _backupSchedule != Schedule.Off, "daily or weekly", () => Ops.ScheduleAsync(App, MaintenanceService.Backup)),
        new("Copy backups off-site", _offsite, "SSH / rsync to another box", () => Ops.OffsiteSetupAsync(App), Optional: true),
    };

    public SetupStep? NextStep => _host == null ? null : Steps.FirstOrDefault(s => !s.Done);

    public override IRenderable Render(RenderContext ctx)
    {
        if (_host is not { } h) return Loading(ctx, "Reading this server");

        // Ease the gauges toward the real value for a smooth animation.
        double Ease(double cur, double target) => cur + (target - cur) * 0.25;
        _shown = (Ease(_shown.cpu, h.CpuPercent / 100), Ease(_shown.mem, h.MemTotalMb == 0 ? 0 : (double)h.MemUsedMb / h.MemTotalMb),
            Ease(_shown.disk, h.DiskTotalGb == 0 ? 0 : (double)h.DiskUsedGb / h.DiskTotalGb));

        var wide = ctx.Width >= 84;
        var sideWidth = wide ? Math.Clamp(ctx.Width * 2 / 5, 34, 44) : ctx.Width - 2;
        var liveWidth = wide ? ctx.Width - 2 - sideWidth - 1 : ctx.Width - 2;

        var top = wide
            ? (IRenderable)new Grid().AddColumn(new GridColumn().Width(liveWidth).PadRight(1)).AddColumn(new GridColumn().Width(sideWidth).NoWrap())
                .AddRow(Live(h, ctx, liveWidth), Side(ctx, sideWidth))
            : new Rows(Live(h, ctx, liveWidth), Side(ctx, sideWidth));

        var uptime = $"up {(int)h.Uptime.TotalDays}d {h.Uptime.Hours}h {h.Uptime.Minutes}m";
        var title = new Grid().Expand().AddColumn(new GridColumn().NoWrap()).AddColumn(new GridColumn().RightAligned().NoWrap());
        title.AddRow(new Markup(Theme.GradientText("This server", ctx.Frame / 90.0, bold: true)),
            new Markup($"[grey]{uptime} · {h.Cpus} cores · {Markup.Escape(App.System.Machine)}[/]"));

        return PanelInstalled && _containers.Count > 0
            ? new Rows(title, top, PanelCard(ctx), Tiles(ctx))
            : new Rows(title, top, Tiles(ctx));
    }

    private static double ParsePercent(string value) =>
        double.TryParse(value.TrimEnd('%'), System.Globalization.NumberStyles.Float, System.Globalization.CultureInfo.InvariantCulture, out var v) ? v : 0;

    /// <summary>
    /// What the panel itself is doing: name and version, how many users, servers and nodes it manages, the size of
    /// its database, and CPU / memory per container with a short history.
    /// </summary>
    private IRenderable PanelCard(RenderContext ctx)
    {
        var accent = Theme.Hex(Theme.Accent);
        var rows = new List<IRenderable>();
        if (_counts is { } c)
        {
            string Stat(string glyph, int n, string label, string? extra = null) =>
                $"[{accent}]{glyph}[/] [bold]{n}[/] [grey]{label}{extra}[/]";
            var parts = new List<string>
            {
                Stat("◉", c.Users, c.Users == 1 ? "user" : "users"),
                Stat("▣", c.Servers, c.Servers == 1 ? "server" : "servers", c.Servers > 0 ? $" ({c.ServersRunning} running)" : null),
                Stat("⬢", c.Nodes, c.Nodes == 1 ? "node" : "nodes"),
                Stat("⛃", c.Databases, "databases"),
                $"[{accent}]⛁[/] [bold]{ServiceControl.Size(c.DbBytes)}[/] [grey]db[/]",
            };
            // Keep whole stats: drop from the end until the line fits instead of wrapping one in half.
            var fit = new List<string>();
            foreach (var part in parts)
            {
                if (Markup.Remove(string.Join("  ", fit.Append(part))).Length > ctx.Width - 8) break;
                fit.Add(part);
            }
            rows.Add(new Markup(string.Join("  ", fit)));
            if (c.Users == 0)
                rows.Add(new Markup($"[{Theme.Hex(Theme.Warn)}]No account yet.[/] [grey]Press[/] {Draw.Cap("g")} [grey]to create the admin and name the panel.[/]"));
        }
        else
        {
            rows.Add(new Markup("[grey]reading the panel database…[/]"));
        }

        // Containers in columns: name, a CPU sparkline and memory; on narrow screens just name and CPU.
        var nameWidth = Math.Min(14, _containers.Max(x => x.Service.Length));
        var inner = ctx.Width - 6;
        var full = nameWidth + 32;
        var compact = inner / (full + 2) < 2 && inner < 3 * (full + 2);
        var cols = compact ? Math.Clamp(inner / (nameWidth + 12), 1, 3) : Math.Clamp(inner / (full + 2), 1, 3);
        var cellWidth = inner / cols - 2;
        var spark = Math.Clamp(cellWidth - nameWidth - 22, 4, 14);
        var grid = new Grid();
        for (var i = 0; i < cols; i++) grid.AddColumn(new GridColumn().Width(cellWidth).NoWrap().PadRight(2));
        var cells = _containers.Select(x =>
        {
            var up = x.State == "running";
            var dot = up ? "[green]●[/]" : "[red]●[/]";
            var name = Markup.Escape(Draw.Clip(x.Service, nameWidth).PadRight(nameWidth));
            if (!up) return $"{dot} {name} [red]{Markup.Escape(x.State)}[/]";
            var cpu = ParsePercent(x.Cpu);
            if (compact) return $"{dot} {name} [bold]{cpu,4:0.0}%[/]";
            var hist = _containerCpu.GetValueOrDefault(x.Service)?.Values ?? Array.Empty<double>();
            return $"{dot} {name} {Draw.Spark(hist, spark, Math.Max(5, hist.DefaultIfEmpty(0).Max() * 1.2), ctx.Frame / 120.0)} [bold]{cpu,4:0.0}%[/] [grey]{Markup.Escape(Draw.Clip(x.Mem, 9))}[/]";
        }).ToList();
        foreach (var chunk in cells.Chunk(cols))
            grid.AddRow(chunk.Concat(Enumerable.Repeat("", cols - chunk.Length)).ToArray());
        rows.Add(grid);

        var name = _panelName ?? _counts?.AppName ?? "FeatherPanel";
        var header = $" {Theme.GradientText(name, ctx.Frame / 90.0, bold: true)}" +
                     (_panelVersion != null ? $" [grey]v{Markup.Escape(_panelVersion)}[/]" : "") +
                     (UpdateAvailable is { } upd ? $" [{Theme.Hex(upd.Security ? Theme.Bad : Theme.Warn)}]→ {Markup.Escape(upd.Latest)} available[/]" : "") +
                     (_counts?.AppUrl is { } url ? $" [grey]· {Markup.Escape(Draw.Clip(url.Replace("https://", "").Replace("http://", ""), 40))}[/]" : "") + " ";
        return new Panel(new Rows(rows)).Header(header)
            .Border(BoxBorder.Rounded).BorderStyle(new Style(Badge == Badge.Good ? Theme.Dim(Theme.Accent, 0.5) : Badge == Badge.Warn ? Theme.Warn : Theme.Bad))
            .Padding(1, 0).Expand();
    }

    private IRenderable Live(HostStats h, RenderContext ctx, int width)
    {
        var inner = width - 4;
        var gw = Math.Clamp(inner / 3, 8, 24);
        var chartWidth = Math.Max(8, inner - 6);
        var phase = ctx.Frame / 120.0;
        var rows = new List<IRenderable>();

        var grid = new Grid().AddColumn(new GridColumn().NoWrap().PadRight(1)).AddColumn(new GridColumn().NoWrap());
        grid.AddRow("[grey]cpu [/]", Draw.Gauge(_shown.cpu, gw, $"[bold]{h.CpuPercent,3:0}%[/] [grey]load {h.Load1:0.00}[/]"));
        // Scale to recent load so an idle server still shows movement; the gauge above gives the absolute value.
        var cpuScale = Math.Clamp(Cpu.Max * 1.25, 10, 100);
        foreach (var line in Draw.Chart(Cpu.Values, chartWidth, 2, cpuScale, phase)) grid.AddRow("", line);
        grid.AddRow("[grey]ram [/]", Draw.Gauge(_shown.mem, gw, $"[bold]{h.MemUsedMb / 1024.0:0.0}[/][grey]/{h.MemTotalMb / 1024.0:0.0} GB[/]"));
        grid.AddRow("", Draw.Spark(Mem.Values, chartWidth, 100, phase));
        grid.AddRow("[grey]disk[/]", Draw.Gauge(_shown.disk, gw, $"[bold]{h.DiskUsedGb}[/][grey]/{h.DiskTotalGb} GB[/]"));
        var netMax = Math.Max(Math.Max(Rx.Max, Tx.Max), 64 * 1024);
        var half = Math.Max(4, (chartWidth - 26) / 2);
        grid.AddRow("[grey]net [/]",
            $"[green]↓[/] {LiveStats.Rate(Rx.Last),-10} {Draw.Spark(Rx.Values, half, netMax, phase)} [{Theme.Hex(Theme.Accent)}]↑[/] {LiveStats.Rate(Tx.Last),-10} {Draw.Spark(Tx.Values, half, netMax, phase + 0.3)}");
        rows.Add(grid);

        return new Panel(new Rows(rows))
            .Header($" [grey]live · last {Math.Max(1, Cpu.Values.Count * 2 / 60)}m[/] ")
            .Border(BoxBorder.Rounded).BorderStyle(new Style(Theme.Muted)).Padding(1, 0).Expand();
    }

    /// <summary>The checklist until every required step is done; after that, the latest dashboard activity.</summary>
    private IRenderable Side(RenderContext ctx, int width)
    {
        var steps = Steps;
        var done = steps.Count(s => s.Done);
        var required = steps.Where(s => !s.Optional).All(s => s.Done);
        var rows = new List<IRenderable>();
        if (!required || done < steps.Count && ActivityLog.Recent(1).Count == 0)
        {
            var next = steps.FirstOrDefault(s => !s.Done);
            rows.Add(new Markup($"{Draw.Gauge((double)done / steps.Count, Math.Max(6, width - 14))} [bold]{done}[/][grey]/{steps.Count}[/]"));
            foreach (var s in steps)
            {
                var label = Markup.Escape(Draw.Clip(s.Label, width - 8));
                if (s.Done) rows.Add(new Markup($"[green]✓[/] [grey]{label}[/]"));
                else if (s == next) rows.Add(new Markup($"[{Theme.Hex(Theme.At(ctx.Frame / 40.0))}]▸[/] [bold]{label}[/]"));
                else rows.Add(new Markup($"[grey]○ {label}[/]{(s.Optional && s.Label.Length + 13 <= width - 4 ? " [grey35]optional[/]" : "")}"));
            }
            if (next != null) rows.Add(new Markup($"[grey]press[/] {Draw.Cap("g")} [grey]for the next step[/]"));
            return new Panel(new Rows(rows)).Header(" [bold]getting started[/] ")
                .Border(BoxBorder.Rounded).BorderStyle(new Style(Theme.Accent)).Padding(1, 0).Expand();
        }

        var recent = ActivityLog.Recent(6);
        if (recent.Count == 0) rows.Add(new Markup("[green]✓[/] [grey]All set. Things you run here show up in this list.[/]"));
        foreach (var e in recent)
        {
            var mark = e.Cancelled ? "[grey]–[/]" : e.Ok ? "[green]✓[/]" : "[red]✗[/]";
            rows.Add(new Markup($"{mark} {Markup.Escape(Draw.Clip(e.Action, width - 16))} [grey]{Draw.Ago(e.At)}[/]").Overflow(Overflow.Ellipsis));
        }
        if (done < steps.Count) rows.Add(new Markup($"[grey]{steps.Count - done} optional step(s) left ·[/] {Draw.Cap("g")}"));
        return new Panel(new Rows(rows)).Header(" [bold]recent activity[/] [grey]F3[/] ")
            .Border(BoxBorder.Rounded).BorderStyle(new Style(Theme.Muted)).Padding(1, 0).Expand();
    }

    private IRenderable Tiles(RenderContext ctx)
    {
        var perRow = ctx.Width >= 70 ? 3 : 2;
        var tw = Math.Max(18, (ctx.Width - 2 - 2 * (perRow - 1)) / perRow);
        var tileText = tw - 4;
        var mode = SourcePanelService.Mode();
        var panelTile = !PanelInstalled
            ? Draw.Tile("Panel", Badge.None, ctx.Frame, "[grey]not installed[/]", $"[grey]press[/] {Draw.Cap("i")} [grey]to install[/]")
            : Draw.Tile("Panel", Badge, ctx.Frame,
                mode == "source" ? "[green]source install[/]" : $"{Running}/{_containers.Count} containers up",
                _domain != null ? $"[link=https://{_domain}]{Markup.Escape(Draw.Clip(_domain, tileText))}[/]" : $"[grey]port {App.Config.PanelPort}[/]");
        var wingsTile = Draw.Tile("Wings", !_wings ? Badge.None : _wingsActive ? Badge.Good : Badge.Bad, ctx.Frame,
            !_wings ? "[grey]not installed[/]" : _wingsActive ? "[green]running[/]" : "[red]stopped[/]",
            _wingsConfigured ? "[grey]configured[/]" : _wings ? "[yellow]not configured[/]" : "");
        var tunnelTile = Draw.Tile("Cloudflare", _tunnelStatus?.CloudflaredInstalled != true ? Badge.None : _tunnel ? Badge.Good : Badge.Bad, ctx.Frame,
            _tunnelStatus?.CloudflaredInstalled != true ? "[grey]no tunnel[/]" : _tunnel ? "[green]tunnel up[/]" : "[red]tunnel down[/]",
            Markup.Escape(Draw.Clip(_tunnelStatus?.Hostname ?? "", tileText)));
        var certTile = Draw.Tile("Certificates", _nextCert == null ? Badge.None : _nextCert.DaysLeft > 14 ? Badge.Good : _nextCert.DaysLeft > 0 ? Badge.Warn : Badge.Bad, ctx.Frame,
            _certCount == 0 ? "[grey]none[/]" : $"{_certCount} on this server",
            _nextCert == null ? "" : _nextCert.DaysLeft < 0
                ? $"[red]{Markup.Escape(Draw.Clip(_nextCert.Name, tileText - 14))} expired[/]"
                : $"[grey]{Markup.Escape(Draw.Clip(_nextCert.Name, tileText - 6))} {_nextCert.DaysLeft}d[/]");

        var installed = _daemons.Where(d => d.Value.Installed).ToList();
        var daemonTile = Draw.Tile("Daemons", installed.Count == 0 ? Badge.None : installed.All(d => d.Value.Active) ? Badge.Good : Badge.Warn, ctx.Frame,
            installed.Count == 0 ? "[grey]none installed[/]" : string.Join(" ", installed.Select(d => $"{(d.Value.Active ? "[green]●[/]" : "[red]●[/]")} {Markup.Escape(d.Key.Title.Replace("Feather", ""))}")),
            installed.Count == 0 ? "[grey]Quilld Proxy Nest Tail[/]" : $"[grey]{installed.Count(d => d.Value.Active)}/{installed.Count} running[/]");
        var backupTile = Draw.Tile("Backups", _lastBackup == null ? (PanelInstalled ? Badge.Warn : Badge.None)
                : DateTime.Now - _lastBackup.Created > TimeSpan.FromDays(7) ? Badge.Warn : Badge.Good, ctx.Frame,
            _lastBackup == null ? "[grey]no panel backup yet[/]" : $"last {Draw.Ago(_lastBackup.Created)} [grey]· {PanelBackupService.Size(_lastBackup.Size)}[/]",
            _backupSchedule == Schedule.Off ? "[yellow]not scheduled[/]" : $"[grey]{_backupSchedule.ToString().ToLowerInvariant()}{(_offsite ? " · off-site" : "")}[/]");

        // Three tiles per row when there is room, two on narrow terminals.
        var tiles = new Grid();
        for (var i = 0; i < perRow; i++) tiles.AddColumn(new GridColumn().Width(tw));
        var all = new[] { panelTile, wingsTile, tunnelTile, certTile, daemonTile, backupTile };
        foreach (var row in all.Chunk(perRow)) tiles.AddRow(row);
        return tiles;
    }

    public override IReadOnlyList<TuiAction> Actions
    {
        get
        {
            var list = new List<TuiAction>();
            if (NextStep is { } next) list.Add(new('g', $"Next: {next.Label}", next.Run, next.Hint));
            list.Add(PanelInstalled
                ? new('u', UpdateAvailable is { } upd ? $"Update panel to {upd.Latest}" : "Update panel", () => Ops.UpdatePanelAsync(App), UpdateAvailable is { Security: true } ? "security fixes" : null)
                : new('i', "Install panel", () => Ops.InstallPanelAsync(App), "docker or source"));
            list.Add(new('w', WingsService.IsInstalled ? "Wings setup wizard" : "Install Wings", () => WingsService.IsInstalled
                ? WingsFlow.ConfigureAsync(null)
                : WingsFlow.InstallAsync(App.System, App.Options, configure: true)));
            if (CertificateService.Due(_certs).Count > 0) list.Add(RenewAction);
            list.Add(new('b', "Back up panel now", () => Ops.PanelArchiveAsync(ArchiveKind.Backup)));
            list.Add(new('h', "Health check", () => SystemFlow.DoctorAsync(App.System, App.Config)));
            list.Add(new('x', "Classic bash installer", () => BashBridge.RunInteractiveAsync(null, null), "install.bash"));
            return list;
        }
    }
}

public sealed class PanelPage(AppState app) : TuiPage(app)
{
    public override string Title => "Panel";
    public override string Icon => "▣";
    public override TimeSpan RefreshEvery => TimeSpan.FromSeconds(5);

    private IReadOnlyList<ContainerStat> _containers = Array.Empty<ContainerStat>();
    private string _mode = "unknown";
    private bool _responds;
    private string? _domain, _image;
    private bool _updaterActive, _pinned;

    public override string Subtitle => _mode switch { "docker" => "docker", "source" => "source install", _ => "" };

    public override Badge Badge => _mode == "unknown" ? Badge.None
        : _mode == "source" ? (_responds ? Badge.Good : Badge.Warn)
        : _containers.Count > 0 && _containers.All(c => c.State == "running") ? Badge.Good
        : _containers.Any(c => c.State == "running") ? Badge.Warn : Badge.Bad;

    protected override async Task LoadAsync()
    {
        _mode = DockerPanelService.IsInstalled || File.Exists(InstallerPaths.InstallModeFile) ? SourcePanelService.Mode() : "unknown";
        _containers = await LiveStats.PanelContainersAsync();
        _responds = await DockerPanelService.PanelRespondsAsync(App.Config.PanelPort);
        _domain = ReverseProxyService.FindConfiguredDomain() ?? EnvFile.Get("CF_HOSTNAME");
        _image = _containers.FirstOrDefault(c => c.Service.Contains("backend"))?.Image;
        _updaterActive = HostIntegrationService.UpdaterInstalled && await Shell.ServiceActiveAsync(HostIntegrationService.UpdaterUnit);
        _pinned = File.Exists(DockerPanelService.RollbackFile);
    }

    public override IRenderable Render(RenderContext ctx)
    {
        if (_mode == "unknown")
            return new Rows(
                new Markup("[grey]FeatherPanel is not installed on this server.[/]"),
                new Text(""),
                new Markup("Press [bold]i[/] to install with Docker (recommended) or from source."),
                new Markup("Moving from another server? Use [bold]Backups → Import migration[/]."));

        var info = Draw.KeyValues(
            ("url", _domain != null ? $"https://{Markup.Escape(_domain)}" : $"http://<server-ip>:{App.Config.PanelPort}"),
            ("local port", $"{App.Config.PanelPort} {(_responds ? "[green]answering[/]" : "[red]not answering[/]")}"),
            ("image", Markup.Escape(_image ?? "—")),
            ("files", InstallerPaths.PanelRoot),
            ("updater", _mode != "docker" ? "[grey]—[/]"
                : _updaterActive ? $"[green]listening[/] [grey]127.0.0.1:{HostIntegrationService.UpdaterPort} (in-panel updates)[/]"
                : HostIntegrationService.UpdaterInstalled ? "[red]stopped[/] [grey]press h[/]" : "[yellow]not installed[/] [grey]press h[/]"),
            ("command", File.Exists(HostIntegrationService.PanelCommand) ? "[green]featherpanel[/] [grey]<command>[/]" : "[yellow]missing[/] [grey]press h[/]"));
        if (_mode == "source") return info;

        var table = new Table().Border(TableBorder.Simple).BorderColor(Theme.Muted).Expand()
            .AddColumn("").AddColumn("[grey]service[/]").AddColumn("[grey]status[/]")
            .AddColumn(new TableColumn("[grey]cpu[/]").RightAligned()).AddColumn(new TableColumn("[grey]memory[/]").RightAligned());
        foreach (var c in _containers)
        {
            var dot = c.State == "running" ? "[green]●[/]" : c.State is "exited" or "dead" ? "[red]●[/]" : "[yellow]●[/]";
            table.AddRow(dot, Markup.Escape(c.Service), $"[grey]{Markup.Escape(c.Status)}[/]", Markup.Escape(c.Cpu), Markup.Escape(c.Mem));
        }
        var rows = new List<IRenderable> { info };
        if (_pinned)
            rows.Add(new Markup("\n[yellow]⚠ The last update failed and was rolled back; the panel runs the previous images. Run Update again once the issue is fixed.[/]"));
        rows.Add(new Text(""));
        rows.Add(table);
        return new Rows(rows);
    }

    public override IReadOnlyList<TuiAction> Actions
    {
        get
        {
            if (_mode == "unknown")
            {
                var none = new List<TuiAction>
                {
                    new('i', "Install FeatherPanel", () => Ops.InstallPanelAsync(App)),
                    new('m', "Import migration package", () => Ops.PanelRestoreAsync(App, import: true)),
                };
                if (HostIntegrationService.UpdaterInstalled || File.Exists(HostIntegrationService.PanelCommand))
                    none.Add(new('r', "Remove leftovers of the old install", () => new StepRunner("Cleaning up", new[]
                    {
                        new InstallStep("Remove host updater service", async c =>
                        {
                            if (!HostIntegrationService.UpdaterInstalled) StepContext.Skip("not installed");
                            await HostIntegrationService.RemoveUpdaterAsync(c.Log);
                        }),
                        new InstallStep("Remove 'featherpanel' command", c =>
                        {
                            if (!File.Exists(HostIntegrationService.PanelCommand)) StepContext.Skip("not there");
                            File.Delete(HostIntegrationService.PanelCommand);
                            return Task.CompletedTask;
                        }),
                    }).RunAsync(), "updater service, featherpanel command"));
                return none;
            }
            var list = new List<TuiAction> { new('u', "Update", () => Ops.UpdatePanelAsync(App)) };
            if (_mode == "docker")
            {
                list.Add(new('s', "Start", () => Ops.ComposeAsync("up")) { Quick = true });
                list.Add(new('r', "Restart", () => Ops.ComposeAsync("restart")) { Quick = true });
                list.Add(new('t', "Stop", () => Ops.ComposeAsync("stop")) { Quick = true });
                list.Add(new('l', "Follow logs", () => Ops.FollowAsync("docker", "compose", "-f", InstallerPaths.ComposeFile, "logs", "-f", "--tail", "200"), "Ctrl+C to return") { Quick = true });
                list.Add(new('n', "What's new", () => ChangelogFlow.ShowAsync(App.Config), "changelog since your version") { Quick = true });
                list.Add(new('o', "First-run setup", () => OobeFlow.RunFromDashboardAsync(App.Config), "admin, name, features"));
                list.Add(new('c', "Repair / reinstall", () => PanelFlow.InstallAsync(App.System, App.Options, App.Config, null)));
                list.Add(new('h', "Host updater + command", () => new StepRunner("Host integration", new[]
                {
                    new InstallStep("Docker updater service", c => HostIntegrationService.InstallUpdaterAsync(c.Log)),
                    new InstallStep("Global 'featherpanel' command", c => { HostIntegrationService.InstallPanelCommand(c.Log); return Task.CompletedTask; }),
                }).RunAsync(), "reinstall"));
            }
            list.Add(new('f', "Firewall rules", () => Ops.FirewallAsync(App)));
            list.Add(new('x', "Uninstall", Ops.UninstallPanelAsync, Danger: true));
            return list;
        }
    }
}

/// <summary>
/// FeatherWings details and actions. Not a sidebar section of its own: the Daemons tab shows it as the first
/// node component, next to Quilld, Proxy, Nest and Tail.
/// </summary>
public sealed class WingsPage(AppState app) : TuiPage(app)
{
    public bool Installed => _installed;
    public bool Active => _active;
    public string? Package => _pkg;
    public string? Version => _version;
    public bool Configured => _configured;

    /// <summary>Loads synchronously from the Daemons tab's own background load.</summary>
    public Task LoadNowAsync() => LoadAsync();

    public override string Title => "Wings";
    public override string Icon => "⚙";
    public override string Subtitle => "game server daemon";
    public override TimeSpan RefreshEvery => TimeSpan.FromSeconds(5);

    private bool _installed, _active, _configured, _canMigrateToApt;
    private string? _pkg, _version, _since;
    private string[] _journal = Array.Empty<string>();

    public override Badge Badge => !_installed ? Badge.None : _active ? Badge.Good : Badge.Bad;

    protected override async Task LoadAsync()
    {
        _installed = WingsService.IsInstalled;
        _configured = File.Exists(WingsBackupService.ConfigFile);
        _pkg = Apt.Available ? await WingsService.AptPackageAsync() : null;
        _canMigrateToApt = _pkg == null && WingsService.CanMigrateToApt;
        _version = _pkg != null ? (await Shell.RunAsync("dpkg-query", new[] { "-W", "-f=${Version}", _pkg })).Output.Trim() : null;
        _active = _installed && await Shell.ServiceActiveAsync("featherwings");
        _since = _active ? (await Shell.RunAsync("systemctl", new[] { "show", "featherwings", "-p", "ActiveEnterTimestamp", "--value" })).Output.Trim() : null;
        _journal = _installed
            ? (await Shell.RunAsync("journalctl", new[] { "-u", "featherwings", "-n", "8", "--no-pager", "-o", "cat" })).Output
                .Split('\n', StringSplitOptions.RemoveEmptyEntries)
            : Array.Empty<string>();
    }

    public override IRenderable Render(RenderContext ctx)
    {
        if (!_installed)
            return new Rows(new Markup("[grey]FeatherWings is not installed.[/]"), new Text(""),
                new Markup("Wings runs your game servers in Docker. Press [bold]i[/] to install it, then the setup wizard connects it to your panel."));

        var info = Draw.KeyValues(
            ("service", _active ? $"[green]running[/] [grey]since {Markup.Escape(_since ?? "")}[/]" : "[red]stopped[/]"),
            ("installed via", _pkg != null ? $"apt ({Markup.Escape(_pkg)} {Markup.Escape(_version ?? "")})" : "direct binary"),
            ("config", _configured ? WingsBackupService.ConfigFile : "[yellow]missing: run the setup wizard[/]"),
            ("server data", Markup.Escape(WingsBackupService.VolumesDir)));
        var shown = _journal.TakeLast(Math.Max(3, ctx.Height - 8))
            .Select(l => $"[grey]{Markup.Escape(l.Length > ctx.Width - 8 ? l[..(ctx.Width - 9)] + "…" : l)}[/]");
        IRenderable journal = _journal.Length == 0 ? new Markup("[grey]no journal entries yet[/]") : new Markup(string.Join("\n", shown));
        var log = new Panel(journal)
            .Header("[grey] journal [/]").Border(BoxBorder.Rounded).BorderStyle(new Style(Theme.Muted)).Expand();
        return new Rows(info, new Text(""), log);
    }

    public override IReadOnlyList<TuiAction> Actions
    {
        get
        {
            if (!_installed) return new List<TuiAction> { new('i', "Install Wings", () => WingsFlow.InstallAsync(App.System, App.Options, configure: true)) };

            var actions = new List<TuiAction>
            {
                new('c', "Setup wizard", () => WingsFlow.ConfigureAsync(null), "connect to panel"),
                new('r', "Restart", () => Shell.RunAsync("systemctl", new[] { "restart", "featherwings" })) { Quick = true },
                new('l', "Follow logs", () => Ops.FollowAsync("journalctl", "-u", "featherwings", "-f", "-n", "100"), "Ctrl+C to return") { Quick = true },
                new('u', "Update", () => new StepRunner("Updating Wings", new[] { new InstallStep("Update and restart", c => WingsService.UpdateAsync(App.System, c.Log, c.Note)) }).RunAsync()),
                new('s', "Certificate for this node", () => CertificateFlow.IssueAsync(dns: false)),
                new('x', "Uninstall", async () =>
                {
                    if (Ask.TypeToConfirm("Uninstall Wings? Servers on this node stop.", "yes"))
                        await new StepRunner("Uninstalling Wings", new[] { new InstallStep("Remove daemon", c => WingsService.UninstallAsync(c.Log)) }).RunAsync();
                }, Danger: true),
            };
            if (_canMigrateToApt)
                actions.Insert(4, new('m', "Switch to APT", WingsFlow.MigrateToAptAsync, "keep this node's config"));
            return actions;
        }
    }
}

public sealed class DaemonsPage(AppState app) : TuiPage(app)
{
    public override string Title => "Daemons";
    public override string Icon => "⬡";
    public override string Subtitle => "Wings · Quilld · Proxy · Nest · Tail · CLI";
    public override TimeSpan RefreshEvery => TimeSpan.FromSeconds(8);

    private const string WingsTitle = "FeatherWings";
    private const string WingsDescription = "game servers in Docker";

    private readonly Dictionary<Daemon, DaemonStatus> _status = new();
    private readonly WingsPage _wings = new(app);
    private bool _proxyConfigured;

    /// <summary>Row 0 is Wings, then every APT daemon.</summary>
    public override int ItemCount => Daemon.All.Length + 1;
    private bool WingsSelected => Selected <= 0;
    private Daemon Current => Daemon.All[Math.Clamp(Selected - 1, 0, Daemon.All.Length - 1)];

    public override Badge Badge =>
        _wings.Installed && !_wings.Active ? Badge.Bad
        : _status.Values.Any(s => s.Installed && !s.Active && s.AptPackage != "feathercli" && s.AptPackage != "feathercli-dev") ? Badge.Warn
        : _wings.Installed || _status.Values.Any(s => s.Installed) ? Badge.Good : Badge.None;

    protected override async Task LoadAsync()
    {
        await _wings.LoadNowAsync();
        foreach (var d in Daemon.All) _status[d] = await DaemonService.StatusAsync(d);
        _proxyConfigured = DaemonService.ProxyConfigured();
    }

    /// <summary>Each component takes two lines (name, description): either one selects it.</summary>
    public override int? ItemAt(IReadOnlyList<string> lines, int y)
    {
        if (lines[y].Contains(WingsTitle) || lines[y].Contains(WingsDescription)) return 0;
        for (var i = 0; i < Daemon.All.Length; i++)
            if (lines[y].Contains(Daemon.All[i].Title) || lines[y].Contains(Daemon.All[i].Description)) return i + 1;
        return null;
    }

    private string State(Daemon d, DaemonStatus? s) => s is not { Installed: true } ? "[grey]○ not installed[/]"
        : d.Unit == null ? "[green]● installed[/]"
        : s.Active ? "[green]● running[/]"
        : d == Daemon.Proxy && !_proxyConfigured ? "[yellow]● needs node config[/]"
        : d == Daemon.Nest && !DaemonService.NestConfigured() ? "[yellow]● not configured[/]"
        : "[red]● stopped[/]";

    public override IRenderable Render(RenderContext ctx)
    {
        var accent = Theme.Hex(Theme.Accent);
        var table = new Table().Border(TableBorder.Rounded).BorderColor(ItemsFocused ? Theme.Accent : Theme.Muted).Expand()
            .AddColumn(new TableColumn("").Width(2)).AddColumn("[grey]component[/]").AddColumn("[grey]status[/]");
        if (ctx.Width >= 90) table.AddColumn("[grey]package[/]");
        {
            var sel = WingsSelected;
            var state = !_wings.Installed ? "[grey]○ not installed[/]"
                : !_wings.Active ? "[red]● stopped[/]"
                : _wings.Configured ? "[green]● running[/]" : "[yellow]● needs setup[/]";
            var cells = new List<string>
            {
                sel ? $"[{Theme.Hex(Theme.At(ctx.Frame / 30.0))}]▶[/]" : " ",
                $"{(sel ? $"[bold {accent}]{WingsTitle}[/]" : $"[bold]{WingsTitle}[/]")}\n[grey]{WingsDescription}[/]",
                state,
            };
            if (ctx.Width >= 90) cells.Add($"[grey]{Markup.Escape(_wings.Package ?? (_wings.Installed ? "direct binary" : "—"))}\n{Markup.Escape(_wings.Version ?? "")}[/]");
            table.AddRow(cells.ToArray());
        }
        for (var i = 0; i < Daemon.All.Length; i++)
        {
            var d = Daemon.All[i];
            var s = _status.GetValueOrDefault(d);
            var sel = i + 1 == Selected;
            var name = sel ? $"[bold {accent}]{d.Title}[/]" : $"[bold]{d.Title}[/]";
            var cells = new List<string>
            {
                sel ? $"[{Theme.Hex(Theme.At(ctx.Frame / 30.0))}]▶[/]" : " ",
                $"{name}\n[grey]{d.Description}[/]",
                State(d, s),
            };
            if (ctx.Width >= 90) cells.Add($"[grey]{Markup.Escape(s?.AptPackage ?? "—")}\n{Markup.Escape(s?.Version ?? "")}[/]");
            table.AddRow(cells.ToArray());
        }

        if (WingsSelected)
        {
            var details = new Panel(_wings.Render(ctx with { Height = Math.Max(6, ctx.Height - 2 * ItemCount - 8) }))
                .Header($" [bold]{WingsTitle}[/] ").Border(BoxBorder.Rounded).BorderStyle(new Style(Theme.Muted)).Padding(1, 0).Expand();
            return new Rows(table, details);
        }

        var c = Current;
        var info = c switch
        {
            _ when c == Daemon.Quilld => "Hosts websites (PHP, Node, static) on this node for FeatherPanel's web hosting. Needs Docker; the setup wizard links it to the panel.",
            _ when c == Daemon.Proxy => $"Encrypted WireGuard mesh between Wings nodes, so game servers on different machines reach each other by private IP or name. Needs the node config from Admin → Private networks; nodes talk over UDP {DaemonService.ProxyWireGuardPort}.",
            _ when c == Daemon.Nest => "A dedicated, resource-limited database container per FeatherPanel server (MariaDB, MySQL, Postgres, Redis, MongoDB), each with its own port, credentials, disk quota and backups. Needs Docker.",
            _ when c == Daemon.Tail => DaemonService.IsProxmoxHost()
                ? "DHCP leases, VM/LXC helpers and noVNC for FeatherPanel's VDS module, on this Proxmox VE host."
                : "[yellow]Installs on a Proxmox VE host only.[/] [grey]It manages DHCP and VMs/containers for FeatherPanel's VDS module.[/]",
            _ => "This tool. 'feathercli update' updates it in place; the nightly build is the feathercli-dev package.",
        };
        var card = new Panel(new Markup(info)).Header($" [bold]{c.Title}[/] ").Border(BoxBorder.Rounded)
            .BorderStyle(new Style(Theme.Muted)).Padding(1, 0).Expand();
        return new Rows(table, card,
            new Markup(ItemsFocused ? "[grey]actions below apply to the highlighted component[/]" : "[grey]click a component or press ⏎ to pick one with ↑↓[/]"));
    }

    public override IReadOnlyList<TuiAction> Actions
    {
        get
        {
            if (WingsSelected) return _wings.Actions;
            var d = Current;
            var s = _status.GetValueOrDefault(d);
            var list = new List<TuiAction>();
            if (s is not { Installed: true })
            {
                list.Add(new('i', $"Install {d.Title}", () => Ops.DaemonInstallAsync(d)));
                return list;
            }
            list.Add(new('u', $"Update {d.Title}", () => new StepRunner($"Updating {d.Title}", new[] { new InstallStep("apt upgrade", c => DaemonService.UpdateAsync(d, c.Log)) }).RunAsync()));
            if (d == Daemon.Quilld) list.Add(new('c', "Setup wizard", () => Ops.DaemonConfigureAsync(d)));
            if (d == Daemon.Proxy) list.Add(new('c', "Set up node", Ops.ProxyConfigureAsync, "key, config, start"));
            if (d == Daemon.Nest) list.Add(new('c', "Configure", Ops.NestConfigureAsync, "public host, API token"));
            if (d == Daemon.Tail) list.Add(new('t', "Set panel token", Ops.TailTokenAsync));
            if (d.Unit != null)
            {
                list.Add(new('r', "Restart", () => Shell.RunAsync("systemctl", new[] { "restart", d.Unit })) { Quick = true });
                list.Add(new('l', "Follow logs", () => Ops.FollowAsync("journalctl", "-u", d.Unit, "-f", "-n", "100"), "Ctrl+C to return") { Quick = true });
            }
            list.Add(new('x', $"Uninstall {d.Title}", () => Ops.DaemonUninstallAsync(d), Danger: true));
            return list;
        }
    }
}
