using FeatherCli.Installer.Core;
using FeatherCli.Installer.Platform;
using FeatherCli.Installer.Services;
using FeatherCli.Installer.Ui;
using Spectre.Console;

namespace FeatherCli.Installer.Flows;

public enum AccessMethod { Nginx, Apache, Direct, CloudflareTunnel }

public sealed class PanelPlan
{
    public AccessMethod Access { get; set; } = AccessMethod.Nginx;
    public string? Domain { get; set; }
    public bool Ssl { get; set; }
    public string? Email { get; set; }
    public int Port { get; set; } = InstallerPaths.DefaultPanelPort;
    public bool UpgradeSystem { get; set; }
}

public static class PanelFlow
{
    private enum Action { Install, InstallSource, Update, Status, Uninstall, More, Back }

    public static async Task MenuAsync(SystemInfo sys, InstallerOptions o, InstallerConfig config)
    {
        while (true)
        {
            Banner.Section("FeatherPanel");
            var source = SourcePanelService.Mode() == "source";
            var installed = DockerPanelService.IsInstalled || source;
            var choices = new List<Choice<Action>>();
            if (!installed)
            {
                choices.Add(new(Action.Install, "Install FeatherPanel", "(Docker)"));
                choices.Add(new(Action.InstallSource, "Install from source", "(PHP + Node on the host; advanced)"));
            }
            if (installed)
            {
                choices.Add(new(Action.Update, "Update FeatherPanel", source ? "(pull the source and rebuild)" : "(pull new images and restart)"));
                if (!source) choices.Add(new(Action.Status, "Status"));
                choices.Add(source ? new(Action.InstallSource, "Reinstall / repair", "(source)") : new(Action.Install, "Reinstall / repair"));
                choices.Add(new(Action.Uninstall, "Uninstall", source ? "(source)" : "(bash installer)"));
            }
            if (!source) choices.Add(new(Action.More, "Backups, migration, firewall…", "(bash installer)"));
            choices.Add(new(Action.Back, "Back"));

            switch (Ask.Select("Panel", choices))
            {
                case Action.Back: return;
                case Action.Install: await InstallAsync(sys, o, config, null); break;
                case Action.InstallSource: await Tui.Ops.SourceInstallAsync(new Tui.AppState(sys, o, config)); break;
                case Action.Update:
                    if (source) await Tui.Ops.SourceUpdateAsync(o);
                    else await UpdateAsync(sys, o, config);
                    break;
                case Action.Status: await StatusAsync(config); break;
                case Action.Uninstall:
                    if (source) await Tui.Ops.UninstallPanelAsync();
                    else await BashBridge.RunInteractiveAsync("panel", "uninstall");
                    break;
                case Action.More: await BashBridge.RunInteractiveAsync("panel", null); break;
            }
            Ask.Pause();
        }
    }

