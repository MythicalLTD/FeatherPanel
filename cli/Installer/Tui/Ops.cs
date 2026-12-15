using FeatherCli.Installer.Core;
using FeatherCli.Installer.Flows;
using FeatherCli.Installer.Platform;
using FeatherCli.Installer.Services;
using FeatherCli.Installer.Ui;
using Spectre.Console;

namespace FeatherCli.Installer.Tui;

/// <summary>Interactive operations behind TUI actions (run in normal terminal mode).</summary>
public static class Ops
{
    private static Task<bool> Run(string title, params InstallStep[] steps) => new StepRunner(title, steps).RunAsync();

    // ---- panel -------------------------------------------------------------------------------

    public static async Task InstallPanelAsync(AppState app)
    {
        var mode = Ask.Select("Install type", new List<Choice<string>>
        {
            new("docker", "Docker", "(recommended: everything in containers, easy updates)"),
            new("source", "From source", "(PHP + Node on the host; advanced, limited support)"),
        });
        if (mode == "docker")
        {
            await PanelFlow.InstallAsync(app.System, app.Options, app.Config, null);
            return;
        }
        await SourceInstallAsync(app);
    }

    /// <summary>Asks the source-install questions up front; null when the user backs out.</summary>
    public static SourcePlan? AskSourcePlan(InstallerOptions o)
    {
        AnsiConsole.Write(new Panel(new Markup(
                "Source installs put PHP (FrankenPHP), Node.js, MariaDB, Redis and Rust directly on this server\n" +
                "and build the panel from its git repository.\n" +
                "[yellow]They get best-effort support only.[/] Docker is the recommended way to run FeatherPanel."))
            .Header("[yellow] source install [/]").BorderColor(Theme.Warn).Border(BoxBorder.Rounded));
        if (!o.Yes && !Ask.Confirm("Continue with a source install?", false)) return null;

        var plan = new SourcePlan();
        var devEnv = InstallerOptions.Env("FP_DEV");
        plan.UseDev = o.UseDev || devEnv is "true" or "1" || (devEnv == null && Ask.Select("Version", new List<Choice<bool>>
        {
            new(false, "Latest stable release"),
            new(true, "Development branch"),
        }, false));
        if (plan.UseDev) plan.Branch = o.DevBranch ?? InstallerOptions.Env("FP_DEV_BRANCH") ?? Ask.Text("Branch", "develop");

        var access = InstallerOptions.Env("FP_ACCESS_METHOD");
        plan.CloudflareTunnel = access == "1" || (access == null && Ask.Confirm("Serve the panel through a Cloudflare Tunnel?", false));
        if (plan.CloudflareTunnel)
        {
            plan.TunnelToken = InstallerOptions.Env("FP_CF_TUNNEL_TOKEN") ?? Ask.Secret("Cloudflare Tunnel token");
            return plan;
        }
        plan.Domain = InstallerOptions.Env("FP_DOMAIN") ?? Ask.Text("Panel domain (e.g. panel.example.com)", validate: Ask.Domain);
        var ssl = InstallerOptions.Env("FP_SSL")?.ToLowerInvariant();
        plan.Ssl = ssl != null ? ssl is "y" or "yes" or "true" or "1" : Ask.Confirm("Get a free Let's Encrypt certificate (HTTPS)?", true);
        if (plan.Ssl) plan.Email = InstallerOptions.Env("FP_EMAIL") ?? Ask.Text("Email for certificate notices", $"admin@{plan.Domain}", Ask.Email);
        return plan;
    }

    public static async Task<bool> SourceInstallAsync(AppState app)
    {
        if (File.Exists(InstallerPaths.ComposeFile))
        {
            AnsiConsole.MarkupLine($"[red]A Docker install of FeatherPanel lives in {InstallerPaths.PanelRoot}.[/] Uninstall it before installing from source.");
            return false;
        }
        var plan = AskSourcePlan(app.Options);
        if (plan == null) return false;
        return await Run("Installing FeatherPanel from source", SourcePanelService.InstallSteps(app.System, plan).ToArray());
    }

    public static async Task<bool> SourceUpdateAsync(InstallerOptions o)
    {
        var plan = new SourcePlan { UseDev = o.UseDev, Branch = o.DevBranch ?? "develop" };
        // Follow what is checked out: a branch stays on that branch, a tag moves to the latest release.
        var root = InstallerPaths.PanelRoot;
        var head = await Shell.RunAsync("git", new[] { "-c", $"safe.directory={root}", "-C", root, "symbolic-ref", "--short", "-q", "HEAD" });
        if (!o.ForceStable && !plan.UseDev && head.Ok && !string.IsNullOrWhiteSpace(head.Output))
        {
            plan.UseDev = true;
            plan.Branch = head.Output.Trim();
        }

        var discard = false;
        var changes = await SourcePanelService.LocalChangesAsync();
        if (changes.Count > 0)
        {
            AnsiConsole.MarkupLine($"[yellow]The panel folder has {changes.Count} local change(s):[/]");
            foreach (var c in changes.Take(15)) AnsiConsole.MarkupLine($"  [grey]{Markup.Escape(c)}[/]");
            if (o.Unattended || !Theme.Interactive || !Ask.Confirm("Discard ALL local changes and update?", false))
            {
                AnsiConsole.MarkupLine("[red]Update cancelled.[/] Commit or stash the changes, then update again.");
                return false;
            }
            discard = true;
        }
        return await Run("Updating FeatherPanel (source)", SourcePanelService.UpdateSteps(plan, discard).ToArray());
    }

    public static async Task UpdatePanelAsync(AppState app)
    {
        if (SourcePanelService.Mode() == "source")
        {
            await SourceUpdateAsync(app.Options);
            return;
        }
        await PanelFlow.UpdateAsync(app.System, app.Options, app.Config);
    }

