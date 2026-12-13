using System.Net.NetworkInformation;
using FeatherCli.Installer.Core;
using FeatherCli.Installer.Flows;
using FeatherCli.Installer.Platform;
using FeatherCli.Installer.Services;
using FeatherCli.Installer.Ui;
using Spectre.Console;
using Spectre.Console.Rendering;

namespace FeatherCli.Installer.Tui.Pages;

public sealed class AccessPage(AppState app) : TuiPage(app)
{
    public override string Title => "Access";
    public override string Icon => "⇄";
    public override string Subtitle => "web server · tunnel";

    private string? _domain;
    private bool _nginx, _apache, _nginxSite, _apacheSite;
    private TunnelStatus? _tunnel;
    private RemoteCertCheck? _tls;

    public override Badge Badge => _tunnel?.ServiceActive == true || (_domain != null && (_nginx || _apache)) ? Badge.Good
        : _domain != null ? Badge.Warn : Badge.None;

    protected override async Task LoadAsync()
    {
        _domain = ReverseProxyService.FindConfiguredDomain();
        _nginx = await Shell.ServiceActiveAsync("nginx");
        _apache = await Shell.ServiceActiveAsync("apache2");
        _nginxSite = File.Exists(InstallerPaths.NginxSite);
        _apacheSite = File.Exists(InstallerPaths.ApacheSite);
        _tunnel = await CloudflareService.StatusAsync();
        var host = _domain ?? _tunnel.Hostname;
        _tls = host != null ? await CertificateService.CheckRemoteAsync(host) : null;
    }

    public override IRenderable Render(RenderContext ctx)
    {
        string Svc(bool active, bool site) => site ? active ? "[green]running · FeatherPanel site present[/]" : "[red]stopped[/] [grey]· site present[/]"
            : active ? "[grey]running · no FeatherPanel site[/]" : "[grey]—[/]";
        var web = Draw.KeyValues(
            ("domain", _domain != null ? $"[bold]{Markup.Escape(_domain)}[/]" : "[grey]none configured[/]"),
            ("nginx", Svc(_nginx, _nginxSite)),
            ("apache", Svc(_apache, _apacheSite)),
            ("https", _tls == null ? "[grey]—[/]"
                : !_tls.Reachable ? $"[red]unreachable[/] [grey]{Markup.Escape(_tls.Error ?? "")}[/]"
                : _tls.PolicyErrors == System.Net.Security.SslPolicyErrors.None ? $"[green]valid[/] [grey]{Markup.Escape(_tls.Certificate?.Issuer ?? "")} · {_tls.Certificate?.DaysLeft}d left[/]"
                : $"[red]{Markup.Escape(_tls.PolicyErrors.ToString())}[/]"));
        var tunnel = Draw.KeyValues(
            ("cloudflared", _tunnel?.CloudflaredInstalled == true ? Markup.Escape(_tunnel.Version ?? "installed") : "[grey]not installed[/]"),
            ("service", _tunnel?.CloudflaredInstalled == true ? Draw.State(_tunnel.ServiceActive, "connected", "stopped") : "[grey]—[/]"),
            ("hostname", Markup.Escape(_tunnel?.Hostname ?? "—")));
        return new Rows(
            new Panel(web).Header("[grey] web server [/]").Border(BoxBorder.Rounded).BorderStyle(new Style(Theme.Muted)).Expand(),
            new Panel(tunnel).Header("[grey] cloudflare tunnel [/]").Border(BoxBorder.Rounded).BorderStyle(new Style(Theme.Muted)).Expand());
    }

    public override IReadOnlyList<TuiAction> Actions
    {
        get
        {
            var list = new List<TuiAction>
            {
                new('w', "Set up Nginx / Apache", () => InstallerApp.WebServerMenuAsync(App.Config)),
                new('t', _tunnel?.ServiceActive == true ? "Reconfigure tunnel" : "Set up Cloudflare Tunnel", () => Ops.TunnelSetupAsync(App)),
            };
            if (_tunnel?.CloudflaredInstalled == true)
                list.Add(new('x', "Remove tunnel", Ops.TunnelRemoveAsync, Danger: true));
            if (_nginxSite)
                list.Add(new('b', "Fix 502s (proxy buffers)", () => new StepRunner("Nginx proxy buffers", new[] { new InstallStep("Patch site", c => ReverseProxyService.EnsureNginxProxyBuffersAsync(c.Log)) }).RunAsync()));
            list.Add(new('f', "Firewall rules", () => Ops.FirewallAsync(App)));
            return list;
        }
    }
}

