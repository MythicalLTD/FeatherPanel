using System.Net.Http.Headers;
using System.Security.Cryptography;
using System.Text.RegularExpressions;
using FeatherCli.Installer.Core;
using FeatherCli.Installer.Platform;
using Newtonsoft.Json.Linq;

namespace FeatherCli.Installer.Services;

/// <summary>The Docker Compose panel stack in /var/www/featherpanel (port of the docker branch of install.bash).</summary>
public static class DockerPanelService
{
    private static readonly string[] Images =
        { "featherpanel-backend", "featherpanel-frontend", "featherpanel-frontendv2", "featherpanel-mcp", "featherpanel-async-runner" };

    public static async Task InstallDockerEngineAsync(Action<string> log)
    {
        if (Shell.CommandExists("docker"))
        {
            log("Docker is already installed");
        }
        else
        {
            var r = await Shell.BashAsync("curl -fsSL https://get.docker.com/ | CHANNEL=stable sh", log, Shell.AptEnv);
            if (!r.Ok) throw new InstallerException("Docker installation failed.", "See https://docs.docker.com/engine/install/ for manual steps.");
        }
        await Shell.RunAsync("systemctl", new[] { "enable", "--now", "docker" }, log);

        for (var i = 0; i < 15 && !await Shell.SucceedsAsync("docker", "info"); i++)
            await Task.Delay(1000);
        if (!await Shell.SucceedsAsync("docker", "info"))
            throw new InstallerException("The Docker daemon is not running.", "Check 'systemctl status docker' and 'journalctl -u docker'.");
        if (!await Shell.SucceedsAsync("docker", "compose", "version"))
            throw new InstallerException("'docker compose' is not available.", "Install the docker-compose-plugin package.");
    }

    /// <summary>armv6/armv7 have no native images: register QEMU binfmt handlers so amd64 images run.</summary>
    public static async Task SetupQemuAsync(Action<string> log)
    {
        if (File.Exists("/proc/sys/fs/binfmt_misc/qemu-x86_64"))
        {
            log("QEMU binfmt handlers already registered");
            return;
        }
        var r = await Shell.RunAsync("docker", new[] { "run", "--rm", "--privileged", "tonistiigi/binfmt", "--install", "all" }, log);
        if (!r.Ok) throw new InstallerException("Could not register QEMU emulation.",
            "Run 'docker run --rm --privileged tonistiigi/binfmt --install all' by hand.");
    }

    /// <summary>Token the panel uses to ask the host updater to refresh the stack (ensure_docker_updater_env).</summary>
    public static void EnsureUpdaterToken(Action<string> log)
    {
        Directory.CreateDirectory(InstallerPaths.PanelRoot);
        if (!File.Exists(InstallerPaths.EnvFile))
        {
            File.WriteAllText(InstallerPaths.EnvFile, "");
            Unix.Chmod(InstallerPaths.EnvFile, UnixFileMode.UserRead | UnixFileMode.UserWrite);
        }

        var lines = File.ReadAllLines(InstallerPaths.EnvFile).ToList();
        var idx = lines.FindIndex(l => l.StartsWith("DOCKER_UPDATER_TOKEN="));
        if (idx >= 0 && lines[idx].Split('=', 2)[1].Trim('"', '\'', ' ').Length > 0) return;

        var token = Convert.ToBase64String(RandomNumberGenerator.GetBytes(48)).Replace('/', '_').Replace('+', '-')[..64];
        var line = $"DOCKER_UPDATER_TOKEN=\"{token}\"";
        if (idx >= 0) lines[idx] = line; else lines.Add(line);
        File.WriteAllLines(InstallerPaths.EnvFile, lines);
        log("Generated DOCKER_UPDATER_TOKEN in .env");
    }

    public static string ComposeUrl(InstallerOptions o) => o.UseDev
        ? $"{InstallerPaths.RawGitHub}/{o.DevBranch ?? "develop"}/docker-compose.v2.dev.yml"
        : $"{InstallerPaths.RawGitHub}/main/docker-compose.yml";