    public static async Task UninstallPanelAsync()
    {
        if (SourcePanelService.Mode() == "source")
        {
            if (!Ask.TypeToConfirm("Remove the source install of FeatherPanel?", "yes")) return;
            var removeFiles = Ask.Confirm($"Also delete {InstallerPaths.PanelRoot} (code, uploads, .env)? The database is kept either way.", false, "Delete", "Keep", danger: true);
            await Run("Uninstalling FeatherPanel (source)", SourcePanelService.RemoveSteps(removeFiles).ToArray());
            return;
        }

        AnsiConsole.Write(new Panel(new Markup(
                "This permanently deletes:\n  [red]•[/] all FeatherPanel containers [bold]and their volumes (database, uploads)[/]\n" +
                "  [red]•[/] .env secrets and docker-compose.yml\n  [red]•[/] the Cloudflare Tunnel and its DNS record (if set up here)\n" +
                "  [red]•[/] the host updater service and the 'featherpanel' command\n\n" +
                "[grey]backups/ and migrations/ in /var/www/featherpanel are kept.[/]"))
            .Header("[red] uninstall [/]").BorderColor(Theme.Bad).Border(BoxBorder.Rounded));
        if (Ask.Confirm("Create a backup first?", true))
            await Run("Backup before uninstall", new InstallStep("Create panel backup", async ctx => ctx.Note(Path.GetFileName(await PanelBackupService.CreateAsync(ArchiveKind.Backup, ctx.Log, ctx.Note, ctx.Progress)))) { Optional = true });
        if (!Ask.TypeToConfirm("Really uninstall FeatherPanel?", "uninstall")) return;
        await Run("Uninstalling FeatherPanel", new InstallStep("Remove containers, volumes and files", ctx => DockerPanelService.UninstallAsync(ctx.Log)));
    }

    public static Task ComposeAsync(string action) =>
        Run($"{char.ToUpper(action[0])}{action[1..]} panel", new InstallStep($"docker compose {action}", ctx => DockerPanelService.ComposeActionAsync(action, ctx.Log)));

    public static async Task FollowAsync(string file, params string[] args)
    {
        AnsiConsole.MarkupLine("[grey]Following output. Press Ctrl+C to go back.[/]");
        await Shell.RunInteractiveAsync(file, args);
    }

    public static async Task FirewallAsync(AppState app)
    {
        var plan = await FirewallService.PlanAsync(app.Config.PanelPort);
        var grid = Draw.KeyValues(
            ("why", Markup.Escape(plan.Reason)),
            ("allow", string.Join(", ", plan.Allow.Select(p => $"{p}/tcp"))),
            ("block", plan.Deny is { } d ? $"{d}/tcp (direct panel access)" : "nothing"),
            ("ufw", plan.Ufw ? plan.UfwActive ? "[green]active[/]" : "[yellow]installed, inactive (skipped)[/]" : "[grey]not installed[/]"),
            ("iptables", plan.Iptables ? "[green]available[/]" : "[grey]not installed[/]"));
        AnsiConsole.Write(new Panel(grid).Header(" firewall plan ").BorderColor(Theme.Accent).Padding(2, 1).Border(BoxBorder.Rounded));
        AnsiConsole.MarkupLine("[grey]Make sure SSH stays reachable: these rules only add allows for the web ports and one deny for the panel port.[/]");
        if (!Ask.Confirm("Apply these rules?", true)) return;
        await Run("Firewall", new InstallStep("Apply rules", ctx => FirewallService.ApplyAsync(plan, ctx.Log)));
    }

    // ---- cloudflare --------------------------------------------------------------------------