    /// <summary>Collects every answer first, shows the plan, then runs it without further questions.</summary>
    public static PanelPlan Plan(SystemInfo sys, InstallerOptions o, InstallerConfig config)
    {
        var plan = new PanelPlan { Port = config.PanelPort };
        Banner.Section("Plan your install");

        if (!o.SkipSystemUpdate)
        {
            var env = InstallerOptions.Env("FP_SYSTEM_UPGRADE")?.ToLowerInvariant();
            plan.UpgradeSystem = env is "yes" or "y" or "true" or "1" ||
                                 (env == null && Ask.Confirm("Run apt upgrade first? New CVEs land every week; strongly recommended", true));
        }

        if (!o.UseDev && InstallerOptions.Env("FP_DEV") == null && Theme.Interactive)
        {
            o.UseDev = Ask.Select("Release channel", new List<Choice<bool>>
            {
                new(false, "Stable", "(recommended)"),
                new(true, "Development", "(nightly images from develop; may break)"),
            });
            if (o.UseDev) o.DevBranch = Ask.Text("Branch", "develop");
        }

        plan.Access = InstallerOptions.Env("FP_ACCESS_METHOD") switch
        {
            "1" => AccessMethod.CloudflareTunnel,
            "2" => AccessMethod.Nginx,
            "3" => AccessMethod.Apache,
            "4" => AccessMethod.Direct,
            _ => Ask.Select("How will people reach the panel?", new List<Choice<AccessMethod>>
            {
                new(AccessMethod.Nginx, "Domain via Nginx", "(recommended, free HTTPS)"),
                new(AccessMethod.Apache, "Domain via Apache2"),
                new(AccessMethod.CloudflareTunnel, "Cloudflare Tunnel", "(no open ports, HTTPS by Cloudflare)"),
                new(AccessMethod.Direct, $"No domain: http://<server-ip>:{plan.Port}", "(LAN, home lab, testing; no Nginx, no HTTPS)"),
            }),
        };
        if (plan.Access == AccessMethod.CloudflareTunnel)
        {
            plan.Domain = InstallerOptions.Env("FP_HOSTNAME") ?? EnvFile.Get("CF_HOSTNAME");
            return plan;
        }

        if (plan.Access == AccessMethod.Direct)
        {
            if (Theme.Interactive && Ask.Confirm($"Use the default port {plan.Port}?", true) == false)
                plan.Port = int.Parse(Ask.Text("Port", plan.Port.ToString(), v => int.TryParse(v, out var p) && p is > 0 and < 65536 ? null : "1–65535"));
            return plan;
        }

        plan.Domain = InstallerOptions.Env("FP_DOMAIN") ?? Ask.Text("Panel domain (e.g. panel.example.com)", validate: Ask.Domain);
        var sslEnv = InstallerOptions.Env("FP_SSL")?.ToLowerInvariant();
        plan.Ssl = sslEnv != null ? sslEnv is "y" or "yes" or "true" or "1" : Ask.Confirm("Get a free Let's Encrypt certificate (HTTPS)?", true);
        if (plan.Ssl)
            plan.Email = InstallerOptions.Env("FP_EMAIL") ?? Ask.Text("Email for certificate expiry notices", $"admin@{plan.Domain}", Ask.Email);
        return plan;
    }

    private static void ShowPlan(PanelPlan plan, InstallerOptions o, SystemInfo sys)
    {
        var grid = new Grid().AddColumn(new GridColumn().PadRight(3)).AddColumn();
        grid.AddRow("[grey]release[/]", o.UseDev ? $"[yellow]dev[/] ({Markup.Escape(DockerPanelService.DevImageTag(o))})" : "stable");
        grid.AddRow("[grey]access[/]", plan.Access switch
        {
            AccessMethod.Direct => $"http://<server-ip>:{plan.Port}",
            AccessMethod.CloudflareTunnel => $"Cloudflare Tunnel → localhost:{plan.Port}{(plan.Domain != null ? $" ({Markup.Escape(plan.Domain)})" : "")}",
            _ => $"{(plan.Ssl ? "https" : "http")}://{Markup.Escape(plan.Domain ?? "")} via {plan.Access}",
        });
        grid.AddRow("[grey]certificate[/]", plan.Access == AccessMethod.CloudflareTunnel ? "managed by Cloudflare"
            : plan.Ssl ? $"Let's Encrypt, notices to {Markup.Escape(plan.Email ?? "")}" : "none");
        grid.AddRow("[grey]system update[/]", plan.UpgradeSystem ? "apt upgrade" : "[yellow]skipped[/]");
        grid.AddRow("[grey]files[/]", InstallerPaths.PanelRoot);
        if (sys.IsLegacyArm) grid.AddRow("[grey]emulation[/]", "[yellow]QEMU (no native images for this CPU)[/]");
        AnsiConsole.Write(new Panel(grid)
            .Header($" {Theme.GradientText("◆ Your install plan", 0.1, bold: true)} ")
            .Border(BoxBorder.Rounded).BorderColor(Theme.Accent).Padding(2, 1));
    }