    public static async Task DownloadComposeAsync(InstallerOptions o, Action<string> log)
    {
        if (File.Exists(InstallerPaths.ComposeFile))
        {
            log("docker-compose.yml already present; keeping it");
            return;
        }
        var url = ComposeUrl(o);
        log($"Downloading {url}");
        using var http = new HttpClient { Timeout = TimeSpan.FromSeconds(60) };
        var body = await http.GetStringAsync(url);
        if (!body.Contains("services:"))
            throw new InstallerException("The downloaded docker-compose.yml looks wrong.", url);
        await File.WriteAllTextAsync(InstallerPaths.ComposeFile, body);
    }

    public static readonly string RollbackFile = InstallerPaths.PanelRoot + "/docker-compose.rollback.yml";
    private static readonly string PreUpdateCompose = InstallerPaths.ComposeFile + ".pre-update";

    /// <summary>True when the current compose file runs development images.</summary>
    public static bool ComposeUsesDev() =>
        File.Exists(InstallerPaths.ComposeFile) &&
        Regex.IsMatch(File.ReadAllText(InstallerPaths.ComposeFile), @"featherpanel-(backend|frontendv2|async-runner):dev");

    /// <summary>Branch encoded in dev image tags (dev-&lt;branch&gt;-…), like the host updater script reads it.</summary>
    public static string? ComposeDevBranch()
    {
        if (!File.Exists(InstallerPaths.ComposeFile)) return null;
        var m = Regex.Match(File.ReadAllText(InstallerPaths.ComposeFile), @"featherpanel-backend:dev-([^-\s]+)");
        return m.Success ? m.Groups[1].Value : null;
    }

    /// <summary>
    /// Replaces docker-compose.yml with the upstream copy, keeping the old one as .pre-update so a
    /// failed update can go back. A download failure keeps the current file, as install.bash does.
    /// </summary>
    public static async Task RefreshComposeAsync(InstallerOptions o, Action<string> log, Action<string> warn)
    {
        var url = ComposeUrl(o);
        log($"Downloading {url}");
        try
        {
            using var http = new HttpClient { Timeout = TimeSpan.FromSeconds(60) };
            var body = await http.GetStringAsync(url);
            if (!body.Contains("services:")) throw new InvalidDataException("not a compose file");
            if (File.Exists(InstallerPaths.ComposeFile)) File.Copy(InstallerPaths.ComposeFile, PreUpdateCompose, overwrite: true);
            await File.WriteAllTextAsync(InstallerPaths.ComposeFile, body);
        }
        catch (Exception ex) when (File.Exists(InstallerPaths.ComposeFile))
        {
            warn($"Could not refresh docker-compose.yml ({ex.Message}); keeping the current one.");
            File.Copy(InstallerPaths.ComposeFile, PreUpdateCompose, overwrite: true);
        }
    }

    /// <summary>Image id each compose service runs right now, used to roll back a failed update.</summary>
    public static async Task<Dictionary<string, string>> SnapshotImagesAsync()
    {
        var ids = (await Shell.RunAsync("docker", new[] { "compose", "-f", InstallerPaths.ComposeFile, "ps", "-aq" },
            workingDirectory: InstallerPaths.PanelRoot)).Output.Split('\n', StringSplitOptions.RemoveEmptyEntries | StringSplitOptions.TrimEntries);
        var map = new Dictionary<string, string>();
        if (ids.Length == 0) return map;
        var r = await Shell.RunAsync("docker", new[] { "inspect", "--format", "{{index .Config.Labels \"com.docker.compose.service\"}}\t{{.Image}}" }.Concat(ids));
        foreach (var parts in r.Output.Split('\n', StringSplitOptions.RemoveEmptyEntries).Select(l => l.Trim().Split('\t')))
            if (parts.Length == 2 && parts[0].Length > 0 && parts[1].StartsWith("sha256:")) map[parts[0]] = parts[1];
        return map;
    }

