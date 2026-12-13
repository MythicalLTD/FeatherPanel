using System.Diagnostics;
using System.Net.NetworkInformation;
using System.Runtime.InteropServices;
using FeatherCli.Installer.Core;
using FeatherCli.Installer.Services;
using FeatherCli.Installer.Tui;
using FeatherCli.Installer.Ui;
using Spectre.Console;

namespace FeatherCli.Installer.Flows;

/// <summary>
/// macOS and Windows: the panel's Docker Compose stack on Docker Desktop, in ~/FeatherPanel.
/// Same compose file, volumes and backup format as a Linux server, so a migration package moves either way.
/// No Wings, web server, certificates or systemd here: those are Linux server features.
/// </summary>
public static class DesktopFlow
{
    private static string OsName => OperatingSystem.IsMacOS() ? "macOS" : "Windows";
    private static string Url(InstallerConfig c) => $"http://localhost:{c.PanelPort}";

    private enum Action { Open, Install, Start, Stop, Restart, Update, Backup, Restore, Logs, Doctor, Uninstall, Exit }

    public static async Task<int> RunAsync(InstallTarget target, InstallerOptions o)
    {
        EnsureDockerOnPath();
        var config = InstallerConfig.Load();
        switch (target)
        {
            case InstallTarget.Panel: return await InstallAsync(o, config) ? 0 : 1;
            case InstallTarget.Update: return await UpdateAsync(o, config) ? 0 : 1;
            case InstallTarget.Doctor:
                await DoctorAsync(config);
                return 0;
            case InstallTarget.Menu:
                if (!Theme.Interactive)
                {
                    AnsiConsole.MarkupLine("[red]No terminal for the menu.[/] Use: feathercli install panel | update | backup | doctor");
                    return 1;
                }
                await MenuAsync(o, config);
                return 0;
            default:
                AnsiConsole.MarkupLine($"[yellow]'{target.ToString().ToLowerInvariant()}' needs a Linux server.[/] On {OsName} FeatherCLI runs the panel through Docker Desktop.");
                AnsiConsole.MarkupLine("[grey]Here: feathercli install panel | update | backup | doctor[/]");
                return 1;
        }
    }

    // ---- menu ---------------------------------------------------------------------------------

    private static async Task MenuAsync(InstallerOptions o, InstallerConfig config)
    {
        while (true)
        {
            var installed = DockerPanelService.IsInstalled;
            var (running, total) = installed ? await ContainersAsync() : (0, 0);
            AnsiConsole.Write(StatusPanel(config, installed, running, total));

            var choices = new List<Choice<Action>>();
            if (!installed)
            {
                choices.Add(new(Action.Install, "Install FeatherPanel", $"(Docker Desktop, {InstallerPaths.PanelRoot})"));
                choices.Add(new(Action.Restore, "Import a backup or migration package"));
            }
            else
            {
                if (running > 0) choices.Add(new(Action.Open, "Open the panel", $"({Url(config)})"));
                choices.Add(running == 0 ? new(Action.Start, "Start") : new(Action.Stop, "Stop", "(containers keep their data)"));
                if (running > 0) choices.Add(new(Action.Restart, "Restart"));
                choices.Add(new(Action.Update, "Update", "(backup, pull, recreate; rolls back on failure)"));
                choices.Add(new(Action.Backup, "Back up"));
                choices.Add(new(Action.Restore, "Restore a backup / import a package"));
                choices.Add(new(Action.Logs, "Show recent logs"));
                choices.Add(new(Action.Uninstall, "Uninstall", "(removes containers and data; keeps backups)"));
            }
            choices.Add(new(Action.Doctor, "Health check"));
            choices.Add(new(Action.Exit, "Exit"));

            Action action;
            try
            {
                action = Ask.Select("What do you want to do?", choices);
            }
            catch (PromptCancelledException)
            {
                return; // Esc on the menu itself quits
            }
            if (action == Action.Exit) return;
            try
            {
                await RunActionAsync(action, o, config);
            }
            catch (PromptCancelledException)
            {
                AnsiConsole.MarkupLine("[grey]Cancelled.[/]");
            }
            AnsiConsole.WriteLine();
        }
    }