    public static async Task<bool> InstallAsync(SystemInfo sys, InstallerOptions o, InstallerConfig config, PanelPlan? plan)
    {
        if (!SystemFlow.VirtualizationOk(sys, o, "FeatherPanel")) return false;
        if (DockerPanelService.IsInstalled && !o.SkipInstallCheck && plan == null)
        {
            AnsiConsole.Write(new Panel(new Markup(
                    "FeatherPanel already looks installed here:\n" +
                    (File.Exists(InstallerPaths.InstalledMarker) ? "  [green]✓[/] installation marker\n" : "") +
                    (File.Exists(InstallerPaths.ComposeFile) ? "  [green]✓[/] docker-compose.yml\n" : "") +
                    "[grey](--skip-install-check to skip this question)[/]"))
                .Header("[yellow] already installed [/]").BorderColor(Theme.Warn).Border(BoxBorder.Rounded));
            if (!Theme.Interactive || o.Unattended)
            {
                AnsiConsole.MarkupLine("Nothing changed. Update with: [bold]feathercli install update[/]");
                return false;
            }
            var choice = Ask.Select("What would you like to do?", new List<Choice<int>>
            {
                new(1, "Update the existing installation", "(recommended, keeps all data)"),
                new(4, "Repair", "(run the install again over it, keeps all data)"),
                new(2, "Reinstall from scratch", "(deletes containers [bold]and their data[/])"),
                new(3, "Exit"),
            });
            if (choice == 3) return false;
            if (choice == 1) return await UpdateAsync(sys, o, config);
            if (choice == 2)
            {
                if (!Ask.TypeToConfirm("Reinstalling removes the database and uploads. Continue?", "yes")) return false;
                await Shell.RunAsync("docker", new[] { "compose", "-f", InstallerPaths.ComposeFile, "down", "-v" }, workingDirectory: InstallerPaths.PanelRoot);
                if (File.Exists(InstallerPaths.InstalledMarker)) File.Delete(InstallerPaths.InstalledMarker);
            }
        }
        if (sys.Docker.Installed && !DockerPanelService.IsInstalled)
            AnsiConsole.MarkupLine("[yellow]⚠ Docker is already installed. Installs on hosts with existing Docker setups are not supported; a clean VM is recommended.[/]");

        plan ??= Plan(sys, o, config);
        ShowPlan(plan, o, sys);
        if (!o.Yes && !Ask.Confirm("Start the installation?", true)) return false;

        config.PanelPort = plan.Port;
        Directory.CreateDirectory(InstallerPaths.PanelRoot);
        config.Save();

        var reverseProxy = plan.Access is AccessMethod.Nginx or AccessMethod.Apache;
        var webServer = plan.Access == AccessMethod.Apache ? WebServer.Apache : WebServer.Nginx;
        var sslIssued = false;

        var steps = new List<InstallStep>
        {
            SystemPrepStep(plan.UpgradeSystem, o.SystemCleanup),
            new("Install base packages", ctx => Apt.EnsureAsync(new[] { "curl", "unzip", "jq", "socat", "ca-certificates", "gnupg" }, ctx.Log)),
            new("Install Docker engine", ctx => DockerPanelService.InstallDockerEngineAsync(ctx.Log)),
        };
        if (sys.IsLegacyArm)
            steps.Add(new InstallStep("Register QEMU emulation", ctx => DockerPanelService.SetupQemuAsync(ctx.Log)));
        steps.AddRange(new[]
        {
            new InstallStep("Prepare /var/www/featherpanel", ctx =>
            {
                Directory.CreateDirectory(InstallerPaths.BackupDir);
                DockerPanelService.EnsureUpdaterToken(ctx.Log);
                return Task.CompletedTask;
            }),
            new InstallStep("Install host updater service", ctx => HostIntegrationService.InstallUpdaterAsync(ctx.Log)) { Optional = true },
            new InstallStep("Fetch docker-compose.yml", async ctx =>
            {
                await DockerPanelService.DownloadComposeAsync(o, ctx.Log);
                DockerPanelService.ApplyPanelPort(plan.Port, ctx.Log);
                if (o.UseDev) await DockerPanelService.ApplyDevImagesAsync(o, config.RegistryBase, ctx.Log);
            }),
            new InstallStep("Stop old containers", ctx => DockerPanelService.StopExistingAsync(ctx.Log)),
            new InstallStep("Pull images", ctx => DockerPanelService.PullAsync(ctx.Log, ctx.Note)),
            new InstallStep("Start the stack", ctx => DockerPanelService.UpAsync(ctx.Log)),
            new InstallStep("Wait for containers", async ctx =>
            {
                var (running, total) = await DockerPanelService.WaitHealthyAsync(ctx.Note, TimeSpan.FromMinutes(3));
                if (running < total) ctx.Warn($"only {running}/{total} containers are running");
            }),
        });

        if (reverseProxy && plan.Ssl)
        {
            steps.Add(new InstallStep("Install certbot", ctx => CertificateService.EnsureCertbotAsync(webServer, ctx.Log)) { Optional = true });
            steps.Add(new InstallStep($"Certificate for {plan.Domain}", async ctx =>
            {
                await CertificateService.IssueHttpAsync(plan.Domain!, plan.Email!, ctx.Log);
                sslIssued = true;
            }) { Optional = true });
            steps.Add(new InstallStep("Automatic renewal", async ctx =>
            {
                if (!sslIssued) StepContext.Skip("no certificate");
                ctx.Note(await CertificateService.EnsureAutoRenewAsync(ctx.Log));
            }) { Optional = true });
        }
        if (reverseProxy)
        {
            steps.Add(new InstallStep($"Configure {(webServer == WebServer.Nginx ? "Nginx" : "Apache")}", ctx =>
                webServer == WebServer.Nginx
                    ? ReverseProxyService.SetupNginxAsync(plan.Domain!, sslIssued, plan.Port, null, ctx.Log)
                    : ReverseProxyService.SetupApacheAsync(plan.Domain!, sslIssued, plan.Port, null, ctx.Log)));
        }
        steps.Add(new InstallStep("Finish", async ctx =>
        {
            DockerPanelService.MarkInstalled();
            try
            {
                HostIntegrationService.InstallPanelCommand(ctx.Log);
            }
            catch (Exception ex)
            {
                ctx.Warn($"'featherpanel' shell command not installed: {ex.Message}");
            }
        }));

        Banner.Section("Installing");
        var runner = new StepRunner("Installing FeatherPanel", steps);
        if (!await runner.RunAsync()) return false;

        if (plan.Access == AccessMethod.CloudflareTunnel)
        {
            Banner.Section("Cloudflare Tunnel");
            if (!await Tui.Ops.TunnelSetupAsync(new Tui.AppState(sys, o, config)))
                AnsiConsole.MarkupLine("[yellow]The panel is running, but the tunnel isn't. Retry under Access → Set up Cloudflare Tunnel.[/]");
            plan.Domain = EnvFile.Get("CF_HOSTNAME") ?? plan.Domain;
            plan.Ssl = true;
        }

        var url = await PanelUrlAsync(plan, sslIssued);
        OobeAnswers? setup = null;
        try
        {
            setup = await OobeFlow.OfferAsync(config, url);
        }
        catch (PromptCancelledException)
        {
            AnsiConsole.MarkupLine("[grey]Setup skipped. Run it any time with:[/] feathercli install setup");
        }
        await ShowDoneAsync(plan, sslIssued, url, setup);
        return true;
    }