    public static async Task<bool> TunnelSetupAsync(AppState app)
    {
        // FP_CF_MODE / FP_TUNNEL_TOKEN match install.bash, so panel-generated commands keep working.
        var envToken = InstallerOptions.Env("FP_TUNNEL_TOKEN");
        var mode = InstallerOptions.Env("FP_CF_MODE") switch
        {
            "1" => 1,
            "2" => 2,
            _ when envToken != null => 2,
            _ => Ask.Select("How do you want to set up the tunnel?", new List<Choice<int>>
            {
                new(1, "Automatic", "(Global API key: creates tunnel, DNS and routing)"),
                new(2, "I have a tunnel token", "(created in the Zero Trust dashboard)"),
            }),
        };

        string token;
        if (mode == 2)
        {
            AnsiConsole.MarkupLine($"[grey]In Zero Trust → Networks → Tunnels, route your hostname to [bold]http://localhost:{app.Config.PanelPort}[/].[/]");
            token = envToken ?? Ask.Secret("Tunnel token");
            return await Run("Cloudflare Tunnel",
                new InstallStep("Install cloudflared", ctx => CloudflareService.InstallCloudflaredAsync(ctx.Log)),
                new InstallStep("Start tunnel service", ctx => CloudflareService.InstallServiceAsync(token, ctx.Log)),
                new InstallStep("Save settings", _ =>
                {
                    EnvFile.Set(new Dictionary<string, string?> { ["CF_TUNNEL_TOKEN"] = token });
                    return Task.CompletedTask;
                }));
        }

        AnsiConsole.Write(new Panel(new Markup(
                "Before continuing, make sure that in your Cloudflare account:\n" +
                "  [green]✓[/] Zero Trust is enabled (one.dash.cloudflare.com)\n" +
                "  [green]✓[/] a billing address is set (required for tunnels, the free plan is fine)\n" +
                "  [green]✓[/] the domain is added to this account"))
            .Header(" requirements ").BorderColor(Theme.Accent).Border(BoxBorder.Rounded));

        var saved = EnvFile.Read();
        var email = InstallerOptions.Env("FP_EMAIL") ?? Ask.Text("Cloudflare account email", saved.GetValueOrDefault("CF_EMAIL"), Ask.Email);
        var key = InstallerOptions.Env("FP_API_KEY") ?? Ask.Secret("Global API key");
        var host = InstallerOptions.Env("FP_HOSTNAME") ?? Ask.Text("Hostname for the panel", saved.GetValueOrDefault("CF_HOSTNAME") ?? ReverseProxyService.FindConfiguredDomain(), Ask.Domain);
        var cf = new CloudflareService(email, key);

        IReadOnlyList<CfAccount> accounts = Array.Empty<CfAccount>();
        await AnsiConsole.Status().Spinner(Spinner.Known.Dots12).StartAsync("Checking credentials…", async _ => accounts = await cf.AccountsAsync());
        if (accounts.Count == 0) throw new InstallerException("No Cloudflare accounts found for these credentials.");
        var account = accounts.Count == 1 ? accounts[0]
            : Ask.Select("Which Cloudflare account?", accounts.Select(a => new Choice<CfAccount>(a, a.Name, a.Id)).ToList());

        string tunnelId = "", tunnelName = CloudflareService.TunnelNameFor(host), zoneId = "";
        var ok = await Run("Cloudflare Tunnel",
            new InstallStep("Find or create tunnel", async ctx =>
            {
                tunnelId = await cf.FindTunnelAsync(account.Id, tunnelName) ?? "";
                if (tunnelId.Length == 0)
                {
                    tunnelId = await cf.CreateTunnelAsync(account.Id, tunnelName);
                    ctx.Note($"created {tunnelName}");
                }
                else ctx.Note($"reusing {tunnelName}");
            }),
            new InstallStep("Route hostname to the panel", async ctx =>
            {
                await cf.SetIngressAsync(account.Id, tunnelId, host, $"http://localhost:{app.Config.PanelPort}");
                var zone = await cf.FindZoneAsync(host);
                zoneId = zone.Id;
                await cf.UpsertCnameAsync(zone.Id, host, $"{tunnelId}.cfargotunnel.com");
                ctx.Note($"{host} → localhost:{app.Config.PanelPort}");
            }),
            new InstallStep("Install cloudflared", ctx => CloudflareService.InstallCloudflaredAsync(ctx.Log)),
            new InstallStep("Start tunnel service", async ctx =>
            {
                var token = await cf.TunnelTokenAsync(account.Id, tunnelId);
                await CloudflareService.InstallServiceAsync(token, ctx.Log);
                EnvFile.Set(new Dictionary<string, string?>
                {
                    ["CF_EMAIL"] = email, ["CF_API_KEY"] = key, ["ACCOUNT_ID"] = account.Id, ["TUNNEL_ID"] = tunnelId,
                    ["TUNNEL_NAME"] = tunnelName, ["ZONE_ID"] = zoneId, ["CF_HOSTNAME"] = host, ["CF_TUNNEL_TOKEN"] = token,
                });
            }));
        if (ok) AnsiConsole.MarkupLine($"[green]✓[/] The panel should be reachable at [bold]https://{Markup.Escape(host)}[/] within a minute.");
        return ok;
    }

    public static async Task TunnelRemoveAsync()
    {
        if (!Ask.TypeToConfirm("Remove the Cloudflare Tunnel (service, tunnel and DNS record)?", "yes")) return;
        var cf = CloudflareService.FromEnvFile();
        await Run("Removing Cloudflare Tunnel",
            new InstallStep("Delete tunnel and DNS record", async ctx =>
            {
                if (cf == null) StepContext.Skip("no API credentials saved (token-only setup)");
                await cf!.DeleteAsync(ctx.Log);
            }) { Optional = true },
            new InstallStep("Remove cloudflared service", ctx => CloudflareService.RemoveServiceAsync(ctx.Log)),
            new InstallStep("Forget saved tunnel", _ =>
            {
                EnvFile.Set(new Dictionary<string, string?> { ["TUNNEL_ID"] = null, ["TUNNEL_NAME"] = null, ["CF_TUNNEL_TOKEN"] = null, ["CF_HOSTNAME"] = null, ["ZONE_ID"] = null });
                return Task.CompletedTask;
            }));
    }

    // ---- backups ------------------------------------------------------------------------------

    public static Task PanelArchiveAsync(ArchiveKind kind) => Run(kind == ArchiveKind.Backup ? "Panel backup" : "Migration package",
        new InstallStep(kind == ArchiveKind.Backup ? "Create backup" : "Create migration package", async ctx =>
        {
            var path = await PanelBackupService.CreateAsync(kind, ctx.Log, ctx.Note, ctx.Progress);
            ctx.Info($"Saved {path}");
            ctx.Note($"{Path.GetFileName(path)} · {PanelBackupService.Size(new FileInfo(path).Length)}");
        }));

    private static ArchiveFile? PickArchive(IReadOnlyList<ArchiveFile> files, string title, bool allowPath)
    {
        var choices = files.Select(f => new Choice<ArchiveFile?>(f, f.Name, $"{PanelBackupService.Size(f.Size)} · {f.Created:yyyy-MM-dd HH:mm}")).ToList();
        if (allowPath) choices.Add(new Choice<ArchiveFile?>(new ArchiveFile("", ArchiveKind.Migration, 0, DateTime.Now), "Enter a path…"));
        choices.Add(new Choice<ArchiveFile?>(null, "Cancel"));
        if (choices.Count == 1)
        {
            AnsiConsole.MarkupLine("[grey]Nothing found.[/]");
            return null;
        }
        var pick = Ask.Select(title, choices);
        if (pick is { Path: "" })
        {
            var path = Ask.Text("Path to the .tar.gz", validate: p => File.Exists(p) ? null : "File not found");
            return new ArchiveFile(path, ArchiveKind.Migration, new FileInfo(path).Length, File.GetLastWriteTime(path));
        }
        return pick;
    }