    private static async Task RunActionAsync(Action action, InstallerOptions o, InstallerConfig config)
    {
        switch (action)
        {
            case Action.Install: await InstallAsync(o, config); break;
            case Action.Update: await UpdateAsync(o, config); break;
            case Action.Open: OpenUrl(Url(config)); break;
            case Action.Doctor: await DoctorAsync(config); break;
            case Action.Start:
            case Action.Stop:
            case Action.Restart:
                var verb = action.ToString().ToLowerInvariant();
                await new StepRunner($"{action} FeatherPanel", new[]
                {
                    new InstallStep($"docker compose {(verb == "start" ? "up -d" : verb)}", ctx => DockerPanelService.ComposeActionAsync(verb, ctx.Log)),
                }) { OfferSupport = false }.RunAsync();
                break;
            case Action.Backup:
                await new StepRunner("Panel backup", new[]
                {
                    new InstallStep("Create backup", async ctx =>
                    {
                        var path = await PanelBackupService.CreateAsync(ArchiveKind.Backup, ctx.Log, ctx.Note, ctx.Progress);
                        ctx.Info($"Saved {path}");
                    }),
                }).RunAsync();
                break;
            case Action.Restore: await RestoreAsync(); break;
            case Action.Logs:
                var r = await Shell.RunAsync("docker", new[] { "compose", "-f", InstallerPaths.ComposeFile, "logs", "--tail", "60", "--no-color" },
                    workingDirectory: InstallerPaths.PanelRoot);
                AnsiConsole.Write(new Panel(new Text(SupportService.Redact(r.Output.TrimEnd()))).Header(" docker compose logs ").BorderColor(Theme.Muted).Border(BoxBorder.Rounded));
                Ask.Pause();
                break;
            case Action.Uninstall: await UninstallAsync(); break;
        }
    }

    private static Panel StatusPanel(InstallerConfig config, bool installed, int running, int total)
    {
        var state = !installed ? "[grey]not installed[/]"
            : running == 0 ? "[yellow]stopped[/]"
            : running < total ? $"[yellow]{running}/{total} containers running[/]"
            : $"[green]running[/] [grey]({running} containers)[/]";
        return new Panel(Draw.KeyValues(
                ("panel", state),
                ("address", installed ? $"[link={Url(config)}]{Url(config)}[/]" : "—"),
                ("folder", Markup.Escape(InstallerPaths.PanelRoot)),
                ("host", $"{OsName} {RuntimeInformation.OSArchitecture.ToString().ToLowerInvariant()} · Docker Desktop")))
            .Header(" FeatherPanel ").BorderColor(Theme.Accent).Padding(1, 0).Border(BoxBorder.Rounded);
    }

    // ---- install ------------------------------------------------------------------------------