public sealed class CertificatesPage(AppState app) : TuiPage(app)
{
    public override string Title => "Certificates";
    public override string Icon => "⚿";
    public override string Subtitle => "TLS";

    private IReadOnlyList<CertInfo> _certs = Array.Empty<CertInfo>();
    private string _renewal = "";

    public override Badge Badge => _certs.Count == 0 ? Badge.None : _certs.Any(c => c.DaysLeft <= 0) ? Badge.Bad : _certs.Any(c => c.DaysLeft <= 14) ? Badge.Warn : Badge.Good;

    protected override async Task LoadAsync()
    {
        _certs = CertificateService.List();
        var timer = await Shell.ServiceActiveAsync("certbot.timer");
        var cron = (await Shell.RunAsync("crontab", new[] { "-l" })).Output.Contains("certbot renew");
        _renewal = timer ? "[green]certbot.timer active[/]" : cron ? "[green]cron job[/]" : Shell.CommandExists("certbot") ? "[yellow]not scheduled[/]" : "[grey]certbot not installed[/]";
    }

    public override IRenderable Render(RenderContext ctx)
    {
        if (_certs.Count == 0)
            return new Rows(new Markup("[grey]No certificates yet.[/]"), new Text(""),
                new Markup("Press [bold]l[/] for a free Let's Encrypt certificate, or [bold]s[/] for a self-signed one (LAN / IP only)."));

        // Explicit widths: an expanding table squeezes the expiry column into wrapping.
        const int expiresWidth = 22;
        var nameWidth = Math.Max(20, ctx.Width - expiresWidth - 8);
        var table = new Table().Border(TableBorder.Simple).BorderColor(Theme.Muted)
            .AddColumn(new TableColumn("[grey]certificate[/]").Width(nameWidth).NoWrap())
            .AddColumn(new TableColumn("[grey]expires[/]").Width(expiresWidth));
        foreach (var c in _certs)
        {
            var color = c.DaysLeft <= 0 ? Theme.Bad : c.DaysLeft <= 14 ? Theme.Warn : Theme.Good;
            var bar = Draw.Gauge(1 - c.LifetimeUsed, 12);
            var extra = c.Names.Where(n => !n.Equals(c.Name, StringComparison.OrdinalIgnoreCase)).ToList();
            var covers = extra.Count == 0 ? "" : $" · also {string.Join(", ", extra.Take(2))}{(extra.Count > 2 ? $" +{extra.Count - 2}" : "")}";
            var source = c.Source == CertSource.SelfSigned ? "self-signed" : c.Issuer;
            var name = new Rows(
                new Markup($"[bold]{Markup.Escape(c.Name)}[/]").Overflow(Overflow.Ellipsis),
                new Markup($"[grey]{Markup.Escape(Draw.Clip($"{source} · {c.KeyAlgorithm}{covers}", nameWidth))}[/]"));
            var days = c.DaysLeft <= 0 ? "expired" : $"{c.DaysLeft}d left";
            var expires = new Markup($"{bar} [{Theme.Hex(color)}]{days}[/]\n[grey]{c.NotAfter:yyyy-MM-dd}{(c.DaysLeft <= 0 ? $" · {-c.DaysLeft}d ago" : "")}[/]");
            table.AddRow(name, expires);
        }
        return new Rows(table, new Markup($"[grey]auto-renewal:[/] {_renewal}"));
    }

    public override IReadOnlyList<TuiAction> Actions => new List<TuiAction>
    {
        new('l', "Let's Encrypt (HTTP)", () => CertificateFlow.IssueAsync(dns: false), "needs port 80"),
        new('d', "Let's Encrypt (DNS)", () => CertificateFlow.IssueAsync(dns: true), "manual TXT"),
        new('s', "Self-signed", () => { CertificateFlow.SelfSigned(); return Task.CompletedTask; }),
        new('r', "Renew one now", CertificateFlow.RenewOneAsync, "pick a certificate"),
        new('e', "Renew all expired / expiring", CertificateFlow.RenewDueAsync, $"within {CertificateService.DueDays} days"),
        new('t', "Test renewals", () => new StepRunner("Testing renewal", new[] { new InstallStep("certbot renew --dry-run", c => CertificateService.RenewAsync(null, true, c.Log)) }).RunAsync()),
        new('a', "Auto-renewal", () => new StepRunner("Automatic renewal", new[] { new InstallStep("Schedule renewals + reload hook", async c => c.Note(await CertificateService.EnsureAutoRenewAsync(c.Log))) }).RunAsync()),
        new('c', "Check a domain", CertificateFlow.CheckAsync, "live TLS"),
        new('x', "Delete", CertificateFlow.DeleteAsync, Danger: true),
    };
}