    public static async Task PanelRestoreAsync(AppState app, bool import, ArchiveFile? archive = null)
    {
        archive ??= PickArchive(PanelBackupService.List(includeHomeDirs: import), import ? "Import which package?" : "Restore which backup?", allowPath: true);
        if (archive == null) return;
        AnsiConsole.MarkupLine("[red]Everything currently in the panel database is replaced by the archive.[/]");
        if (!Ask.TypeToConfirm($"Restore {archive.Name}?", "yes")) return;
        var restoreConfig = !File.Exists(InstallerPaths.ComposeFile) || Ask.Confirm("Also restore docker-compose.yml and .env from the archive?", import);

        var steps = new List<InstallStep>();
        if (!Shell.CommandExists("docker"))
            steps.Add(new InstallStep("Install Docker engine", ctx => DockerPanelService.InstallDockerEngineAsync(ctx.Log)));
        steps.Add(new InstallStep("Restore volumes and start", ctx => PanelBackupService.RestoreAsync(archive.Path, restoreConfig, ctx.Log, ctx.Note, ctx.Progress)));
        steps.Add(new InstallStep("Wait for containers", async ctx => await DockerPanelService.WaitHealthyAsync(ctx.Note, TimeSpan.FromMinutes(3))) { Optional = true });
        if (import)
            steps.Add(new InstallStep("Host updater and command", async ctx =>
            {
                await HostIntegrationService.InstallUpdaterAsync(ctx.Log);
                HostIntegrationService.InstallPanelCommand(ctx.Log);
            }) { Optional = true });
        await new StepRunner(import ? "Importing migration" : "Restoring backup", steps).RunAsync();
        if (import)
            AnsiConsole.MarkupLine("[grey]If the domain moved with the panel, point DNS at this server and set up the web server and certificate under Access and Certificates.[/]");
    }

    public static async Task DeleteArchiveAsync(IReadOnlyList<ArchiveFile> files, ArchiveFile? archive = null)
    {
        archive ??= PickArchive(files, "Delete which archive?", allowPath: false);
        if (archive == null || !Ask.TypeToConfirm($"Delete {archive.Name}?", "yes")) return;
        File.Delete(archive.Path);
        var meta = archive.Path[..^".tar.gz".Length] + ".meta.json";
        if (File.Exists(meta)) File.Delete(meta);
        AnsiConsole.MarkupLine($"[green]✓[/] Deleted {Markup.Escape(archive.Name)}");
    }

    public static async Task WingsArchiveAsync(ArchiveKind kind)
    {
        var mode = kind == ArchiveKind.Migration ? WingsBackupMode.Full : Ask.Select("What to include", new List<Choice<WingsBackupMode>>
        {
            new(WingsBackupMode.Volumes, "Server files", "(volumes)"),
            new(WingsBackupMode.Full, "Everything", "(volumes, server backups, config.yml)"),
            new(WingsBackupMode.UserBackupsOnly, "Only the backups users made"),
        });
        var stop = Ask.Confirm("Stop Wings during the backup for a consistent copy? (servers go offline briefly)", true);
        await Run(kind == ArchiveKind.Backup ? "Wings backup" : "Wings migration package",
            new InstallStep("Create archive", async ctx => ctx.Note(Path.GetFileName(await WingsBackupService.CreateAsync(kind, mode, stop, ctx.Log, ctx.Note)))));
    }

    public static async Task WingsRestoreAsync(ArchiveFile? archive = null)
    {
        archive ??= PickArchive(WingsBackupService.List(), "Restore which archive?", allowPath: true);
        if (archive == null || !Ask.TypeToConfirm($"Restore {archive.Name} over the current node data?", "yes")) return;
        await Run("Restoring Wings", new InstallStep("Restore node data", ctx => WingsBackupService.RestoreAsync(archive.Path, ctx.Log, ctx.Note)));
    }

    /// <summary>A damaged archive is a finding, not an installer error: no failure panel, no support upload.</summary>
    public static async Task VerifyArchiveAsync(ArchiveFile archive)
    {
        VerifyResult? result = null;
        await new StepRunner($"Verifying {archive.Name}", new[]
        {
            new InstallStep("Read the whole archive", async ctx =>
            {
                ctx.Note(PanelBackupService.Size(archive.Size));
                result = await ArchiveInspector.VerifyAsync(archive, ctx.Log);
                ctx.Note(result.Message);
            }),
        }) { OfferSupport = false }.RunAsync();
        if (result is { Ok: false })
            AnsiConsole.Write(new Panel(new Markup($"[bold]{Markup.Escape(archive.Name)}[/]: {Markup.Escape(result.Message)}.\n[grey]Do not rely on it. Make a fresh backup, and if it came from another server, copy it again.[/]"))
                .Header("[red] archive is not usable [/]").BorderColor(Theme.Bad).Border(BoxBorder.Rounded));
    }