    public static async Task<bool> InstallAsync(InstallerOptions o, InstallerConfig config)
    {
        if (DockerPanelService.IsInstalled && !o.SkipInstallCheck)
        {
            AnsiConsole.MarkupLine($"[yellow]FeatherPanel is already installed in {Markup.Escape(InstallerPaths.PanelRoot)}.[/] Use Update, or Uninstall first.");
            return false;
        }
        if (!await EnsureDockerAsync(o)) return false;

        var port = config.PanelPort;
        if (!o.Yes && Theme.Interactive)
        {
            port = int.Parse(Ask.Text("Panel port on this computer", FreePort(port).ToString(), v =>
                !int.TryParse(v, out var p) || p is < 1 or > 65535 ? "1–65535"
                : PortInUse(p) ? $"Port {p} is already in use" : null));
            if (!Ask.Confirm($"Install FeatherPanel into {InstallerPaths.PanelRoot} and serve it on http://localhost:{port}?", true)) return false;
        }
        else if (PortInUse(port))
        {
            port = FreePort(port);
        }
        config.PanelPort = port;

        var ok = await new StepRunner("Installing FeatherPanel", new[]
        {
            new InstallStep($"Prepare {InstallerPaths.PanelRoot}", _ =>
            {
                Directory.CreateDirectory(InstallerPaths.BackupDir);
                DockerPanelService.EnsureUpdaterToken(_ => { });
                config.Save();
                return Task.CompletedTask;
            }),
            new InstallStep("Fetch docker-compose.yml", async ctx =>
            {
                await DockerPanelService.DownloadComposeAsync(o, ctx.Log);
                DockerPanelService.ApplyPanelPort(port, ctx.Log);
                if (o.UseDev) await DockerPanelService.ApplyDevImagesAsync(o, config.RegistryBase, ctx.Log);
            }),
            new InstallStep("Pull images", ctx => DockerPanelService.PullAsync(ctx.Log, ctx.Note)),
            new InstallStep("Start the stack", ctx => DockerPanelService.UpAsync(ctx.Log)),
            new InstallStep("Wait for containers", async ctx =>
            {
                var (running, total) = await DockerPanelService.WaitHealthyAsync(ctx.Note, TimeSpan.FromMinutes(5));
                if (running < total) ctx.Warn($"only {running}/{total} containers are running");
            }),
            new InstallStep("Finish", _ =>
            {
                DockerPanelService.MarkInstalled();
                return Task.CompletedTask;
            }),
        }).RunAsync();
        if (!ok) return false;

        var url = Url(config);
        AnsiConsole.Write(new Panel(new Markup(
                $"[bold]{url}[/]\n\n" +
                "[grey]Create your admin account on the first visit. The panel starts with Docker Desktop;\n" +
                $"manage it with [bold]feathercli install[/] (start, stop, update, backups).[/]"))
            .Header("[green] FeatherPanel is running [/]").BorderColor(Theme.Good).Padding(2, 1).Border(BoxBorder.Rounded));
        if (Theme.Interactive && !o.Yes && Ask.Confirm("Open it in your browser now?", true)) OpenUrl(url);
        return true;
    }

    // ---- update -------------------------------------------------------------------------------

    public static async Task<bool> UpdateAsync(InstallerOptions o, InstallerConfig config)
    {
        if (!DockerPanelService.IsInstalled)
        {
            AnsiConsole.MarkupLine("[red]FeatherPanel is not installed here yet.[/]");
            return false;
        }
        if (!await EnsureDockerAsync(o)) return false;

        // Keep a dev install on dev (and its branch) unless --stable asks otherwise.
        if (!o.UseDev && !o.ForceStable && DockerPanelService.ComposeUsesDev())
        {
            o.UseDev = true;
            o.DevBranch ??= DockerPanelService.ComposeDevBranch() ?? "develop";
        }
        var backup = o.Backup ?? (o.Unattended || !Theme.Interactive ? config.GetBool("BACKUP_BEFORE_UPDATE") : Ask.Confirm("Back up before updating?", true));

        Dictionary<string, string>? snapshot = null;
        var steps = new List<InstallStep>();
        if (backup)
            steps.Add(new InstallStep("Back up", async ctx => ctx.Note(Path.GetFileName(await PanelBackupService.CreateAsync(ArchiveKind.Backup, ctx.Log, ctx.Note, ctx.Progress)))));
        steps.Add(new InstallStep("Remember running images", async _ => snapshot = await DockerPanelService.SnapshotImagesAsync()) { Optional = true });
        steps.Add(new InstallStep("Refresh docker-compose.yml", async ctx =>
        {
            await DockerPanelService.RefreshComposeAsync(o, ctx.Log, ctx.Warn);
            DockerPanelService.ApplyPanelPort(config.PanelPort, ctx.Log);
            if (o.UseDev) await DockerPanelService.ApplyDevImagesAsync(o, config.RegistryBase, ctx.Log);
            ctx.Note(o.UseDev ? $"dev · {o.DevBranch ?? "develop"}" : "stable");
        }));
        steps.Add(new InstallStep("Pull images", ctx => DockerPanelService.PullAsync(ctx.Log, ctx.Note)));
        steps.Add(new InstallStep("Recreate containers", async ctx =>
        {
            try
            {
                await DockerPanelService.UpAsync(ctx.Log);
                await DockerPanelService.WaitHealthyAsync(ctx.Note, TimeSpan.FromMinutes(5));
            }
            catch when (snapshot is { Count: > 0 })
            {
                ctx.Warn("New containers did not start; going back to the previous images");
                await DockerPanelService.RollbackAsync(snapshot, ctx.Log);
                throw;
            }
        }));
        steps.Add(new InstallStep("Clean up", async ctx =>
        {
            DockerPanelService.MarkInstalled();
            DockerPanelService.ClearRollbackState();
            await Shell.RunAsync("docker", new[] { "image", "prune", "-f" }, ctx.Log);
        }) { Optional = true });

        return await new StepRunner("Updating FeatherPanel", steps) { OfferSupport = !o.Unattended }.RunAsync();
    }

