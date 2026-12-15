using FeatherCli.Installer.Core;
using FeatherCli.Installer.Flows;
using FeatherCli.Installer.Platform;
using FeatherCli.Installer.Services;
using FeatherCli.Installer.Ui;
using Spectre.Console;

namespace FeatherCli.Installer;

public enum InstallTarget { Menu, Panel, Wings, Certificates, Doctor, Update, Quilld, Tail, Backup, Support, Proxy, Nest, Setup, DatabaseHost }

/// <summary>Entry point for `feathercli install`: banner, system scan, OS gate, then the chosen flow.</summary>
public static class InstallerApp
{
    private enum MainAction { Panel, Wings, Certificates, WebServer, Doctor, Bash, Exit }

    public static async Task<int> RunAsync(InstallTarget target, InstallerOptions options)
    {
        if (InstallerPaths.Desktop) return await DesktopAsync(target, options);
        if (!OperatingSystem.IsLinux())
        {
            AnsiConsole.MarkupLine("[red]✗ The installer runs on Linux servers, macOS and Windows (Docker Desktop).[/]");
            return 1;
        }
        if (!IsRoot())
        {
            AnsiConsole.MarkupLine("[red]✗ The installer must run as root.[/] Try: [bold]sudo feathercli install[/]");
            return 1;
        }

        try
        {
            if (!options.Unattended)
            {
                await Banner.ShowAsync(!options.NoAnimation && InstallerOptions.Env("FEATHERCLI_NO_ANIMATION") == null);
                AnsiConsole.MarkupLine("[yellow]Experimental:[/] [grey]install.bash remains the supported installer; it is one key away (x) in the control center.[/]");
                AnsiConsole.WriteLine();
            }

            // Timer jobs: no scan card, no OS gate (the server already runs the panel).
            if (target == InstallTarget.Backup) return await BackupAsync(options);
            if (target == InstallTarget.Support) return await SupportAsync();

            var sys = await SystemFlow.ScanAsync();
            var config = InstallerConfig.Load();
            Theme.Apply(InstallerOptions.Env("FEATHERCLI_THEME") ?? config.Get("TUI_THEME"));
            InstallLog.Info($"feathercli install: {sys.OsPrettyName} {sys.Machine} virt={sys.Virtualization}");

            if (target == InstallTarget.Doctor)
            {
                await SystemFlow.DoctorAsync(sys, config);
                return 0;
            }

            // Timer-driven updates run on servers that are already installed; everything else asks once.
            if (!(target == InstallTarget.Update && options.Unattended) && !TermsService.Ensure(config, options.Unattended)) return 1;

            if (target == InstallTarget.Update) return await UpdateAsync(sys, options, config);
            if (target == InstallTarget.Setup)
            {
                if (!DockerPanelService.IsInstalled)
                {
                    AnsiConsole.MarkupLine("[red]FeatherPanel isn't installed here.[/] Install it first: feathercli install panel");
                    return 1;
                }
                return await OobeFlow.RunAsync(config, null) != null ? 0 : 1;
            }
            if (target == InstallTarget.DatabaseHost)
            {
                if (!Theme.Interactive)
                {
                    AnsiConsole.MarkupLine("[red]No terminal.[/] The database host setup asks questions; run it in a terminal.");
                    return 1;
                }
                await Tui.Ops.DatabaseHostAsync();
                return 0;
            }

            AnsiConsole.Write(SystemFlow.Card(sys, config));
            if (!SystemFlow.PassesOsGate(sys, options)) return 1;

            switch (target)
            {
                case InstallTarget.Panel:
                    // FP_PANEL_MODE=source mirrors install.bash: build from the git checkout instead of Docker.
                    if (InstallerOptions.Env("FP_PANEL_MODE")?.ToLowerInvariant() == "source")
                        return await Tui.Ops.SourceInstallAsync(new Tui.AppState(sys, options, config)) ? 0 : 1;
                    return await PanelFlow.InstallAsync(sys, options, config, null) ? 0 : 1;
                case InstallTarget.Wings:
                    return await WingsFlow.InstallAsync(sys, options, configure: !options.Only) ? 0 : 1;
                case InstallTarget.Quilld:
                    return await Tui.Ops.DaemonInstallAsync(Daemon.Quilld, configure: !options.Only) ? 0 : 1;
                case InstallTarget.Tail:
                    return await Tui.Ops.DaemonInstallAsync(Daemon.Tail, configure: !options.Only) ? 0 : 1;
                case InstallTarget.Proxy:
                    return await Tui.Ops.DaemonInstallAsync(Daemon.Proxy, configure: !options.Only) ? 0 : 1;
                case InstallTarget.Nest:
                    return await Tui.Ops.DaemonInstallAsync(Daemon.Nest, configure: !options.Only) ? 0 : 1;
                case InstallTarget.Certificates:
                    await CertificateFlow.MenuAsync();
                    return 0;
            }

            if (!Theme.Interactive)
            {
                AnsiConsole.MarkupLine("[red]No terminal for the menu.[/] Use a subcommand: feathercli install panel | wings | doctor");
                return 1;
            }
            if (options.Classic)
                await MainMenuAsync(sys, options, config);
            else
                await new Tui.TuiApp(new Tui.AppState(sys, options, config)).RunAsync();
            AnsiConsole.MarkupLine("[grey]Bye. Logs: /var/www/featherpanel/install.log[/]");
            return 0;
        }
        catch (PromptCancelledException)
        {
            AnsiConsole.MarkupLine("[grey]Cancelled.[/]");
            return 130;
        }
        catch (InstallerException ex)
        {
            AnsiConsole.MarkupLine($"[red]✗ {Markup.Escape(ex.Message)}[/]");
            if (ex.Hint != null) AnsiConsole.MarkupLine($"[yellow]{Markup.Escape(ex.Hint)}[/]");
            return 1;
        }
        catch (InvalidOperationException ex)
        {
            // Raised by Ask when a required answer has no terminal and no FP_* variable.
            AnsiConsole.MarkupLine($"[red]✗ {Markup.Escape(ex.Message)}[/]");
            AnsiConsole.MarkupLine("[grey]Set the matching FP_* variable (see feathercli README) or run in a terminal.[/]");
            return 1;
        }
    }