    /// <summary>Where people open the panel: the domain (https when a certificate exists) or the public IP and port.</summary>
    private static async Task<string> PanelUrlAsync(PanelPlan plan, bool ssl)
    {
        if (plan.Access == AccessMethod.Direct || (plan.Access == AccessMethod.CloudflareTunnel && plan.Domain == null))
        {
            var (v4, _) = await SystemInfo.DetectPublicIpsAsync();
            return $"http://{v4 ?? "<server-ip>"}:{plan.Port}";
        }
        return $"{(ssl || plan.Access == AccessMethod.CloudflareTunnel ? "https" : "http")}://{plan.Domain}";
    }

    private static InstallStep SystemPrepStep(bool upgrade, bool cleanup) => new("Update package lists" + (upgrade ? " and upgrade" : ""), async ctx =>
    {
        await Apt.UpdateAsync(ctx.Log);
        if (upgrade)
        {
            ctx.Note("apt upgrade (can take a while)");
            await Apt.UpgradeAsync(ctx.Log);
        }
        else
        {
            ctx.Warn("System packages were not upgraded. Run 'apt update && apt upgrade -y' soon.");
        }
        await Apt.EnsureAsync(new[] { "curl", "ca-certificates", "apt-transport-https", "gnupg" }, ctx.Log);
        if (cleanup)
        {
            ctx.Note("apt autoremove (--system-cleanup)");
            await Shell.RunAsync("apt-get", new[] { "autoremove", "-y" }, ctx.Log, Shell.AptEnv);
        }
    });