    /// <summary>
    /// Puts the previous compose file back and pins every service to the image it ran before the
    /// update (old images stay on disk because prune only runs after a successful update).
    /// </summary>
    public static async Task RollbackAsync(Dictionary<string, string> snapshot, Action<string> log)
    {
        if (File.Exists(PreUpdateCompose)) File.Copy(PreUpdateCompose, InstallerPaths.ComposeFile, overwrite: true);
        var args = new List<string> { "compose", "-f", InstallerPaths.ComposeFile };
        if (snapshot.Count > 0)
        {
            var yaml = "# Written by feathercli after a failed update: pins the images that worked.\n" +
                       "# The next update removes it.\nservices:\n" +
                       string.Concat(snapshot.Select(kv => $"  {kv.Key}:\n    image: {kv.Value}\n"));
            await File.WriteAllTextAsync(RollbackFile, yaml);
            args.AddRange(new[] { "-f", RollbackFile });
        }
        args.AddRange(new[] { "up", "-d", "--remove-orphans" });
        var r = await Shell.RunAsync("docker", args, log, PortEnv(), InstallerPaths.PanelRoot);
        if (!r.Ok) throw new InstallerException("The rollback could not start the previous containers either.",
            "Restore a backup from the Backups section.");
        log($"Rolled back to the previous images ({snapshot.Count} services)");
    }

    public static void ClearRollbackState()
    {
        foreach (var f in new[] { RollbackFile, PreUpdateCompose })
            if (File.Exists(f)) File.Delete(f);
    }

    /// <summary>Publishes the panel on PANEL_PORT (apply_panel_port_to_compose).</summary>
    public static void ApplyPanelPort(int port, Action<string> log)
    {
        if (!File.Exists(InstallerPaths.ComposeFile)) return;
        var text = File.ReadAllText(InstallerPaths.ComposeFile);
        text = Regex.Replace(text, @"- ""\$\{(PANEL_PORT|FEATHERPANEL_PANEL_PORT):-4831\}:80""", @"- ""${FEATHERPANEL_PANEL_PORT:-4831}:80""");
        text = Regex.Replace(text, @"- ""\d{1,5}:80""", $"- \"{port}:80\"");
        File.WriteAllText(InstallerPaths.ComposeFile, text);
        log($"Panel port mapping: {port}:80");
    }

    public static string DevImageTag(InstallerOptions o)
    {
        var branch = (o.DevBranch ?? "develop").Replace('/', '-');
        return string.IsNullOrEmpty(o.DevSha) ? $"dev-{branch}" : $"dev-{branch}-{o.DevSha[..Math.Min(7, o.DevSha.Length)]}";
    }

    /// <summary>Points every FeatherPanel image at the dev tag, falling back to :dev / :latest if it was never published.</summary>
    public static async Task ApplyDevImagesAsync(InstallerOptions o, string registry, Action<string> log)
    {
        var requested = DevImageTag(o);
        var text = await File.ReadAllTextAsync(InstallerPaths.ComposeFile);
        File.Copy(InstallerPaths.ComposeFile, InstallerPaths.ComposeFile + ".backup", overwrite: true);

        foreach (var image in Images)
        {
            if (!text.Contains($"mythicalltd/{image}:")) continue;
            var tag = registry == "ghcr.io" ? await ResolveGhcrTagAsync(image, requested, log) : requested;
            text = Regex.Replace(text, $@"image: .*mythicalltd/{Regex.Escape(image)}:\S+", $"image: {registry}/mythicalltd/{image}:{tag}");
            log($"{image} → {tag}");
        }
        await File.WriteAllTextAsync(InstallerPaths.ComposeFile, text);
    }

    private static async Task<string> ResolveGhcrTagAsync(string image, string preferred, Action<string> log)
    {
        foreach (var tag in new[] { preferred, "dev", "latest" }.Distinct())
        {
            if (await GhcrTagExistsAsync($"mythicalltd/{image}", tag))
            {
                if (tag != preferred) log($"ghcr.io/mythicalltd/{image}:{preferred} not published; using :{tag}");
                return tag;
            }
        }
        log($"Could not verify ghcr.io/mythicalltd/{image}:{preferred}; using it anyway");
        return preferred;
    }