public sealed class BackupsPage(AppState app) : TuiPage(app)
{
    public override string Title => "Backups";
    public override string Icon => "⛁";
    public override string Subtitle => "backups · migrations · off-site";

    private IReadOnlyList<ArchiveFile> _all = Array.Empty<ArchiveFile>();
    private Schedule _schedule;
    private string? _next;
    private OffsiteService.Target? _remote;
    private readonly HashSet<string> _reading = new();
    private int _first;

    public override Badge Badge => _all.Count == 0 && !DockerPanelService.IsInstalled ? Badge.None
        : _all.FirstOrDefault(p => ArchiveInspector.IsPanel(p) && p.Kind == ArchiveKind.Backup) is { } b && DateTime.Now - b.Created < TimeSpan.FromDays(7) ? Badge.Good : Badge.Warn;

    public override int ItemCount => _all.Count;
    private ArchiveFile? Current => Selected >= 0 && Selected < _all.Count ? _all[Selected] : null;

    /// <summary>Rows follow the list's top border ("╭─ archives 3/12"), one archive per line.</summary>
    public override int? ItemAt(IReadOnlyList<string> lines, int y)
    {
        for (var top = y - 1; top >= 0 && top >= y - 14; top--)
        {
            if (!lines[top].Contains(" archives ") || !lines[top].Contains('╭')) continue;
            var index = _first + (y - top - 1);
            return index >= 0 && index < _all.Count ? index : null;
        }
        return null;
    }

    protected override async Task LoadAsync()
    {
        // Panel archives first (newest on top), then the Wings node's.
        _all = PanelBackupService.List(includeHomeDirs: true).Concat(WingsBackupService.List()).ToList();
        _schedule = MaintenanceService.Current(App.Config, MaintenanceService.Backup);
        _next = _schedule == Schedule.Off ? null : await MaintenanceService.NextRunAsync(MaintenanceService.Backup);
        _remote = OffsiteService.Configured(App.Config);
    }

    /// <summary>Reads the selected archive's contents in the background; the page shows "reading…" meanwhile.</summary>
    private void EnsureDetails(ArchiveFile a)
    {
        if (ArchiveInspector.Cached(a.Path) != null) return;
        lock (_reading) if (!_reading.Add(a.Path)) return;
        _ = Task.Run(async () =>
        {
            using var cts = new CancellationTokenSource(TimeSpan.FromSeconds(30));
            try
            {
                using (InstallLog.Mute()) await ArchiveInspector.DetailsAsync(a, cts.Token);
            }
            catch
            {
                // Unreadable or slow archive: the detail pane says so, verify gives the real answer.
            }
            finally
            {
                lock (_reading) _reading.Remove(a.Path);
            }
        });
    }

    private IRenderable Summary(RenderContext ctx)
    {
        var total = _all.Sum(f => f.Size);
        var newest = _all.FirstOrDefault(f => ArchiveInspector.IsPanel(f) && f.Kind == ArchiveKind.Backup);
        var schedule = _schedule == Schedule.Off ? "[yellow]not scheduled[/] [grey](s)[/]"
            : $"[green]{_schedule.ToString().ToLowerInvariant()}[/]{(_next == null ? "" : $" [grey]· next {Markup.Escape(_next)}[/]")}";
        var offsite = _remote == null ? "[grey]off[/] [grey](o)[/]" : $"[green]{Markup.Escape(_remote.Host)}[/]";
        var last = $"[grey]last panel backup[/] {(newest == null ? "[yellow]never[/]" : Draw.Ago(newest.Created))}";
        var count = $"[grey]{_all.Count} archive{(_all.Count == 1 ? "" : "s")} · {PanelBackupService.Size(total)}[/]";
        if (ctx.Width < 100)
            return new Rows(new Markup($"{last}  [grey]·[/]  {count}"), new Markup($"[grey]schedule[/] {schedule}  [grey]·[/]  [grey]off-site[/] {offsite}"));
        var grid = new Grid().AddColumn().AddColumn().AddColumn();
        grid.AddRow(last, $"[grey]schedule[/] {schedule}", $"[grey]off-site[/] {offsite}");
        grid.AddRow(count, "", "");
        return grid;
    }