    public static async Task OffsiteSetupAsync(AppState app)
    {
        var current = OffsiteService.Configured(app.Config);
        AnsiConsole.Write(new Panel(new Markup(
                "Copies backups to another server over SSH, so a dead disk or a lost VPS does not take them with it.\n" +
                "[grey]A dedicated key is created on this server; you add its public key on the other one.\n" +
                "Scheduled backups are copied right after they are made.[/]"))
            .Header(" off-site backups ").BorderColor(Theme.Accent).Border(BoxBorder.Rounded));
        if (current != null)
        {
            var what = Ask.Select($"Off-site target: {current}", new List<Choice<string>>
            {
                new("test", "Test the connection"),
                new("change", "Change the target"),
                new("key", "Show the public key again"),
                new("off", "Turn off-site copies off"),
            });
            if (what == "off")
            {
                app.Config.Set("BACKUP_REMOTE", "");
                app.Config.Save();
                AnsiConsole.MarkupLine("[green]✓[/] Off-site copies are off. Copies already on the remote are kept.");
                return;
            }
            if (what == "key") { ShowKey(await OffsiteService.EnsureKeyAsync(_ => { })); return; }
            if (what == "test") { await TestOffsiteAsync(current); return; }
        }

        var target = Ask.Text("Remote folder (user@host:/path)", current == null ? "" : $"{current.User}@{current.Host}:{current.Path}", OffsiteService.ValidateTarget).Trim();
        var port = Ask.Text("SSH port", current?.Port.ToString() ?? "22", v => int.TryParse(v, out var p) && p is > 0 and < 65536 ? null : "1–65535");
        app.Config.Set("BACKUP_REMOTE", target);
        app.Config.Set("BACKUP_REMOTE_PORT", port);
        app.Config.Save();
        var t = OffsiteService.Configured(app.Config)!;

        ShowKey(await OffsiteService.EnsureKeyAsync(m => AnsiConsole.MarkupLine($"[grey]{Markup.Escape(m)}[/]")));
        Ask.Pause($"Add the key on {t.Host}, then press any key to test");
        if (await TestOffsiteAsync(t) && PanelBackupService.List().FirstOrDefault() is { } latest
            && Ask.Confirm($"Copy the newest backup ({latest.Name}) now?", true))
            await OffsiteCopyAsync(app, latest);
    }

    private static void ShowKey(string key)
    {
        AnsiConsole.Write(new Panel(new Text(key)).Header(" public key ").BorderColor(Theme.Good).Border(BoxBorder.Rounded));
        AnsiConsole.MarkupLine("[grey]On the remote, as that user:[/] mkdir -p ~/.ssh && echo '[bold]<key above>[/]' >> ~/.ssh/authorized_keys");
    }

    private static Task<bool> TestOffsiteAsync(OffsiteService.Target t) => Run("Off-site connection",
        new InstallStep($"Log in to {t.Host} and write to {t.Path}", ctx => OffsiteService.TestAsync(t, ctx.Log)));

    public static async Task OffsiteCopyAsync(AppState app, ArchiveFile archive)
    {
        var t = OffsiteService.Configured(app.Config);
        if (t == null)
        {
            AnsiConsole.MarkupLine("[yellow]No off-site target yet.[/]");
            if (Ask.Confirm("Set one up now?", true)) await OffsiteSetupAsync(app);
            return;
        }
        await Run("Off-site copy", new InstallStep($"Copy {archive.Name} to {t.Host}", ctx => OffsiteService.CopyAsync(t, archive.Path, ctx.Log, ctx.Note)));
    }

    // ---- daemons ------------------------------------------------------------------------------

    public static async Task<bool> DaemonInstallAsync(Daemon d, bool configure = true)
    {
        // install.bash names for the panel's quick-install commands.
        if (InstallerOptions.Env($"FP_{d.Id.ToUpperInvariant()}_SKIP_CONFIGURE") is "1" or "true" or "yes") configure = false;
        var channelEnv = InstallerOptions.Env($"FP_{d.Id.ToUpperInvariant()}_CHANNEL")?.ToLowerInvariant();
        var nightly = channelEnv is "nightly" or "dev" || (channelEnv == null && Ask.Select("Channel", new List<Choice<bool>>
        {
            new(false, "Stable", "(published releases)"),
            new(true, "Nightly", "(latest builds; may break)"),
        }));
        var steps = new List<InstallStep>();
        if (d == Daemon.Quilld || d == Daemon.Nest) steps.Add(new InstallStep("Install Docker engine", ctx => DockerPanelService.InstallDockerEngineAsync(ctx.Log)));
        steps.Add(new InstallStep($"Install {d.Title}", ctx => DaemonService.InstallAsync(d, nightly, ctx.Log)));
        if (!await new StepRunner($"Installing {d.Title}", steps).RunAsync()) return false;
        if (!configure) return true;

        if (d == Daemon.Quilld && Theme.Interactive && Ask.Confirm("Run the FeatherQuilld setup wizard now?", true))
            await DaemonConfigureAsync(d);
        if (d == Daemon.Tail && InstallerOptions.Env("FP_TAIL_TOKEN") == null && Theme.Interactive)
            await TailTokenAsync();
        if (d == Daemon.Nest && !DaemonService.NestConfigured()
            && (InstallerOptions.Env("FP_NEST_PUBLIC_HOST") != null || (Theme.Interactive && Ask.Confirm("Configure FeatherNest now?", true))))
            await NestConfigureAsync();
        if (d == Daemon.Proxy)
        {
            if (DaemonService.ProxyConfigured()) await Shell.RunAsync("systemctl", new[] { "enable", "--now", "featherproxy" });
            else if (Theme.Interactive && Ask.Confirm("Set up this node for FeatherProxy now?", true)) await ProxyConfigureAsync();
        }
        return true;
    }

    public static async Task DaemonConfigureAsync(Daemon d)
    {
        var bin = DaemonService.Binary(d) ?? throw new InstallerException($"{d.Title} is not installed.");
        var code = await Shell.RunInteractiveAsync(bin, new[] { d.ConfigureCommand ?? "configure" });
        if (code == 0 && d.Unit != null) await Shell.RunAsync("systemctl", new[] { "enable", "--now", d.Unit });
        AnsiConsole.MarkupLine(code == 0 ? $"[green]✓ {d.Title} configured.[/]" : $"[red]✗ {bin} exited with {code}.[/]");
    }

    public static async Task TailTokenAsync()
    {
        AnsiConsole.MarkupLine("[grey]Create the Proxmox node in the panel; it shows the API token for FeatherTail.[/]");
        var token = Ask.Text("FeatherTail API token (empty to skip)", "");
        if (token.Length == 0) return;
        var bind = Ask.Text("Listen address", "0.0.0.0:8686");
        DaemonService.ConfigureTailFromEnv(m => AnsiConsole.MarkupLine($"[grey]{Markup.Escape(m)}[/]"), token, bind);
        await Shell.RunAsync("systemctl", new[] { "restart", "feathertail" });
        AnsiConsole.MarkupLine("[green]✓[/] FeatherTail restarted with the new token.");
    }