    private static async Task<int> UpdateAsync(SystemInfo sys, InstallerOptions o, InstallerConfig config)
    {
        if (SourcePanelService.Mode() == "source")
        {
            InstallLog.Info(o.Unattended ? "Automatic source update started by timer" : "Source panel update started");
            return await Tui.Ops.SourceUpdateAsync(o) ? 0 : 1;
        }
        if (!DockerPanelService.IsInstalled)
        {
            AnsiConsole.MarkupLine("[red]FeatherPanel is not installed here.[/] Install it with: feathercli install panel");
            return 1;
        }
        InstallLog.Info(o.Unattended ? "Automatic update started by timer" : "Panel update started");
        var ok = await PanelFlow.UpdateAsync(sys, o, config, o.Unattended);
        UpdateJobs.FinishFromEnvironment(ok);
        return ok ? 0 : 1;
    }

    /// <summary>macOS / Windows: panel only, on Docker Desktop. No root needed.</summary>
    private static async Task<int> DesktopAsync(InstallTarget target, InstallerOptions options)
    {
        try
        {
            if (target is InstallTarget.Backup) return await BackupAsync(options);
            if (target is InstallTarget.Support) return await SupportAsync();
            if (!options.Unattended)
            {
                await Banner.ShowAsync(!options.NoAnimation && InstallerOptions.Env("FEATHERCLI_NO_ANIMATION") == null);
                AnsiConsole.MarkupLine($"[yellow]Experimental:[/] [grey]FeatherPanel on Docker Desktop, for local use and testing. Production panels belong on a Linux server.[/]");
                AnsiConsole.WriteLine();
            }
            if (target != InstallTarget.Doctor && !(target == InstallTarget.Update && options.Unattended)
                && !TermsService.Ensure(InstallerConfig.Load(), options.Unattended)) return 1;
            return await DesktopFlow.RunAsync(target, options);
        }
        catch (PromptCancelledException)
        {
            return 130;
        }
        catch (InstallerException ex)
        {
            AnsiConsole.MarkupLine($"[red]✗ {Markup.Escape(ex.Message)}[/]");
            if (ex.Hint != null) AnsiConsole.MarkupLine($"[grey]{Markup.Escape(ex.Hint)}[/]");
            return 1;
        }
    }

    private static async Task<int> BackupAsync(InstallerOptions o)
    {
        var config = InstallerConfig.Load();
        if (!DockerPanelService.IsInstalled || SourcePanelService.Mode() == "source")
        {
            AnsiConsole.MarkupLine("[red]Backups need a Docker install of FeatherPanel.[/]");
            return 1;
        }
        string? created = null;
        var steps = new List<InstallStep>
        {
            new("Create backup", async ctx =>
            {
                created = await PanelBackupService.CreateAsync(ArchiveKind.Backup, ctx.Log, ctx.Note, ctx.Progress);
                ctx.Note(Path.GetFileName(created));
            }),
        };
        // A failed off-site copy fails the run (and the systemd unit), so a broken remote does not go unnoticed.
        if (OffsiteService.Configured(config) is { } remote)
            steps.Add(new InstallStep($"Copy off-site to {remote.Host}", ctx => OffsiteService.CopyAsync(remote, created!, ctx.Log, ctx.Note)));
        steps.Add(new InstallStep($"Keep the newest {MaintenanceService.Keep(config)}", ctx =>
        {
            var removed = MaintenanceService.Prune(config, ctx.Log);
            ctx.Note(removed.Count == 0 ? "nothing to remove" : $"removed {removed.Count}");
            return Task.CompletedTask;
        }) { Optional = true });
        var ok = await new StepRunner("Panel backup", steps) { OfferSupport = !o.Unattended }.RunAsync();
        return ok ? 0 : 1;
    }