    /// <summary>"backup  2026-12-13 03:00" from featherpanel_backup_20261213_030000.tar.gz; the full name is in the detail pane.</summary>
    private static string Label(ArchiveFile f)
    {
        var m = System.Text.RegularExpressions.Regex.Match(f.Name, @"_(backup|migration)_(\d{4})(\d{2})(\d{2})_(\d{2})(\d{2})(\d{2})");
        var stem = f.Name.EndsWith(".tar.gz") ? f.Name[..^".tar.gz".Length] : f.Name;
        return m.Success ? $"{m.Groups[1].Value,-9}  {m.Groups[2]}-{m.Groups[3]}-{m.Groups[4]} {m.Groups[5]}:{m.Groups[6]}" : stem;
    }

    private IRenderable List(RenderContext ctx, int rows)
    {
        if (_all.Count == 0)
            return new Panel(new Markup("[grey]No backups yet. Press [bold]b[/] to back up the panel, [bold]s[/] to schedule backups.[/]"))
                .Border(BoxBorder.Rounded).BorderStyle(new Style(Theme.Muted)).Expand();

        var first = _first = Math.Clamp(Selected - rows / 2, 0, Math.Max(0, _all.Count - rows));
        var nameWidth = Math.Max(14, ctx.Width - 40);
        var t = new Table().Border(TableBorder.None).Expand().HideHeaders()
            .AddColumn(new TableColumn("").Width(3).NoWrap())
            .AddColumn(new TableColumn("").Width(6).NoWrap())
            .AddColumn(new TableColumn("").NoWrap())
            .AddColumn(new TableColumn("").RightAligned().NoWrap().Width(7))
            .AddColumn(new TableColumn("").RightAligned().NoWrap().Width(8));
        var accent = Theme.Hex(Theme.Accent);
        for (var i = first; i < Math.Min(_all.Count, first + rows); i++)
        {
            var f = _all[i];
            var sel = i == Selected;
            var verify = ArchiveInspector.LastVerify(f.Path);
            var mark = verify == null ? (f.Kind == ArchiveKind.Migration ? "[blue]⇪[/]" : "[green]⛁[/]") : verify.Ok ? "[green]✓[/]" : "[red]✗[/]";
            var who = ArchiveInspector.IsPanel(f) ? "panel" : "wings";
            var name = Markup.Escape(Draw.Clip(Label(f), nameWidth));
            name = sel ? (ItemsFocused ? Theme.Fill(Theme.Accent, $" {name} ", bold: false) : $"[bold {accent}]{name}[/]") : name;
            t.AddRow(sel ? $"[{accent}]›[/]{mark}" : $" {mark}", $"[grey]{who}[/]", name,
                $"[grey]{PanelBackupService.Size(f.Size)}[/]", $"[grey]{Draw.Ago(f.Created)}[/]");
        }
        var header = $"[grey] archives {Selected + 1}/{_all.Count}{(first > 0 ? " ↑" : "")}{(first + rows < _all.Count ? " ↓" : "")} [/]";
        return new Panel(t).Header(header).Border(BoxBorder.Rounded)
            .BorderStyle(new Style(ItemsFocused ? Theme.Accent : Theme.Muted)).Expand();
    }

    private IRenderable Details(RenderContext ctx, ArchiveFile f)
    {
        EnsureDetails(f);
        var d = ArchiveInspector.Cached(f.Path);
        var verify = ArchiveInspector.LastVerify(f.Path);
        var w = Math.Max(16, ctx.Width - 22);
        string Plain(string v) => Markup.Escape(Draw.Clip(v, w));
        var rows = new List<(string, string)>
        {
            ("file", Plain(f.Path)),
            ("type", Plain($"{(ArchiveInspector.IsPanel(f) ? "panel" : "Wings node")} {(f.Kind == ArchiveKind.Migration ? "migration" : "backup")} · {PanelBackupService.Size(f.Size)} · {f.Created:yyyy-MM-dd HH:mm}")),
        };
        if (d == null)
        {
            bool reading;
            lock (_reading) reading = _reading.Contains(f.Path);
            rows.Add(("contents", reading ? "[grey]reading…[/]" : "[grey]could not read the archive (press v to verify)[/]"));
        }
        else
        {
            foreach (var key in new[] { "Version", "Source Server", "Hostname", "Mode", "Created by" })
                if (d.Info.TryGetValue(key, out var v) && v.Length > 0) rows.Add((key.ToLowerInvariant(), Plain(v)));
            if (ArchiveInspector.IsPanel(f))
            {
                var vols = d.Volumes.Select(v => v.StartsWith("featherpanel_") ? v["featherpanel_".Length..] : v).ToList();
                var db = vols.Any(v => v.Contains("mariadb"));
                rows.Add(("volumes", vols.Count == 0 ? "[red]none[/]" : Plain(string.Join(", ", vols))));
                rows.Add(("includes", $"{(db ? "[green]database[/]" : "[red]no database[/]")} · {(d.HasConfig ? "[green]compose + .env[/]" : "[yellow]no config[/]")}"));
            }
        }
        rows.Add(("verified", verify == null ? "[grey]not yet (v)[/]"
            : $"{(verify.Ok ? "[green]" : "[red]")}{Markup.Escape(verify.Message)}[/] [grey]{Draw.Ago(verify.At)}[/]"));
        return new Panel(Draw.KeyValues(rows.ToArray())).Header($"[grey] {Markup.Escape(Draw.Clip(f.Name, ctx.Width - 8))} [/]")
            .Border(BoxBorder.Rounded).BorderStyle(new Style(Theme.Muted)).Expand();
    }