    private static async Task<bool> GhcrTagExistsAsync(string repo, string tag)
    {
        try
        {
            using var http = new HttpClient { Timeout = TimeSpan.FromSeconds(10) };
            var tokenJson = await http.GetStringAsync($"https://ghcr.io/token?service=ghcr.io&scope=repository:{repo}:pull");
            var token = JObject.Parse(tokenJson)["token"]?.ToString();
            if (string.IsNullOrEmpty(token)) return false;

            using var req = new HttpRequestMessage(HttpMethod.Head, $"https://ghcr.io/v2/{repo}/manifests/{tag}");
            req.Headers.Authorization = new AuthenticationHeaderValue("Bearer", token);
            foreach (var accept in new[]
                     {
                         "application/vnd.oci.image.index.v1+json", "application/vnd.docker.distribution.manifest.list.v2+json",
                         "application/vnd.docker.distribution.manifest.v2+json", "application/vnd.oci.image.manifest.v1+json",
                     })
                req.Headers.Accept.ParseAdd(accept);
            using var res = await http.SendAsync(req);
            return res.IsSuccessStatusCode;
        }
        catch
        {
            return false;
        }
    }

    /// <summary>compose down, then stop stray featherpanel_* containers left by v1 installs.</summary>
    public static async Task StopExistingAsync(Action<string> log)
    {
        if (File.Exists(InstallerPaths.ComposeFile))
            await Compose(new[] { "down" }, log, throwOnError: false);

        var names = (await Shell.RunAsync("docker", new[] { "ps", "--format", "{{.Names}}" })).Output
            .Split('\n', StringSplitOptions.RemoveEmptyEntries | StringSplitOptions.TrimEntries)
            .Where(n => n.StartsWith("featherpanel_"))
            .ToList();
        foreach (var name in names)
        {
            log($"Stopping leftover container {name}");
            await Shell.RunAsync("docker", new[] { "stop", name }, log);
        }
    }

    public static async Task PullAsync(Action<string> log, Action<string> note)
    {
        var pulled = 0;
        await Compose(new[] { "pull" }, line =>
        {
            log(line);
            if (line.Contains("Pulled")) note($"{++pulled} images pulled");
        });
    }

    public static async Task UpAsync(Action<string> log)
    {
        var r = await Shell.RunAsync("docker", new[] { "compose", "-f", InstallerPaths.ComposeFile, "up", "-d", "--remove-orphans" },
            log, PortEnv(), InstallerPaths.PanelRoot);
        if (r.Ok) return;

        var logs = (await Shell.RunAsync("docker", new[] { "compose", "-f", InstallerPaths.ComposeFile, "logs", "--tail", "50" },
            workingDirectory: InstallerPaths.PanelRoot)).Output + r.Output;
        throw Diagnose(logs);
    }

    /// <summary>Waits for every compose service to be running; returns (running, total).</summary>
    public static async Task<(int Running, int Total)> WaitHealthyAsync(Action<string> note, TimeSpan timeout)
    {
        var deadline = DateTime.UtcNow + timeout;
        var (running, total) = (0, 0);
        while (DateTime.UtcNow < deadline)
        {
            var r = await Shell.RunAsync("docker", new[] { "compose", "-f", InstallerPaths.ComposeFile, "ps", "-a", "--format", "{{.Service}}\t{{.State}}" },
                workingDirectory: InstallerPaths.PanelRoot);
            var rows = r.Output.Split('\n', StringSplitOptions.RemoveEmptyEntries).Select(l => l.Split('\t')).Where(p => p.Length == 2).ToList();
            total = rows.Count;
            running = rows.Count(p => p[1].Trim() == "running");
            note($"{running}/{total} containers running");
            if (total > 0 && running == total) return (running, total);
            if (rows.Any(p => p[1].Trim() is "exited" or "dead" && !p[0].Contains("init", StringComparison.OrdinalIgnoreCase)))
                break;
            await Task.Delay(2000);
        }

        var logs = (await Shell.RunAsync("docker", new[] { "compose", "-f", InstallerPaths.ComposeFile, "logs", "--tail", "40" },
            workingDirectory: InstallerPaths.PanelRoot)).Output;
        if (running == 0) throw Diagnose(logs);
        return (running, total);
    }

    public static async Task<bool> PanelRespondsAsync(int port)
    {
        try
        {
            using var http = new HttpClient { Timeout = TimeSpan.FromSeconds(5) };
            using var res = await http.GetAsync($"http://127.0.0.1:{port}/");
            return (int)res.StatusCode < 500;
        }
        catch
        {
            return false;
        }
    }

    public static void MarkInstalled()
    {
        File.WriteAllText(InstallerPaths.InstallModeFile, "docker\n");
        File.WriteAllText(InstallerPaths.InstalledMarker, "");
    }