    private static async Task ShowDoneAsync(PanelPlan plan, bool ssl, string url, OobeAnswers? setup)
    {
        var responds = await DockerPanelService.PanelRespondsAsync(plan.Port);
        var body = new Rows(
            new Markup($"[bold]{Theme.GradientText("FeatherPanel is installed", 0.1, bold: true)}[/]"),
            new Text(""),
            new Markup(setup != null
                ? $"Open [link={url}][bold underline]{Markup.Escape(url)}[/][/] and sign in as [bold]{Markup.Escape(setup.Username)}[/]."
                : $"Open [link={url}][bold underline]{Markup.Escape(url)}[/][/] and create the first account; it becomes the admin. [grey](or: feathercli install setup)[/]"),
            new Markup(responds ? "[green]✓ The panel answers on the local port.[/]" : "[yellow]The panel isn't answering yet; first boot can take a minute.[/]"),
            new Text(""),
            new Markup("[grey]Manage later with:[/] feathercli install   [grey]·[/]   featherpanel <command>"),
            new Markup($"[grey]Logs:[/] docker compose -f {InstallerPaths.ComposeFile} logs -f"),
            new Markup("[grey]Docs:[/] https://docs.mythical.systems   [grey]Discord:[/] https://discord.mythical.systems"));
        if (plan.Access is AccessMethod.Nginx or AccessMethod.Apache && plan.Ssl && !ssl)
            body = new Rows(body, new Text(""), new Markup("[yellow]⚠ HTTPS could not be set up. Fix DNS / port 80, then use Certificates → Let's Encrypt.[/]"));

        AnsiConsole.WriteLine();
        AnsiConsole.Write(new Panel(body).Border(BoxBorder.Double).BorderStyle(new Style(Theme.Good)).Padding(2, 1).Expand());
    }

    internal static InstallerOptions SelectUpdateImages(InstallerOptions o, bool unattended)
    {
        if (o.ForceStable) return new InstallerOptions();
        var currentDev = DockerPanelService.ComposeUsesDev();
        var branch = o.DevBranch ?? DockerPanelService.ComposeDevBranch() ?? "develop";
        var useDev = o.UseDev || currentDev;
        if (!o.UseDev && !unattended && !o.Unattended && Theme.Interactive)
        {
            useDev = Ask.Select("Update to", new List<Choice<bool>>
            {
                new(false, "Stable release"),
                new(true, "Latest development build", $"({branch})"),
            }, currentDev);
        }
        return new InstallerOptions { UseDev = useDev, DevBranch = branch, DevSha = o.DevSha };
    }