    public override IRenderable Render(RenderContext ctx)
    {
        var listRows = Math.Clamp(ctx.Height - 17, 3, 12);
        var parts = new List<IRenderable> { Summary(ctx), List(ctx, listRows) };
        if (Current is { } f) parts.Add(Details(ctx, f));
        parts.Add(new Markup(ItemsFocused || _all.Count == 0
            ? "[grey]⛁ backup · ⇪ migration · ✓ verified. Actions below apply to the highlighted archive.[/]"
            : "[grey]Enter or Tab to pick an archive with ↑↓.[/]"));
        return new Rows(parts);
    }

    public override IReadOnlyList<TuiAction> Actions
    {
        get
        {
            var list = new List<TuiAction>();
            if (Current is { } f)
            {
                var panel = ArchiveInspector.IsPanel(f);
                list.Add(new('r', panel && f.Kind == ArchiveKind.Migration ? "Import this package" : "Restore this archive",
                    () => panel ? Ops.PanelRestoreAsync(App, import: f.Kind == ArchiveKind.Migration, f) : Ops.WingsRestoreAsync(f), Danger: true));
                list.Add(new('v', "Verify this archive", () => Ops.VerifyArchiveAsync(f), "reads it end to end"));
                list.Add(new('c', "Copy off-site", () => Ops.OffsiteCopyAsync(App, f), _remote == null ? "set up first" : _remote.Host));
                list.Add(new('x', "Delete this archive", () => Ops.DeleteArchiveAsync(_all, f), Danger: true));
            }
            list.Add(new('b', "Back up panel", () => Ops.PanelArchiveAsync(ArchiveKind.Backup)));
            list.Add(new('e', "Export migration", () => Ops.PanelArchiveAsync(ArchiveKind.Migration), "move to a new server"));
            list.Add(new('m', "Import migration…", () => Ops.PanelRestoreAsync(App, import: true), "pick or enter a path"));
            list.Add(new('w', "Back up Wings node", () => Ops.WingsArchiveAsync(ArchiveKind.Backup)));
            list.Add(new('n', "Export Wings migration", () => Ops.WingsArchiveAsync(ArchiveKind.Migration)));
            list.Add(new('i', "Import Wings archive…", () => Ops.WingsRestoreAsync()));
            list.Add(new('s', "Schedule backups", () => Ops.ScheduleAsync(App, MaintenanceService.Backup)));
            list.Add(new('o', "Off-site copies", () => Ops.OffsiteSetupAsync(App), "SSH / rsync"));
            return list;
        }
    }
}

public sealed class DatabasesPage(AppState app) : TuiPage(app)
{
    public override string Title => "Databases";
    public override string Icon => "⛃";
    public override string Subtitle => "database hosts";
    public override TimeSpan RefreshEvery => TimeSpan.FromSeconds(10);

    private IReadOnlyList<DbHostInstance> _hosts = Array.Empty<DbHostInstance>();
    private string? _service, _bind;
    private bool _active, _worker;

    public override int ItemCount => _hosts.Count;
    private DbHostInstance? Current => _hosts.Count == 0 ? null : _hosts[Math.Clamp(Selected, 0, _hosts.Count - 1)];

    public override Badge Badge => _hosts.Count == 0 && _service == null ? Badge.None
        : _hosts.All(h => h.Running) && (_service == null || _active) ? Badge.Good : Badge.Bad;