    /// <summary>
    /// Removes the Docker panel: tunnel, containers and volumes (all data), secrets and /var/www/featherpanel.
    /// Refuses when the directory is a git checkout, so a development tree is never wiped.
    /// </summary>
    public static async Task UninstallAsync(Action<string> log)
    {
        if (Directory.Exists(Path.Combine(InstallerPaths.PanelRoot, ".git")))
            throw new InstallerException($"{InstallerPaths.PanelRoot} is a git checkout; refusing to delete it.",
                "Remove the containers by hand with 'docker compose down -v' if that's what you want.");

        if (CloudflareService.FromEnvFile() is { } cf)
        {
            try { await cf.DeleteAsync(log); }
            catch (Exception ex) { log($"Cloudflare cleanup skipped: {ex.Message}"); }
        }
        await CloudflareService.RemoveServiceAsync(log);
        if (Shell.CommandExists("docker")) await Shell.RunAsync("docker", new[] { "rm", "-f", "cloudflared" });

        if (File.Exists(InstallerPaths.ComposeFile))
            await Compose(new[] { "down", "-v", "--remove-orphans" }, log, throwOnError: false);

        foreach (var f in new[] { InstallerPaths.EnvFile, HostIntegrationService.PanelCommand })
            if (File.Exists(f)) File.Delete(f);

        // The host updater only serves this panel; without it, it would listen on 9418 for nothing.
        if (HostIntegrationService.UpdaterInstalled)
        {
            log($"Removing {HostIntegrationService.UpdaterUnit}");
            await HostIntegrationService.RemoveUpdaterAsync(log);
        }

        // Keep backups/migrations: they are the only way back after an uninstall.
        foreach (var entry in Directory.EnumerateFileSystemEntries(InstallerPaths.PanelRoot))
        {
            var name = Path.GetFileName(entry);
            // .featherpanel.conf holds the dashboard's settings (theme, schedules, terms answer), not panel data.
            if (name is "backups" or "migrations" or "install.log" or ".featherpanel.conf") continue;
            if (Directory.Exists(entry)) Directory.Delete(entry, true); else File.Delete(entry);
        }
        log("Kept backups/, migrations/, install.log and .featherpanel.conf");
    }

    public static Task ComposeActionAsync(string action, Action<string> log) => action switch
    {
        "restart" => Compose(new[] { "restart" }, log),
        "stop" => Compose(new[] { "stop" }, log),
        _ => UpAsync(log),
    };

    public static bool IsInstalled => File.Exists(InstallerPaths.InstalledMarker) || File.Exists(InstallerPaths.ComposeFile);

    private static InstallerException Diagnose(string logs)
    {
        if (logs.Contains("exec format error", StringComparison.OrdinalIgnoreCase))
            return new InstallerException("Containers could not start: exec format error.",
                "The images don't match this CPU. On armv7/armv6 QEMU emulation must be registered.");
        if (logs.Contains("no space left", StringComparison.OrdinalIgnoreCase))
            return new InstallerException("The disk is full.", "Free up disk space ('docker system prune' can help) and retry.");
        if (logs.Contains("address already in use", StringComparison.OrdinalIgnoreCase) || logs.Contains("port is already allocated"))
            return new InstallerException("The panel port is already in use.", "Pick another port in 'feathercli install config' or stop the other service.");
        if (logs.Contains("permission denied", StringComparison.OrdinalIgnoreCase))
            return new InstallerException("Docker reported permission denied.", "Run the installer as root.");
        return new InstallerException("The FeatherPanel stack failed to start.",
            $"Check 'docker compose -f {InstallerPaths.ComposeFile} logs'.");
    }

    private static Dictionary<string, string> PortEnv()
    {
        var config = InstallerConfig.Load();
        return new Dictionary<string, string> { ["FEATHERPANEL_PANEL_PORT"] = config.PanelPort.ToString() };
    }

    private static async Task Compose(string[] args, Action<string> log, bool throwOnError = true)
    {
        var r = await Shell.RunAsync("docker", new[] { "compose", "-f", InstallerPaths.ComposeFile }.Concat(args),
            log, PortEnv(), InstallerPaths.PanelRoot);
        if (!r.Ok && throwOnError) throw new InstallerException($"docker compose {args[0]} failed.");
    }
}