    /// <summary>
    /// `feathernest configure --public-host H` writes config.yml with a fresh API token; then the agent starts.
    /// The host is what game servers and users connect to (FP_NEST_PUBLIC_HOST for unattended installs).
    /// </summary>
    public static async Task NestConfigureAsync()
    {
        var host = InstallerOptions.Env("FP_NEST_PUBLIC_HOST");
        if (host == null)
        {
            var guess = (await SystemInfo.DetectPublicIpsAsync()).V4 ?? Environment.MachineName;
            AnsiConsole.MarkupLine("[grey]Public host: the address clients use to reach the databases (a hostname like db.example.com, or this server's IP).[/]");
            host = Ask.Text("Public host", guess, v => v.Length > 0 && !v.Contains(' ') ? null : "Enter a hostname or IP");
        }
        if (DaemonService.NestConfigured() && !Ask.Confirm($"{DaemonService.NestConfig} exists. Write a new one (new API token)?", false))
        {
            await Shell.RunAsync("systemctl", new[] { "enable", "--now", "feathernest" });
            return;
        }
        var ok = await Run("Configuring FeatherNest",
            new InstallStep($"feathernest configure --public-host {host}", async ctx =>
            {
                var r = await Shell.RunAsync("feathernest", new[] { "configure", "--public-host", host }, ctx.Log);
                if (!r.Ok) throw new InstallerException("feathernest configure failed.", r.Output.Split('\n', StringSplitOptions.RemoveEmptyEntries).LastOrDefault());
            }),
            new InstallStep("Enable and start feathernest", async ctx =>
            {
                await Shell.RunAsync("systemctl", new[] { "enable", "feathernest" }, ctx.Log);
                await Shell.RunAsync("systemctl", new[] { "restart", "feathernest" }, ctx.Log);
                if (!await Shell.ServiceActiveAsync("feathernest"))
                    throw new InstallerException("feathernest did not start.", "Check 'journalctl -u feathernest -n 50'.");
            }));
        if (ok)
            AnsiConsole.MarkupLine($"[green]✓[/] FeatherNest runs. Add this node in FeatherPanel with the API token from [bold]{DaemonService.NestConfig}[/] [grey](api section)[/].");
    }

    /// <summary>Shows the node's WireGuard key, opens config.yml in an editor, opens UDP 51830 and starts the agent.</summary>
    public static async Task ProxyConfigureAsync()
    {
        var key = (await Shell.RunAsync("featherproxy", new[] { "key" })).Output.Trim().Split('\n').LastOrDefault() ?? "";
        AnsiConsole.Write(new Panel(new Markup(
                "1. In FeatherPanel open [bold]Admin → Private networks → Mesh nodes[/] and add this node.\n" +
                (key.Length > 0 ? $"2. Paste this node's WireGuard public key there:\n   [bold]{Markup.Escape(key)}[/]\n" : "2. Run [bold]featherproxy key[/] and paste the key into the panel.\n") +
                $"3. Copy the config the panel shows into [bold]{DaemonService.ProxyConfig}[/] (the editor opens next).\n" +
                $"[grey]Nodes talk over UDP {DaemonService.ProxyWireGuardPort}; the agent API stays on 127.0.0.1:8443 unless you change api.host.[/]"))
            .Header(" FeatherProxy node setup ").BorderColor(Theme.Accent).Padding(1, 0).Border(BoxBorder.Rounded));

        DaemonService.PrepareProxyConfig(_ => { });
        if (Ask.Confirm($"Open {DaemonService.ProxyConfig} in an editor now?", true))
        {
            var editor = Environment.GetEnvironmentVariable("EDITOR") is { Length: > 0 } e ? e
                : Shell.CommandExists("nano") ? "nano" : "vi";
            await Shell.RunInteractiveAsync(editor, new[] { DaemonService.ProxyConfig });
        }
        if (!DaemonService.ProxyConfigured())
        {
            AnsiConsole.MarkupLine("[yellow]config.yml has no node_id yet.[/] Paste the panel's node config, then use Daemons → FeatherProxy → Set up node.");
            return;
        }
        await Run("Starting FeatherProxy",
            new InstallStep($"Allow UDP {DaemonService.ProxyWireGuardPort} (WireGuard)", async ctx =>
            {
                if (!Shell.CommandExists("ufw") || !(await Shell.RunAsync("ufw", new[] { "status" })).Output.Contains("Status: active"))
                    StepContext.Skip("no active ufw; open the port at your provider if it filters traffic");
                await Shell.RunAsync("ufw", new[] { "allow", $"{DaemonService.ProxyWireGuardPort}/udp" }, ctx.Log);
            }) { Optional = true },
            new InstallStep("Enable and start featherproxy", async ctx =>
            {
                await Shell.RunAsync("systemctl", new[] { "enable", "featherproxy" }, ctx.Log);
                var r = await Shell.RunAsync("systemctl", new[] { "restart", "featherproxy" }, ctx.Log);
                if (!r.Ok || !await Shell.ServiceActiveAsync("featherproxy"))
                    throw new InstallerException("featherproxy did not start.", "Check 'journalctl -u featherproxy -n 50' for the config error.");
            }));
    }

    public static async Task DaemonUninstallAsync(Daemon d)
    {
        if (!Ask.TypeToConfirm($"Uninstall {d.Title}?", "yes")) return;
        var cfg = d.ConfigDirs.Length > 0 && Ask.Confirm($"Also delete its configuration ({string.Join(", ", d.ConfigDirs)})?", false);
        var data = d.DataDirs.Length > 0 && Ask.Confirm($"Also delete its data ({string.Join(", ", d.DataDirs)})? This cannot be undone", false);
        await Run($"Uninstalling {d.Title}", new InstallStep($"Remove {d.Title}", ctx => DaemonService.UninstallAsync(d, cfg, data, ctx.Log)));
    }