    protected override async Task LoadAsync()
    {
        _hosts = await DatabaseHostService.ListAsync();
        _service = await RemoteDatabaseService.ServiceAsync();
        _active = _service != null && await Shell.ServiceActiveAsync(_service);
        var conf = RemoteDatabaseService.ConfigFile();
        _bind = conf == null ? null : System.Text.RegularExpressions.Regex.Match(await File.ReadAllTextAsync(conf), @"(?m)^\s*bind-address\s*=\s*(\S+)").Groups[1].Value;
        _worker = _active && (await Shell.RunAsync("mysql", new[] { "-N", "-e", "SELECT COUNT(*) FROM mysql.user WHERE user='featherworker'" })).Output.Trim() is "1" or "2";
    }

    public override int? ItemAt(IReadOnlyList<string> lines, int y)
    {
        for (var i = 0; i < _hosts.Count; i++)
            if (lines[y].Contains($" {_hosts[i].Engine.Title} ") && lines[y].Contains(_hosts[i].Container))
                return i;
        return null;
    }

    public override IRenderable Render(RenderContext ctx)
    {
        var parts = new List<IRenderable>();
        if (_hosts.Count == 0 && _service == null)
        {
            parts.Add(new Markup("[bold]No database host on this machine yet.[/]"));
            parts.Add(new Markup("[grey]Game servers can get their own database. Press[/] " + Draw.Cap("n") +
                                 " [grey]to run one in Docker:[/] " + string.Join(" [grey]·[/] ", DatabaseHostService.Engines.Select(e => e.Title))));
            return new Rows(parts);
        }

        if (_hosts.Count > 0)
        {
            var table = new Table().Border(TableBorder.Simple).BorderColor(ItemsFocused ? Theme.Accent : Theme.Muted).Expand()
                .AddColumn(new TableColumn("").Width(1).NoWrap())
                .AddColumn(new TableColumn("[grey]engine[/]").Width(12).NoWrap())
                .AddColumn(new TableColumn("[grey]state[/]").Width(10).NoWrap())
                .AddColumn(new TableColumn("[grey]listens on[/]").Width(22).NoWrap());
            if (ctx.Width >= 80) table.AddColumn(new TableColumn("[grey]details[/]").NoWrap());
            for (var i = 0; i < _hosts.Count; i++)
            {
                var h = _hosts[i];
                var sel = i == Selected;
                var cells = new List<string>
                {
                    sel ? $"[{Theme.Hex(Theme.At(ctx.Frame / 30.0))}]▶[/]" : " ",
                    sel ? $"[bold {Theme.Hex(Theme.Accent)}] {h.Engine.Title} [/]" : $"[bold] {h.Engine.Title} [/]",
                    h.Running ? "[green]● running[/]" : $"[red]● {Markup.Escape(h.State)}[/]",
                    h.HostPort is { } p ? $"{Markup.Escape(h.Bind ?? "?")}:{p}" : "[grey]—[/]",
                };
                if (ctx.Width >= 80)
                    cells.Add($"[grey]{Markup.Escape(Draw.Clip($"{h.Image} · {h.Status.ToLowerInvariant()}", Math.Max(10, ctx.Width - 66)))}[/]");
                table.AddRow(cells.ToArray());
            }
            parts.Add(table);
        }

        if (_service != null)
            parts.Add(new Markup($"[grey]on the host:[/] {_service} {Draw.State(_active, "running", "stopped")} [grey]· bind {Markup.Escape(string.IsNullOrEmpty(_bind) ? "localhost" : _bind)} · featherworker {(_worker ? "exists" : "not created")}[/]"));
        parts.Add(new Markup("[grey]Add each one under[/] Admin → Database Hosts [grey]in the panel. Select a row and press[/] " + Draw.Cap("v") + " [grey]for its login.[/]"));
        return new Rows(parts);
    }

    public override IReadOnlyList<TuiAction> Actions
    {
        get
        {
            var list = new List<TuiAction>();
            if (Current is { } h)
            {
                list.Add(new('v', $"Show login for {h.Engine.Title}", () => Ops.ShowDatabaseLoginAsync(h), "host, port, user, password"));
                if (h.Running)
                    list.Add(new('r', $"Restart {h.Engine.Title}", () => DatabaseHostService.ControlAsync(h, "restart")) { Quick = true });
                else
                    list.Add(new('s', $"Start {h.Engine.Title}", () => DatabaseHostService.ControlAsync(h, "start")) { Quick = true });
                list.Add(new('l', "Follow logs", () => Ops.FollowAsync("docker", "logs", "-f", "--tail", "100", h.Container), "Ctrl+C to return") { Quick = true });
                list.Add(new('x', $"Remove {h.Engine.Title}", async () =>
                {
                    var data = Ask.Confirm($"Also delete the volume {h.Engine.Volume}? Every database in it is lost.", false, "Delete data", "Keep data", danger: true);
                    if (data && !Ask.TypeToConfirm($"Delete all {h.Engine.Title} data on this server?", "delete")) throw new PromptCancelledException();
                    if (!data && !Ask.Confirm($"Remove the {h.Container} container? The data volume stays.", false, "Remove", "Keep", danger: true))
                        throw new PromptCancelledException();
                    await DatabaseHostService.RemoveAsync(h, data);
                }, Danger: true));
            }
            list.Add(new('n', "New database host…", Ops.DatabaseHostAsync, "MariaDB · MySQL · Postgres · Mongo · ClickHouse · Redis"));
            list.Add(new('m', _worker ? "Host MariaDB: new featherworker password" : "Use MariaDB on the host instead", Ops.RemoteDatabaseAsync, "apt, no Docker"));
            return list;
        }
    }
}