    /// <summary>
    /// Native port of install.bash's panel update: refresh compose, keep the release channel, pull,
    /// recreate, verify. If the new containers don't come up, the previous images are started again.
    /// </summary>
    public static async Task<bool> UpdateAsync(SystemInfo sys, InstallerOptions o, InstallerConfig config, bool unattended = false)
    {
        var images = SelectUpdateImages(o, unattended);
        // Stable updates show what they bring first; dev builds have no changelog entry to compare against.
        if (!images.UseDev) await ChangelogFlow.ReviewBeforeUpdateAsync(config, interactive: !unattended && Theme.Interactive);

        var backupDefault = config.Get("BACKUP_BEFORE_UPDATE", "yes") == "yes";
        bool backup;
        if (o.Backup is { } forced) backup = forced;
        else if (unattended || !Theme.Interactive) backup = backupDefault;
        else
        {
            AnsiConsole.MarkupLine("[yellow]Plugins, themes and code changes inside the containers may be lost on update.[/]");
            backup = Ask.Confirm("Create a backup first?", backupDefault);
        }

        var snapshot = new Dictionary<string, string>();
        var rolledBack = false;
        var steps = new List<InstallStep>();
        if (backup)
            steps.Add(new InstallStep("Back up the panel", async ctx =>
                ctx.Note(Path.GetFileName(await PanelBackupService.CreateAsync(ArchiveKind.Backup, ctx.Log, ctx.Note, ctx.Progress)))));
        steps.AddRange(new InstallStep[]
        {
            new("Remember running images", async ctx =>
            {
                snapshot = await DockerPanelService.SnapshotImagesAsync();
                ctx.Note($"{snapshot.Count} services");
            }) { Optional = true },
            new("Refresh docker-compose.yml", async ctx =>
            {
                await DockerPanelService.RefreshComposeAsync(images, ctx.Log, ctx.Warn);
                if (images.UseDev) await DockerPanelService.ApplyDevImagesAsync(images, config.RegistryBase, ctx.Log);
                DockerPanelService.ApplyPanelPort(config.PanelPort, ctx.Log);
                ctx.Note(images.UseDev ? DockerPanelService.DevImageTag(images) : "stable");
            }),
            new("Host updater service", async ctx =>
            {
                DockerPanelService.EnsureUpdaterToken(ctx.Log);
                await HostIntegrationService.InstallUpdaterAsync(ctx.Log);
            }) { Optional = true },
            new("Pull images", ctx => DockerPanelService.PullUpdateImagesAsync(ctx.Log, ctx.Note)),
        });
        if (sys.IsLegacyArm)
            steps.Add(new InstallStep("Register QEMU emulation", ctx => DockerPanelService.SetupQemuAsync(ctx.Log)));
        steps.Add(new InstallStep("Recreate containers", async ctx =>
        {
            try
            {
                await DockerPanelService.StopExistingAsync(ctx.Log);
                await DockerPanelService.UpAsync(ctx.Log);
                var (running, total) = await DockerPanelService.WaitHealthyAsync(ctx.Note, TimeSpan.FromMinutes(3));
                if (running < total) throw new InstallerException($"Only {running}/{total} containers are running after the update.");
            }
            catch (Exception ex) when (snapshot.Count > 0)
            {
                ctx.Warn($"Update failed ({ex.Message}); starting the previous version again.");
                await DockerPanelService.RollbackAsync(snapshot, ctx.Log);
                rolledBack = true;
                throw new InstallerException($"Update failed and was rolled back: {ex.Message}",
                    $"The panel runs the previous images (pinned in {DockerPanelService.RollbackFile}). The next update removes the pin.");
            }
        }));
        steps.Add(new InstallStep("Global 'featherpanel' command", ctx =>
        {
            HostIntegrationService.InstallPanelCommand(ctx.Log);
            return Task.CompletedTask;
        }) { Optional = true });
        steps.Add(new InstallStep("Nginx proxy buffers", ctx => ReverseProxyService.EnsureNginxProxyBuffersAsync(ctx.Log)) { Optional = true });
        steps.Add(new InstallStep("Clean up", async ctx =>
        {
            DockerPanelService.MarkInstalled();
            DockerPanelService.ClearRollbackState();
            await Shell.RunAsync("docker", new[] { "image", "prune", "-f" }, ctx.Log);
        }) { Optional = true });

        var ok = await new StepRunner("Updating FeatherPanel", steps).RunAsync();
        if (ok) InstallLog.Info("FeatherPanel updated successfully.");
        else if (rolledBack) InstallLog.Warn("FeatherPanel update failed; previous images restored.");
        return ok;
    }

    public static async Task StatusAsync(InstallerConfig config)
    {
        var r = await Shell.RunAsync("docker", new[] { "compose", "-f", InstallerPaths.ComposeFile, "ps", "-a", "--format", "{{.Service}}\t{{.State}}\t{{.Status}}\t{{.Image}}" },
            workingDirectory: InstallerPaths.PanelRoot);
        var table = new Table().Border(TableBorder.Rounded).BorderColor(Theme.Muted)
            .AddColumn("service").AddColumn("state").AddColumn("status").AddColumn("image");
        foreach (var row in r.Output.Split('\n', StringSplitOptions.RemoveEmptyEntries).Select(l => l.Split('\t')).Where(p => p.Length == 4))
        {
            var color = row[1] == "running" ? "green" : row[1] is "exited" or "dead" ? "red" : "yellow";
            table.AddRow(Markup.Escape(row[0]), $"[{color}]{Markup.Escape(row[1])}[/]", $"[grey]{Markup.Escape(row[2])}[/]", $"[grey]{Markup.Escape(row[3])}[/]");
        }
        AnsiConsole.Write(table);
        var ok = await DockerPanelService.PanelRespondsAsync(config.PanelPort);
        AnsiConsole.MarkupLine(ok ? $"[green]✓[/] Panel answers on 127.0.0.1:{config.PanelPort}" : $"[red]✗[/] Nothing answers on 127.0.0.1:{config.PanelPort}");
    }
}