    // ---- databases ----------------------------------------------------------------------------

    /// <summary>New database host: pick an engine, where it listens, then run it in Docker (or MariaDB on the host).</summary>
    public static async Task DatabaseHostAsync()
    {
        AnsiConsole.Write(new Panel(new Markup(
                "A [bold]database host[/] lets the panel hand every game server its own database.\n" +
                "Each engine runs in its own Docker container with a volume for its data and a generated admin login.\n" +
                "[grey]Run it on the panel server, a Wings node or a separate box; the panel only needs to reach the port.[/]"))
            .Header($" {Theme.GradientText("◆ database host", 0.2, bold: true)} ").BorderColor(Theme.Accent).Border(BoxBorder.Rounded).Padding(1, 0));

        var existing = await DatabaseHostService.ListAsync();
        var native = await RemoteDatabaseService.ServiceAsync();
        var choices = DatabaseHostService.Engines.Select(e => new Choice<string>(e.Id, e.Title,
            existing.Any(h => h.Engine == e) ? "(already running here)" : $"({e.Hint})")).ToList();
        choices.Add(new("native", "MariaDB installed on the host", native != null ? $"({native} found; no Docker)" : "(apt package, no Docker)"));
        var pick = Ask.Select("Which database engine?", choices);
        if (pick == "native")
        {
            await RemoteDatabaseAsync();
            return;
        }

        var engine = DatabaseHostService.Engine(pick)!;
        if (existing.FirstOrDefault(h => h.Engine == engine) is { } running)
        {
            AnsiConsole.MarkupLine($"[grey]{engine.Title} already runs here as {running.Container}. Its login:[/]");
            await ShowDatabaseLoginAsync(running);
            return;
        }

        var docker = Shell.CommandExists("docker");
        if (!docker && !Ask.Confirm("Docker isn't installed. Install it now?", true)) return;

        var binds = new List<Choice<string>>();
        foreach (var (address, nic, isPrivate) in DatabaseHostService.LocalAddresses().Where(a => a.Private))
            binds.Add(new(address, $"Private network {address}", $"({nic}; only machines on that network)"));
        binds.Add(new("0.0.0.0", "Every interface", "(reachable from the internet; Docker ports skip ufw)"));
        binds.Add(new("127.0.0.1", "Only this server", "(for a panel running on this machine)"));
        var bind = Ask.Select("Where should it listen?", binds);

        var port = int.Parse(Ask.Text("Port", DatabaseHostService.SuggestPort(engine.Port).ToString(), v =>
            !int.TryParse(v, out var p) || p is < 1 or > 65535 ? "1–65535" : !DatabaseHostService.PortFree(p) ? $"Port {p} is in use" : null));

        var join = false;
        if (await DatabaseHostService.PanelNetworkAsync() != null)
            join = Ask.Confirm("The panel runs here too. Connect it straight to the database over Docker's network?", true);

        DbHostCredentials? login = null;
        var steps = new List<InstallStep>();
        if (!docker) steps.Add(new("Install Docker engine", ctx => DockerPanelService.InstallDockerEngineAsync(ctx.Log)));
        steps.Add(new($"Run {engine.Title} on {bind}:{port}", async ctx =>
        {
            login = await DatabaseHostService.CreateAsync(new DatabaseHostService.CreateOptions(engine, bind, port, join), ctx.Log, ctx.Note);
        }));
        if (!await Run($"{engine.Title} database host", steps.ToArray()) || login == null) return;
        ShowDatabaseLogin(engine, login);
    }

    public static async Task ShowDatabaseLoginAsync(DbHostInstance host)
    {
        var login = await DatabaseHostService.CredentialsAsync(host);
        if (login == null)
        {
            AnsiConsole.MarkupLine($"[red]Could not read the login from {Markup.Escape(host.Container)}.[/]");
            return;
        }
        ShowDatabaseLogin(host.Engine, login);
    }

    private static void ShowDatabaseLogin(DbEngine engine, DbHostCredentials login)
    {
        var grid = Draw.KeyValues(
            ("type", $"[bold]{Markup.Escape(login.Type)}[/]"),
            ("host", login.PanelHost != null
                ? $"[bold]{Markup.Escape(login.PanelHost)}[/] [grey](from this panel)[/] · {Markup.Escape(login.Host)} [grey](from elsewhere)[/]"
                : $"[bold]{Markup.Escape(login.Host)}[/]"),
            ("port", login.PanelHost != null && login.Port != engine.Port
                ? $"[bold]{engine.Port}[/] [grey](from this panel)[/] · {login.Port} [grey](from elsewhere)[/]"
                : $"[bold]{login.Port}[/]"),
            ("username", $"[bold]{Markup.Escape(login.User)}[/]"),
            ("password", $"[bold]{Markup.Escape(login.Password)}[/]"));
        AnsiConsole.Write(new Panel(grid)
            .Header($"[{Theme.Hex(Theme.Good)}] add this under Admin → Database Hosts [/]").BorderColor(Theme.Good).Padding(2, 1).Border(BoxBorder.Rounded));
        AnsiConsole.MarkupLine($"[grey]Show it again any time: Databases page → select {engine.Container} → Show login.[/]");
    }