    // ---- restore / uninstall ------------------------------------------------------------------

    private static async Task RestoreAsync()
    {
        var files = PanelBackupService.List(includeHomeDirs: false);
        var choices = files.Select(f => new Choice<string>(f.Path, f.Name, $"{PanelBackupService.Size(f.Size)} · {f.Created:yyyy-MM-dd HH:mm}")).ToList();
        choices.Add(new Choice<string>("", "Enter a path…", "(e.g. a migration package copied from a server)"));
        var path = Ask.Select("Which archive?", choices);
        if (path.Length == 0) path = Ask.Text("Path to the .tar.gz", validate: p => File.Exists(p.Trim('"')) ? null : "File not found").Trim('"');
        AnsiConsole.MarkupLine("[red]The panel data here is replaced by the archive.[/]");
        if (!Ask.TypeToConfirm($"Restore {Path.GetFileName(path)}?", "yes")) return;
        if (!await EnsureDockerAsync(new InstallerOptions())) return;
        var config = !File.Exists(InstallerPaths.ComposeFile) || Ask.Confirm("Also restore docker-compose.yml and .env from the archive?", false);
        await new StepRunner("Restoring", new[]
        {
            new InstallStep("Restore volumes and start", ctx => PanelBackupService.RestoreAsync(path, config, ctx.Log, ctx.Note, ctx.Progress)),
            new InstallStep("Wait for containers", async ctx => await DockerPanelService.WaitHealthyAsync(ctx.Note, TimeSpan.FromMinutes(3))) { Optional = true },
        }).RunAsync();
    }

    private static async Task UninstallAsync()
    {
        AnsiConsole.MarkupLine("[red]This deletes the panel containers and all panel data (database, uploads).[/] Backups in the backups folder are kept.");
        if (!Ask.TypeToConfirm("Uninstall FeatherPanel?", "uninstall")) return;
        await new StepRunner("Uninstalling FeatherPanel", new[]
        {
            new InstallStep("Remove containers and volumes", async ctx =>
            {
                if (File.Exists(InstallerPaths.ComposeFile))
                    await Shell.RunAsync("docker", new[] { "compose", "-f", InstallerPaths.ComposeFile, "down", "-v", "--remove-orphans" },
                        ctx.Log, workingDirectory: InstallerPaths.PanelRoot);
            }),
            new InstallStep("Remove files", ctx =>
            {
                if (Directory.Exists(Path.Combine(InstallerPaths.PanelRoot, ".git")))
                    throw new InstallerException($"{InstallerPaths.PanelRoot} is a git checkout; leaving its files alone.");
                foreach (var entry in Directory.EnumerateFileSystemEntries(InstallerPaths.PanelRoot))
                {
                    var name = Path.GetFileName(entry);
                    if (name is "backups" or "migrations" or "install.log") continue;
                    if (Directory.Exists(entry)) Directory.Delete(entry, true); else File.Delete(entry);
                }
                ctx.Note("kept backups/, migrations/, install.log");
                return Task.CompletedTask;
            }),
        }).RunAsync();
    }

