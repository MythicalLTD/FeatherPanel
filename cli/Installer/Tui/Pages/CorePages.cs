using FeatherCli.Installer.Core;
using FeatherCli.Installer.Flows;
using FeatherCli.Installer.Platform;
using FeatherCli.Installer.Services;
using FeatherCli.Installer.Ui;
using Spectre.Console;
using Spectre.Console.Rendering;

namespace FeatherCli.Installer.Tui.Pages;

/// <summary>Live dashboard: host gauges and a tile per component.</summary>
public sealed class OverviewPage(AppState app) : TuiPage(app)
{
    public override string Title => "Overview";
    public override string Icon => "◈";
    public override TimeSpan RefreshEvery => TimeSpan.FromSeconds(3);

    private HostStats? _host;
    private (double cpu, double mem, double disk) _shown;
    private IReadOnlyList<ContainerStat> _containers = Array.Empty<ContainerStat>();
    private bool _wings, _wingsActive, _tunnel;
    private TunnelStatus? _tunnelStatus;
    private DaemonStatus? _quilld, _tail;
    private CertInfo? _nextCert;
    private int _certCount;
    private ArchiveFile? _lastBackup;
    private string? _domain;
    private DateTime _slowRefresh = DateTime.MinValue;

    public bool PanelInstalled => DockerPanelService.IsInstalled || SourceInstallService.Mode() == "source";
    public int Running => _containers.Count(c => c.State == "running");

    public override Badge Badge => !PanelInstalled ? Badge.None
        : _containers.Count > 0 && Running == _containers.Count ? Badge.Good
        : Running > 0 ? Badge.Warn : SourceInstallService.Mode() == "source" ? Badge.Good : Badge.Bad;

    protected override async Task LoadAsync()
    {
        _host = LiveStats.Host();
        if (DateTime.UtcNow - _slowRefresh < TimeSpan.FromSeconds(15)) return;
        _slowRefresh = DateTime.UtcNow;
        _containers = await LiveStats.PanelContainersAsync();
        _wings = WingsService.IsInstalled;
        _wingsActive = _wings && await Shell.ServiceActiveAsync("featherwings");
        _tunnelStatus = await CloudflareService.StatusAsync();
        _tunnel = _tunnelStatus.ServiceActive;
        _quilld = await DaemonService.StatusAsync(Daemon.Quilld);
        _tail = await DaemonService.StatusAsync(Daemon.Tail);
        var certs = CertificateService.List();
        _certCount = certs.Count;
        _nextCert = certs.OrderBy(c => c.NotAfter).FirstOrDefault();
        _lastBackup = PanelBackupService.List().FirstOrDefault(a => a.Kind == ArchiveKind.Backup);
        _domain = ReverseProxyService.FindConfiguredDomain() ?? EnvFile.Get("CF_HOSTNAME");
    }