    public static async Task RemoteDatabaseAsync()
    {
        AnsiConsole.Write(new Panel(new Markup(
                "Prepares this server as a [bold]Database Host[/] for FeatherPanel:\n" +
                "  • MySQL/MariaDB listens on all interfaces (0.0.0.0)\n" +
                "  • optionally opens 3306/tcp in the firewall\n" +
                "  • creates a [bold]featherworker[/] user with full privileges for the panel\n\n" +
                "[yellow]Only expose 3306 to the networks your nodes are on.[/]"))
            .Header(" remote databases ").BorderColor(Theme.Accent).Border(BoxBorder.Rounded));
        var service = await RemoteDatabaseService.ServiceAsync();
        var install = false;
        if (service == null)
        {
            install = Ask.Confirm("No MySQL/MariaDB server found. Install MariaDB now?", true);
            if (!install) return;
        }
        var firewall = Ask.Confirm("Open port 3306 in the firewall?", false);
        string? rootPassword = null;
        if (service != null && !await RemoteDatabaseService.RootSocketWorksAsync())
            rootPassword = Ask.Secret("MySQL root password");

        RemoteDbResult? result = null;
        var ok = await Run("Remote database host",
            new InstallStep("Configure server and create featherworker", async ctx => result = await RemoteDatabaseService.SetupAsync(install, firewall, rootPassword, ctx.Log)));
        if (!ok || result == null) return;
        AnsiConsole.Write(new Panel(Draw.KeyValues(
                ("host", $"[bold]{Markup.Escape(result.Host)}[/]"), ("port", "3306"),
                ("username", result.User), ("password", $"[bold]{Markup.Escape(result.Password)}[/]")))
            .Header("[green] add this under Admin → Database Hosts [/]").BorderColor(Theme.Good).Padding(2, 1).Border(BoxBorder.Rounded));
        AnsiConsole.MarkupLine("[yellow]This password is shown once. The user has global privileges; keep it secret.[/]");
    }

    // ---- settings -----------------------------------------------------------------------------

    public static async Task SupportUploadAsync()
    {
        AnsiConsole.MarkupLine("[grey]The newest part of install.log goes to pastes.mythicalsystems.org. Tokens, keys and passwords are removed first.[/]");
        if (!Ask.Confirm("Upload now?", true)) return;
        SupportService.PasteResult? paste = null;
        await AnsiConsole.Status().Spinner(Spinner.Known.Dots12).StartAsync("Uploading…", async _ => paste = await SupportService.UploadAsync("control center"));
        AnsiConsole.MarkupLine($"[green]✓[/] Share this link with support: [bold][link={paste!.Url}]{Markup.Escape(paste.Url)}[/][/]");
        SupportService.Hint();
    }

    public static async Task ScheduleAsync(AppState app, MaintenanceService.Job job)
    {
        var current = MaintenanceService.Current(app.Config, job);
        if (job == MaintenanceService.Update)
            AnsiConsole.MarkupLine("[grey]Each run backs up the panel (if 'Backup before update' is on), updates it, and rolls back to the previous images if the new ones don't start.[/]");
        var schedule = Ask.Select(job.Description, new List<Choice<Schedule>>
        {
            new(Schedule.Off, "Off"),
            new(Schedule.Daily, "Daily", $"(around {job.Time})"),
            new(Schedule.Weekly, "Weekly", $"(Sundays around {job.Time})"),
        }, current);
        if (job == MaintenanceService.Backup && schedule != Schedule.Off)
        {
            var keep = Ask.Text("How many panel backups to keep", MaintenanceService.Keep(app.Config).ToString(),
                v => int.TryParse(v, out var n) && n is > 0 and <= 365 ? null : "1–365");
            app.Config.Set("BACKUP_KEEP", keep);
        }
        await Run(job.Description, new InstallStep(schedule == Schedule.Off ? "Remove timer" : "Install systemd timer",
            ctx => MaintenanceService.ApplyAsync(app.Config, job, schedule, ctx.Log)));
    }

    public static Task EditSettingAsync(AppState app, string key)
    {
        var c = app.Config;
        switch (key)
        {
            case "PANEL_PORT":
                c.PanelPort = int.Parse(Ask.Text("Panel port (host side)", c.PanelPort.ToString(),
                    v => int.TryParse(v, out var p) && p is > 0 and < 65536 ? null : "1–65535"));
                if (File.Exists(InstallerPaths.ComposeFile))
                {
                    DockerPanelService.ApplyPanelPort(c.PanelPort, m => AnsiConsole.MarkupLine($"[grey]{Markup.Escape(m)}[/]"));
                    AnsiConsole.MarkupLine("[yellow]Restart the panel and re-apply the web server config for the new port to take effect.[/]");
                }
                break;
            case "IMAGE_REGISTRY":
                var reg = Ask.Select("Image registry", new List<Choice<string>>
                {
                    new("ghcr", "GitHub Container Registry", "ghcr.io"),
                    new("docker", "Docker Hub", "docker.io"),
                    new("quay", "Quay", "quay.io"),
                    new("custom", "Custom registry"),
                }, c.Get("IMAGE_REGISTRY", "ghcr"));
                c.Set("IMAGE_REGISTRY", reg);
                if (reg == "custom") c.Set("CUSTOM_REGISTRY_URL", Ask.Text("Registry host", c.Get("CUSTOM_REGISTRY_URL", "ghcr.io")));
                break;
            case "DEV_BRANCH":
                c.Set("PREFER_DEV", Ask.Confirm("Prefer development builds?", c.GetBool("PREFER_DEV")) ? "yes" : "no");
                if (c.GetBool("PREFER_DEV")) c.Set("DEV_BRANCH", Ask.Text("Branch", c.Get("DEV_BRANCH", "develop")));
                break;
            default:
                c.Set(key, Ask.Confirm($"{key.Replace('_', ' ').ToLowerInvariant()}?", c.GetBool(key)) ? "yes" : "no");
                break;
        }
        c.Save();
        AnsiConsole.MarkupLine($"[green]✓[/] Saved to {InstallerPaths.ConfigFile}");
        return Task.CompletedTask;
    }
}