public sealed class SettingsPage(AppState app) : TuiPage(app)
{
    public override string Title => "Settings";
    public override string Icon => "✦";
    public override string Subtitle => ".featherpanel.conf";

    private string? _nextUpdate, _nextBackup;

    protected override async Task LoadAsync()
    {
        _nextUpdate = await MaintenanceService.NextRunAsync(MaintenanceService.Update);
        _nextBackup = await MaintenanceService.NextRunAsync(MaintenanceService.Backup);
    }

    public override IRenderable Render(RenderContext ctx)
    {
        var c = App.Config;
        // Narrow terminals: the explanation column would wrap every row into several lines.
        var explain = ctx.Width >= 80;
        var table = new Table().Border(TableBorder.Simple).BorderColor(Theme.Muted).Expand()
            .AddColumn(new TableColumn("[grey]setting[/]").NoWrap()).AddColumn("[grey]value[/]");
        if (explain) table.AddColumn("[grey]what it does[/]");
        void Row(string name, string value, string what)
        {
            if (explain) table.AddRow(name, value, $"[grey]{what}[/]");
            else table.AddRow(name, value);
        }
        string Plain(string v) => $"[bold]{Markup.Escape(v)}[/]";
        string Scheduled(MaintenanceService.Job job, string? next) => MaintenanceService.Current(c, job) switch
        {
            Schedule.Off => "[grey]off[/]",
            var sch => $"[green]{sch.ToString().ToLowerInvariant()}[/]{(next != null ? $" [grey]next {Markup.Escape(next)}[/]" : MaintenanceService.TimerActive(job) ? "" : " [yellow](timer missing)[/]")}",
        };

        Row("Panel port", Plain(c.PanelPort.ToString()), "host port the panel container is published on");
        Row("Image registry", Plain($"{c.Get("IMAGE_REGISTRY", "ghcr")} ({c.RegistryBase})"), "where Docker images are pulled from");
        Row("Prefer dev builds", Plain(c.GetBool("PREFER_DEV") ? $"yes ({c.Get("DEV_BRANCH", "develop")})" : "no"), "default channel for daemons and installs");
        Row("Automatic updates", Scheduled(MaintenanceService.Update, _nextUpdate), "update the panel on a timer, roll back on failure");
        Row("Scheduled backups", Scheduled(MaintenanceService.Backup, _nextBackup), $"keeps the newest {MaintenanceService.Keep(c)} panel backups");
        Row("Backup before update", Plain(c.Get("BACKUP_BEFORE_UPDATE", "yes")), "back up before every update (manual and automatic)");
        Row("Skip OS check", Plain(c.Get("SKIP_OS_CHECK", "no")), "allow unsupported distributions");
        return new Rows(table, new Markup($"[grey]Stored in {InstallerPaths.ConfigFile}; install.bash reads the same file.[/]"));
    }

    public override IReadOnlyList<TuiAction> Actions => new List<TuiAction>
    {
        new('a', "Automatic updates", () => Ops.ScheduleAsync(App, MaintenanceService.Update)),
        new('s', "Scheduled backups", () => Ops.ScheduleAsync(App, MaintenanceService.Backup)),
        new('b', "Backup before update", () => Ops.EditSettingAsync(App, "BACKUP_BEFORE_UPDATE")),
        new('p', "Panel port", () => Ops.EditSettingAsync(App, "PANEL_PORT")),
        new('g', "Image registry", () => Ops.EditSettingAsync(App, "IMAGE_REGISTRY")),
        new('d', "Dev builds", () => Ops.EditSettingAsync(App, "DEV_BRANCH")),
        new('o', "Skip OS check", () => Ops.EditSettingAsync(App, "SKIP_OS_CHECK")),
        new('t', "Terms & license", () =>
        {
            TermsService.Read(0, new HashSet<int>());
            return Task.CompletedTask;
        }, App.Config.Get("TERMS_ACCEPTED_AT") is { Length: >= 10 } at ? $"accepted {at[..10]}" : "read them here") { Quick = true },
    };
}