    // ---- health -------------------------------------------------------------------------------

    private static async Task DoctorAsync(InstallerConfig config)
    {
        var dockerCli = Shell.CommandExists("docker");
        var daemon = dockerCli && await Shell.SucceedsAsync("docker", "info");
        var compose = dockerCli && await Shell.SucceedsAsync("docker", "compose", "version");
        var memGb = GC.GetGCMemoryInfo().TotalAvailableMemoryBytes / (double)(1L << 30);
        var root = Path.GetPathRoot(Path.GetFullPath(InstallerPaths.PanelRoot)) ?? "/";
        var freeGb = new DriveInfo(root).AvailableFreeSpace / (double)(1L << 30);
        var installed = DockerPanelService.IsInstalled;
        var responds = installed && await DockerPanelService.PanelRespondsAsync(config.PanelPort);

        var t = new Table().Border(TableBorder.Rounded).BorderColor(Theme.Muted).AddColumn("").AddColumn("Check").AddColumn("Result");
        void Row(bool? ok, string check, string result) =>
            t.AddRow(ok switch { true => "[green]✓[/]", false => "[red]✗[/]", _ => "[yellow]![/]" }, check, Markup.Escape(result));
        Row(true, "System", $"{RuntimeInformation.OSDescription} ({RuntimeInformation.OSArchitecture})");
        Row(dockerCli, "Docker CLI", dockerCli ? "found" : "not found: install Docker Desktop");
        Row(daemon, "Docker Desktop", daemon ? "running" : "not running: start Docker Desktop");
        Row(compose, "docker compose", compose ? "available" : "missing (update Docker Desktop)");
        Row(memGb >= 4 ? true : memGb >= 2 ? null : false, "Memory", $"{memGb:0.0} GB{(memGb < 4 ? " (4 GB or more recommended)" : "")}");
        Row(freeGb >= 10 ? true : freeGb >= 5 ? null : false, "Free disk", $"{freeGb:0} GB on {root}");
        Row(installed ? true : null, "FeatherPanel", installed ? InstallerPaths.PanelRoot : "not installed");
        if (installed) Row(responds, "Panel", responds ? Url(config) : $"no answer on {Url(config)}");
        else Row(PortInUse(config.PanelPort) ? null : true, $"Port {config.PanelPort}", PortInUse(config.PanelPort) ? "in use (another port will be suggested)" : "free");
        AnsiConsole.Write(t);
        if (Theme.Interactive) Ask.Pause();
    }

    // ---- Docker Desktop -----------------------------------------------------------------------