    private static async Task<int> SupportAsync()
    {
        Banner.Section("Support");
        AnsiConsole.MarkupLine("[grey]The newest part of install.log is uploaded to pastes.mythicalsystems.org. Tokens, keys and passwords are removed first.[/]");
        if (Theme.Interactive && !Ask.Confirm("Upload now?", true)) return 0;
        try
        {
            var paste = await SupportService.UploadAsync("feathercli install support");
            AnsiConsole.MarkupLine($"[green]✓[/] Share this link with support: [bold][link={paste.Url}]{Markup.Escape(paste.Url)}[/][/]");
        }
        catch (Exception ex)
        {
            AnsiConsole.MarkupLine($"[red]✗ Upload failed: {Markup.Escape(ex.Message)}[/]");
        }
        SupportService.Hint();
        AnsiConsole.WriteLine();
        AnsiConsole.Write(SupportService.SshxNotice());
        return 0;
    }

    private static async Task MainMenuAsync(SystemInfo sys, InstallerOptions o, InstallerConfig config)
    {
        while (true)
        {
            Banner.Section("Main menu");
            var action = Ask.Select("What would you like to set up?", new List<Choice<MainAction>>
            {
                new(MainAction.Panel, "Panel", "install, update, status"),
                new(MainAction.Wings, "Wings", "game server daemon"),
                new(MainAction.Certificates, "Certificates", "Let's Encrypt, self-signed, renewals, checks"),
                new(MainAction.WebServer, "Web server", "Nginx / Apache reverse proxy"),
                new(MainAction.Doctor, "Health check", "diagnose this server"),
                new(MainAction.Bash, "Classic bash installer", "(install.bash, the supported installer)"),
                new(MainAction.Exit, "Exit"),
            });

            switch (action)
            {
                case MainAction.Exit: return;
                case MainAction.Panel: await PanelFlow.MenuAsync(sys, o, config); break;
                case MainAction.Wings: await WingsFlow.MenuAsync(sys, o); break;
                case MainAction.Certificates: await CertificateFlow.MenuAsync(); break;
                case MainAction.WebServer: await WebServerMenuAsync(config); break;
                case MainAction.Doctor: await SystemFlow.DoctorAsync(await SystemFlow.ScanAsync(), config); Ask.Pause(); break;
                case MainAction.Bash: await BashBridge.RunInteractiveAsync(null, null); break;
            }
        }
    }

    public static async Task WebServerMenuAsync(InstallerConfig config)
    {
        Banner.Section("Web server");
        var server = Ask.Select("Which web server?", new List<Choice<WebServer>>
        {
            new(WebServer.Nginx, "Nginx", "(recommended)"),
            new(WebServer.Apache, "Apache2"),
            new(WebServer.None, "Back"),
        });
        if (server == WebServer.None) return;

        var domain = Ask.Text("Panel domain", ReverseProxyService.FindConfiguredDomain(), Ask.Domain);
        var certs = CertificateService.List().Where(c => c.Names.Contains(domain) && c.DaysLeft > 0).ToList();
        var choices = new List<Choice<CertInfo?>> { new(null, "HTTP only", "(no certificate)") };
        choices.AddRange(certs.Select(c => new Choice<CertInfo?>(c, $"HTTPS with {c.Name}", $"({c.Source}, {c.DaysLeft} days left)")));
        var cert = certs.Count == 0 ? null : Ask.Select("Certificate", choices, certs[0]);
        if (certs.Count == 0)
            AnsiConsole.MarkupLine("[grey]No certificate for this domain yet; setting up HTTP. Add one under Certificates afterwards.[/]");

        var certDir = cert == null ? null : Path.GetDirectoryName(cert.FullChainPath);
        if (certDir == $"{InstallerPaths.LetsEncryptLive}/{domain}") certDir = null;

        await new StepRunner($"Configuring {server}", new[]
        {
            new InstallStep($"Write {server} site for {domain}", ctx => server == WebServer.Nginx
                ? ReverseProxyService.SetupNginxAsync(domain, cert != null, config.PanelPort, certDir, ctx.Log)
                : ReverseProxyService.SetupApacheAsync(domain, cert != null, config.PanelPort, certDir, ctx.Log)),
        }).RunAsync();
        Ask.Pause();
    }

    private static bool IsRoot()
    {
        try
        {
            var status = File.ReadLines("/proc/self/status").FirstOrDefault(l => l.StartsWith("Uid:"));
            return status?.Split('\t', StringSplitOptions.RemoveEmptyEntries).ElementAtOrDefault(1)?.Trim() == "0";
        }
        catch
        {
            return false;
        }
    }
}