public sealed class HealthPage(AppState app) : TuiPage(app)
{
    public override string Title => "Health";
    public override string Icon => "✚";
    public override TimeSpan RefreshEvery => TimeSpan.FromMinutes(2);

    private IRenderable? _report;
    private int _bad, _warn;

    public override Badge Badge => _report == null ? Badge.None : _bad > 0 ? Badge.Bad : _warn > 0 ? Badge.Warn : Badge.Good;
    public override string Subtitle => _report == null ? "" : $"{_bad} problems · {_warn} warnings";

    protected override async Task LoadAsync()
    {
        App.System = await SystemInfo.DetectAsync();
        var (table, bad, warn) = await SystemFlow.HealthTableAsync(App.System, App.Config,
            Console.WindowWidth - (Console.WindowWidth >= 100 ? 32 : 26));
        (_report, _bad, _warn) = (table, bad, warn);
    }

    public override IRenderable Render(RenderContext ctx) => _report ?? Loading(ctx, "Checking");

    public override IReadOnlyList<TuiAction> Actions => new List<TuiAction>
    {
        new('r', "Run again", () => { Refresh(force: true); return Task.CompletedTask; }) { Quick = true },
        new('u', "apt update && upgrade", () => new StepRunner("System update", new[]
        {
            new InstallStep("apt update", c => Apt.UpdateAsync(c.Log)),
            new InstallStep("apt upgrade", c => Apt.UpgradeAsync(c.Log)),
        }).RunAsync()),
        new('c', "Docker cleanup", () => new StepRunner("Docker cleanup", new[]
        {
            new InstallStep("Remove unused images and build cache", c => Shell.RunAsync("docker", new[] { "system", "prune", "-f" }, c.Log)),
        }).RunAsync(), "frees disk"),
    };
}

public sealed class LogsPage(AppState app) : TuiPage(app)
{
    public override string Title => "Logs";
    public override string Icon => "≡";
    public override string Subtitle => "install.log";
    public override TimeSpan RefreshEvery => TimeSpan.FromSeconds(2);

    private string[] _tail = Array.Empty<string>();
    private long _size;

    protected override async Task LoadAsync()
    {
        if (!File.Exists(InstallLog.Path)) return;
        var info = new FileInfo(InstallLog.Path);
        _size = info.Length;
        await using var fs = new FileStream(InstallLog.Path, FileMode.Open, FileAccess.Read, FileShare.ReadWrite);
        fs.Seek(Math.Max(0, fs.Length - 64 * 1024), SeekOrigin.Begin);
        using var reader = new StreamReader(fs);
        // Command output in the log carries tabs, \r and colour codes; drawn raw they tear the frame apart.
        _tail = (await reader.ReadToEndAsync()).Split('\n').Select(TerminalText.Plain).Where(l => l.Length > 0).ToArray();
    }

    public override IRenderable Render(RenderContext ctx)
    {
        var lines = _tail.TakeLast(Math.Max(5, ctx.Height - 6)).Select(l =>
        {
            var text = Markup.Escape(l.Length > ctx.Width - 6 ? l[..Math.Max(1, ctx.Width - 7)] + "…" : l);
            return l.Contains("[ERROR]") ? $"[red]{text}[/]" : l.Contains("[WARN]") ? $"[yellow]{text}[/]" : l.Contains("[OUT]") ? $"[grey]{text}[/]" : text;
        });
        return new Rows(new Markup(string.Join("\n", lines)), new Markup($"[grey]{InstallLog.Path} · {PanelBackupService.Size(_size)}[/]"));
    }

    public override IReadOnlyList<TuiAction> Actions => new List<TuiAction>
    {
        new('f', "Follow", () => Ops.FollowAsync("tail", "-n", "100", "-f", InstallLog.Path), "Ctrl+C to return") { Quick = true },
        new('u', "Upload for support", Ops.SupportUploadAsync, "secrets removed"),
        new('r', "Remote shell help", () => { AnsiConsole.Write(SupportService.SshxNotice()); return Task.CompletedTask; }, "sshx, ticket only"),
        new('c', "Clear log", () =>
        {
            if (Ask.Confirm("Empty install.log?", false)) File.WriteAllText(InstallLog.Path, "");
            return Task.CompletedTask;
        }, Danger: true),
    };
}