    public override IRenderable Render(RenderContext ctx)
    {
        if (_host is not { } h) return Loading(ctx);

        // Ease the gauges toward the real value for a smooth animation.
        double Ease(double cur, double target) => cur + (target - cur) * 0.25;
        _shown = (Ease(_shown.cpu, h.CpuPercent / 100), Ease(_shown.mem, h.MemTotalMb == 0 ? 0 : (double)h.MemUsedMb / h.MemTotalMb),
            Ease(_shown.disk, h.DiskTotalGb == 0 ? 0 : (double)h.DiskUsedGb / h.DiskTotalGb));
        var gw = Math.Clamp(ctx.Width / 2 - 26, 10, 40);

        var gauges = new Grid().AddColumn(new GridColumn().NoWrap().PadRight(1)).AddColumn(new GridColumn().NoWrap());
        gauges.AddRow("[grey]cpu [/]", Draw.Gauge(_shown.cpu, gw, $"{h.CpuPercent,3:0}%  [grey]load {h.Load1:0.00} · {h.Cpus} cores[/]"));
        gauges.AddRow("[grey]ram [/]", Draw.Gauge(_shown.mem, gw, $"{h.MemUsedMb / 1024.0:0.0}/{h.MemTotalMb / 1024.0:0.0} GB"));
        gauges.AddRow("[grey]disk[/]", Draw.Gauge(_shown.disk, gw, $"{h.DiskUsedGb}/{h.DiskTotalGb} GB"));
        gauges.AddRow("[grey]up  [/]", $"[grey]{(int)h.Uptime.TotalDays}d {h.Uptime.Hours}h {h.Uptime.Minutes}m[/]");

        var mode = SourceInstallService.Mode();
        var panelTile = !PanelInstalled
            ? Draw.Tile("Panel", Badge.None, ctx.Frame, "[grey]not installed[/]", "[grey]press[/] [bold]i[/] [grey]to install[/]")
            : Draw.Tile("Panel", Badge, ctx.Frame,
                mode == "source" ? "[green]source install[/]" : $"{Running}/{_containers.Count} containers up",
                _domain != null ? $"[link=https://{_domain}]{Markup.Escape(_domain)}[/]" : $"[grey]port {App.Config.PanelPort}[/]");
        var wingsTile = Draw.Tile("Wings", !_wings ? Badge.None : _wingsActive ? Badge.Good : Badge.Bad, ctx.Frame,
            !_wings ? "[grey]not installed[/]" : _wingsActive ? "[green]running[/]" : "[red]stopped[/]",
            File.Exists(WingsBackupService.ConfigFile) ? "[grey]configured[/]" : _wings ? "[yellow]not configured[/]" : "");
        var tunnelTile = Draw.Tile("Cloudflare", _tunnelStatus?.CloudflaredInstalled != true ? Badge.None : _tunnel ? Badge.Good : Badge.Bad, ctx.Frame,
            _tunnelStatus?.CloudflaredInstalled != true ? "[grey]no tunnel[/]" : _tunnel ? "[green]tunnel up[/]" : "[red]tunnel down[/]",
            Markup.Escape(_tunnelStatus?.Hostname ?? ""));
        var certTile = Draw.Tile("Certificates", _nextCert == null ? Badge.None : _nextCert.DaysLeft > 14 ? Badge.Good : _nextCert.DaysLeft > 0 ? Badge.Warn : Badge.Bad, ctx.Frame,
            _certCount == 0 ? "[grey]none[/]" : $"{_certCount} on this server",
            _nextCert == null ? "" : (_nextCert.DaysLeft < 0 ? $"[red]{Markup.Escape(_nextCert.Name)} expired {-_nextCert.DaysLeft}d ago[/]" : $"[grey]next expiry {Markup.Escape(_nextCert.Name)}: {_nextCert.DaysLeft}d[/]"));
        var daemonTile = Draw.Tile("Daemons", (_quilld?.Installed ?? false) || (_tail?.Installed ?? false) ? Badge.Good : Badge.None, ctx.Frame,
            $"Quilld {(_quilld?.Installed == true ? (_quilld.Active ? "[green]running[/]" : "[red]stopped[/]") : "[grey]—[/]")}",
            $"Tail   {(_tail?.Installed == true ? (_tail.Active ? "[green]running[/]" : "[red]stopped[/]") : "[grey]—[/]")}");
        var backupTile = Draw.Tile("Backups", _lastBackup == null ? (PanelInstalled ? Badge.Warn : Badge.None)
                : DateTime.Now - _lastBackup.Created > TimeSpan.FromDays(7) ? Badge.Warn : Badge.Good, ctx.Frame,
            _lastBackup == null ? "[grey]no panel backup yet[/]" : $"last {Draw.Ago(_lastBackup.Created)}",
            _lastBackup == null ? "" : $"[grey]{PanelBackupService.Size(_lastBackup.Size)}[/]");

        // Three tiles per row when there is room, two on narrow terminals.
        var perRow = ctx.Width >= 70 ? 3 : 2;
        var tw = Math.Max(18, (ctx.Width - 2 - 2 * (perRow - 1)) / perRow);
        var tiles = new Grid();
        for (var i = 0; i < perRow; i++) tiles.AddColumn(new GridColumn().Width(tw));
        var all = new[] { panelTile, wingsTile, tunnelTile, certTile, daemonTile, backupTile };
        foreach (var row in all.Chunk(perRow)) tiles.AddRow(row);

        return new Rows(
            new Markup(Theme.GradientText("This server", ctx.Frame / 90.0, bold: true)),
            gauges,
            new Text(""),
            tiles);
    }

    public override IReadOnlyList<TuiAction> Actions => new List<TuiAction>
    {
        PanelInstalled
            ? new('u', "Update panel", () => Ops.UpdatePanelAsync(App))
            : new('i', "Install panel", () => Ops.InstallPanelAsync(App), "docker or source"),
        new('w', WingsService.IsInstalled ? "Wings setup wizard" : "Install Wings", () => WingsService.IsInstalled
            ? WingsFlow.ConfigureAsync(null)
            : WingsFlow.InstallAsync(App.System, App.Options, configure: true)),
        new('b', "Back up panel now", () => Ops.PanelArchiveAsync(ArchiveKind.Backup)),
        new('h', "Health check", () => SystemFlow.DoctorAsync(App.System, App.Config)),
        new('x', "Classic bash installer", () => BashBridge.RunInteractiveAsync(null, null), "install.bash"),
    };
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
        _mode = DockerPanelService.IsInstalled || File.Exists(InstallerPaths.InstallModeFile) ? SourceInstallService.Mode() : "unknown";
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
                return new List<TuiAction>
                {
                    new('i', "Install FeatherPanel", () => Ops.InstallPanelAsync(App)),
                    new('m', "Import migration package", () => Ops.PanelRestoreAsync(App, import: true)),
                };
            var list = new List<TuiAction> { new('u', "Update", () => Ops.UpdatePanelAsync(App)) };
            if (_mode == "docker")
            {
                list.Add(new('s', "Start", () => Ops.ComposeAsync("up")) { Quick = true });
                list.Add(new('r', "Restart", () => Ops.ComposeAsync("restart")) { Quick = true });
                list.Add(new('t', "Stop", () => Ops.ComposeAsync("stop")) { Quick = true });
                list.Add(new('l', "Follow logs", () => Ops.FollowAsync("docker", "compose", "-f", InstallerPaths.ComposeFile, "logs", "-f", "--tail", "200"), "Ctrl+C to return") { Quick = true });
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

    private bool _installed, _active, _configured;
    private string? _pkg, _version, _since;
    private string[] _journal = Array.Empty<string>();

    public override Badge Badge => !_installed ? Badge.None : _active ? Badge.Good : Badge.Bad;

    protected override async Task LoadAsync()
    {
        _installed = WingsService.IsInstalled;
        _configured = File.Exists(WingsBackupService.ConfigFile);
        _pkg = Apt.Available ? await WingsService.AptPackageAsync() : null;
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

    public override IReadOnlyList<TuiAction> Actions => !_installed
        ? new List<TuiAction> { new('i', "Install Wings", () => WingsFlow.InstallAsync(App.System, App.Options, configure: true)) }
        : new List<TuiAction>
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