    /// <summary>Docker Desktop's CLI is often not on PATH in a fresh shell (and never right after installing it).</summary>
    private static void EnsureDockerOnPath()
    {
        var extra = OperatingSystem.IsWindows()
            ? new[] { @"C:\Program Files\Docker\Docker\resources\bin" }
            : new[] { "/usr/local/bin", "/opt/homebrew/bin", Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.UserProfile), ".docker/bin"),
                "/Applications/Docker.app/Contents/Resources/bin" };
        var path = Environment.GetEnvironmentVariable("PATH") ?? "";
        var parts = path.Split(Path.PathSeparator, StringSplitOptions.RemoveEmptyEntries).ToList();
        foreach (var dir in extra.Where(Directory.Exists).Where(d => !parts.Contains(d))) parts.Add(dir);
        Environment.SetEnvironmentVariable("PATH", string.Join(Path.PathSeparator, parts));
    }

    /// <summary>Docker Desktop installed (offers brew / winget), started, and answering.</summary>
    private static async Task<bool> EnsureDockerAsync(InstallerOptions o)
    {
        if (!Shell.CommandExists("docker"))
        {
            AnsiConsole.MarkupLine("[yellow]Docker Desktop is not installed.[/] FeatherPanel runs in its containers.");
            var (tool, args) = OperatingSystem.IsMacOS()
                ? ("brew", new[] { "install", "--cask", "docker" })
                : ("winget", new[] { "install", "-e", "--id", "Docker.DockerDesktop", "--accept-package-agreements", "--accept-source-agreements" });
            if (Shell.CommandExists(tool) && Theme.Interactive && Ask.Confirm($"Install it now with {tool}?", true))
            {
                if (await Shell.RunInteractiveAsync(tool, args) != 0)
                {
                    AnsiConsole.MarkupLine($"[red]{tool} could not install Docker Desktop.[/]");
                    return false;
                }
                EnsureDockerOnPath();
                if (OperatingSystem.IsWindows())
                    AnsiConsole.MarkupLine("[yellow]Windows may need a restart (WSL 2) before Docker Desktop works. Run feathercli install again afterwards.[/]");
            }
            else
            {
                AnsiConsole.MarkupLine("Download it from [link]https://www.docker.com/products/docker-desktop/[/], start it once, then run this again.");
                return false;
            }
        }

        if (await Shell.SucceedsAsync("docker", "info")) return await ComposeOkAsync();

        AnsiConsole.MarkupLine("[grey]Starting Docker Desktop…[/]");
        if (OperatingSystem.IsMacOS()) await Shell.RunAsync("open", new[] { "-a", "Docker" });
        else
        {
            var exe = @"C:\Program Files\Docker\Docker\Docker Desktop.exe";
            if (File.Exists(exe)) Process.Start(new ProcessStartInfo(exe) { UseShellExecute = true });
        }
        var up = false;
        await AnsiConsole.Status().Spinner(Spinner.Known.Dots12).StartAsync("Waiting for Docker Desktop (first start can take a few minutes)…", async _ =>
        {
            var deadline = DateTime.UtcNow + TimeSpan.FromMinutes(4);
            while (DateTime.UtcNow < deadline && !(up = await Shell.SucceedsAsync("docker", "info")))
                await Task.Delay(3000);
        });
        if (!up)
        {
            AnsiConsole.MarkupLine("[red]Docker Desktop did not come up.[/] Open it, accept its terms if asked, wait for \"Engine running\", then try again.");
            return false;
        }
        return await ComposeOkAsync();
    }

    private static async Task<bool> ComposeOkAsync()
    {
        if (await Shell.SucceedsAsync("docker", "compose", "version")) return true;
        AnsiConsole.MarkupLine("[red]'docker compose' is missing.[/] Update Docker Desktop.");
        return false;
    }

    private static async Task<(int Running, int Total)> ContainersAsync()
    {
        if (!await Shell.SucceedsAsync("docker", "info")) return (0, 0);
        var r = await Shell.RunAsync("docker", new[] { "compose", "-f", InstallerPaths.ComposeFile, "ps", "-a", "--format", "{{.State}}" },
            workingDirectory: InstallerPaths.PanelRoot);
        var states = r.Output.Split('\n', StringSplitOptions.RemoveEmptyEntries | StringSplitOptions.TrimEntries).ToList();
        return (states.Count(s => s == "running"), states.Count);
    }

    // ---- helpers ------------------------------------------------------------------------------

    private static bool PortInUse(int port) =>
        IPGlobalProperties.GetIPGlobalProperties().GetActiveTcpListeners().Any(e => e.Port == port);

    private static int FreePort(int preferred)
    {
        for (var p = preferred; p < preferred + 100; p++)
            if (!PortInUse(p)) return p;
        return preferred;
    }

    private static void OpenUrl(string url)
    {
        try
        {
            Process.Start(new ProcessStartInfo(url) { UseShellExecute = true });
        }
        catch
        {
            AnsiConsole.MarkupLine($"Open [bold]{url}[/] in your browser.");
        }
    }
}
