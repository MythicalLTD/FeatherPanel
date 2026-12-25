using FeatherCli.Installer.Core;
using FeatherCli.Installer.Platform;

namespace FeatherCli.Installer.Services;

public enum InstallMethod { Apt, Direct }

/// <summary>FeatherWings game-server daemon (port of install_wings / update_wings / uninstall_wings).</summary>
public static class WingsService
{
    private const string Binary = "/usr/local/bin/featherwings";
    private const string LegacyBinary = "/usr/local/bin/wings";
    private const string Unit = "/etc/systemd/system/featherwings.service";
    private const string LegacyUnit = "/etc/systemd/system/wings.service";

    public static bool IsInstalled => File.Exists(Binary) || Shell.CommandExists("featherwings");
    public static bool CanMigrateToApt => Apt.Available && File.Exists(Binary) && File.Exists(WingsBackupService.ConfigFile);

    public static async Task<string?> AptPackageAsync()
    {
        if (await Apt.IsInstalledAsync("featherwings-dev")) return "featherwings-dev";
        if (await Apt.IsInstalledAsync("featherwings")) return "featherwings";
        return null;
    }

    public static void CreateDirectories()
    {
        foreach (var dir in new[]
                 {
                     "/etc/featherpanel", "/var/lib/featherpanel/volumes", "/var/lib/featherpanel/archives",
                     "/var/lib/featherpanel/backups", "/var/lib/featherpanel/wings_backup", "/var/lib/featherpanel/wings_migrations",
                     "/var/log/featherpanel", "/tmp/featherpanel", "/var/run/featherwings",
                 })
            Directory.CreateDirectory(dir);
    }

    public static async Task InstallAptAsync(bool nightly, Action<string> log)
    {
        var pkg = nightly ? "featherwings-dev" : "featherwings";
        await Apt.EnsureMythicalRepoAsync(log);

        // The package ships its own unit; a leftover hand-written one from a direct install would shadow it.
        await Shell.RunAsync("systemctl", new[] { "stop", "featherwings" });
        await Shell.RunAsync("systemctl", new[] { "stop", "wings" });
        foreach (var unit in new[] { Unit, LegacyUnit })
            if (File.Exists(unit)) File.Delete(unit);
        await Shell.RunAsync("systemctl", new[] { "daemon-reload" });

        var r = await Shell.RunAsync("apt-get", new[] { "install", "-y", pkg }, log, Shell.AptEnv);
        if (!r.Ok) throw new InstallerException($"Could not install {pkg} from the MythicalSystems repository.");
        await Shell.RunAsync("systemctl", new[] { "enable", "featherwings" }, log);
    }

    public static async Task MigrateToAptAsync(bool nightly, Action<string> log)
    {
        if (!OperatingSystem.IsLinux() || !CanMigrateToApt)
            throw new InstallerException("APT migration needs an existing FeatherWings binary and node config on an APT host.");

        using var migrationLock = new FileStream("/run/lock/feathercli-wings-apt.lock", FileMode.OpenOrCreate, FileAccess.ReadWrite, FileShare.None);
        if (await AptPackageAsync() != null)
            throw new InstallerException("FeatherWings is already managed by APT.");

        var featherWingsActive = await Shell.ServiceActiveAsync("featherwings");
        var legacyActive = await Shell.ServiceActiveAsync("wings");
        if (!featherWingsActive && !legacyActive)
            throw new InstallerException("Start the existing FeatherWings service before migrating to APT.");
        if (legacyActive)
        {
            var command = await Shell.RunAsync("systemctl", new[] { "show", "wings", "--property=Id", "--property=ExecStart" });
            var legacyFile = new FileInfo(LegacyBinary);
            var legacyAlias = legacyFile.LinkTarget != null && legacyFile.ResolveLinkTarget(returnFinalTarget: true)?.FullName == Binary;
            if (!command.Ok || !(command.Output.Contains($"path={Binary} ", StringComparison.Ordinal) ||
                                 (legacyAlias && command.Output.Contains($"path={LegacyBinary} ", StringComparison.Ordinal))))
                throw new InstallerException("The running wings.service does not use the installed FeatherWings binary. It was not changed.");
            if (featherWingsActive && !command.Output.Split('\n').Contains("Id=featherwings.service"))
                throw new InstallerException("Two separate Wings services are running. Stop one before migrating to APT.");
        }
        var oldService = featherWingsActive ? "featherwings" : "wings";
        var wasEnabled = await Shell.SucceedsAsync("systemctl", "is-enabled", "--quiet", oldService);

        var pkg = nightly ? "featherwings-dev" : "featherwings";
        await Apt.EnsureMythicalRepoAsync(log);
        var download = await Shell.RunAsync("apt-get", new[] { "install", "--download-only", "--no-remove", "-y", pkg }, log, Shell.AptEnv);
        if (!download.Ok) throw new InstallerException($"Could not prepare {pkg}. The running service was not changed.");

        var backup = Path.Combine(WingsBackupService.BackupDir, $"apt-migration-{Guid.NewGuid():N}");
        Directory.CreateDirectory(backup, UnixFileMode.UserRead | UnixFileMode.UserWrite | UnixFileMode.UserExecute);
        var paths = new[] { Binary, LegacyBinary, Unit, LegacyUnit };
        var existing = paths.Where(path => File.Exists(path) || new FileInfo(path).LinkTarget != null).ToArray();
        foreach (var path in existing)
            await RunCheckedAsync("cp", new[] { "-a", "--parents", "--", path, backup }, log);
        await RunCheckedAsync("cp", new[] { "-aL", "--parents", "--", WingsBackupService.ConfigFile, backup }, log);
        var saved = $"Saved the existing Wings binary, service units and config in {backup}";
        InstallLog.Info(saved);
        log(saved);

        var installing = false;
        try
        {
            await RunCheckedAsync("systemctl", new[] { "stop", oldService }, log);
            File.Delete(Unit);
            File.Delete(LegacyUnit);
            await RunCheckedAsync("systemctl", new[] { "daemon-reload" }, log);

            installing = true;
            await RunCheckedAsync("apt-get", new[] { "install", "--no-remove", "-y", pkg }, log, Shell.AptEnv);
            if (!await Apt.IsInstalledAsync(pkg)) throw new InstallerException($"APT did not register {pkg} as installed.");
            await RunCheckedAsync("systemctl", new[] { "enable", "--now", "featherwings" }, log);
            await Task.Delay(TimeSpan.FromSeconds(3));
            if (!await Shell.ServiceActiveAsync("featherwings"))
                throw new InstallerException("The APT-managed FeatherWings service did not stay running.");
        }
        catch (Exception failure)
        {
            log("Migration failed. Restoring the previous Wings installation.");
            try
            {
                ShellResult? removal = null;
                if (installing)
                {
                    await Shell.RunAsync("systemctl", new[] { "disable", "--now", "featherwings" }, log);
                    removal = await Shell.RunAsync("dpkg", new[] { "--remove", pkg }, log, Shell.AptEnv);
                }

                foreach (var path in paths)
                {
                    File.Delete(path);
                    if (existing.Contains(path))
                        await RunCheckedAsync("cp", new[] { "-a", "--", Path.Combine(backup, path.TrimStart('/')), path }, log);
                }
                await RunCheckedAsync("systemctl", new[] { "daemon-reload" }, log);
                if (wasEnabled) await RunCheckedAsync("systemctl", new[] { "enable", oldService }, log);
                await RunCheckedAsync("systemctl", new[] { "start", oldService }, log);
                if (!await Shell.ServiceActiveAsync(oldService))
                    throw new InstallerException("The original service could not be restarted.");
                if (removal is { Ok: false })
                    throw new InstallerException($"The original service is running, but {pkg} could not be removed from dpkg.");
            }
            catch (Exception rollback)
            {
                throw new InstallerException($"Migration failed: {failure.Message} Rollback did not finish: {rollback.Message}",
                    $"The original files are in {backup}.");
            }
            throw new InstallerException($"Migration failed: {failure.Message} The original Wings service was restored.");
        }
    }

    private static async Task RunCheckedAsync(string command, string[] args, Action<string> log,
        IReadOnlyDictionary<string, string>? env = null)
    {
        var result = await Shell.RunAsync(command, args, log, env);
        if (!result.Ok) throw new InstallerException($"{command} {string.Join(' ', args)} failed (exit {result.ExitCode}).");
    }

    public static async Task InstallDirectAsync(SystemInfo sys, Action<string> log, Action<string> note)
    {
        var arch = sys.IsX64 ? "amd64" : sys.IsArm64 ? "arm64"
            : throw new InstallerException($"No FeatherWings binary is published for {sys.Machine}.");
        var url = $"https://github.com/MythicalLTD/FeatherWings/releases/latest/download/wings_linux_{arch}";
        await Download.ToFileAsync(url, Binary, log, note);
        Unix.Chmod(Binary, (UnixFileMode)0b111_101_101);

        await File.WriteAllTextAsync(Unit, """
            [Unit]
            Description=FeatherWings Daemon
            After=docker.service
            Requires=docker.service
            PartOf=docker.service

            [Service]
            User=root
            WorkingDirectory=/etc/featherpanel
            ExecStart=/usr/local/bin/featherwings
            Restart=always
            RestartSec=5
            StartLimitInterval=180
            StartLimitBurst=30
            StandardOutput=journal
            StandardError=journal

            [Install]
            WantedBy=multi-user.target

            """);
        await Shell.RunAsync("systemctl", new[] { "daemon-reload" }, log);
        await Shell.RunAsync("systemctl", new[] { "enable", "featherwings" }, log);
    }

    public static async Task UpdateAsync(SystemInfo sys, Action<string> log, Action<string> note)
    {
        var pkg = await AptPackageAsync();
        if (pkg != null)
        {
            await Apt.UpdateAsync(log);
            var r = await Shell.RunAsync("apt-get", new[] { "install", "--only-upgrade", "-y", pkg }, log, Shell.AptEnv);
            if (!r.Ok) throw new InstallerException($"apt upgrade of {pkg} failed.");
        }
        else
        {
            await Shell.RunAsync("systemctl", new[] { "stop", "featherwings" }, log);
            await InstallDirectAsync(sys, log, note);
        }
        await Shell.RunAsync("systemctl", new[] { "restart", "featherwings" }, log);
    }

    public static async Task UninstallAsync(Action<string> log)
    {
        await Shell.RunAsync("systemctl", new[] { "disable", "--now", "featherwings" }, log);
        var pkg = await AptPackageAsync();
        if (pkg != null) await Apt.RemoveAsync(pkg, log);
        foreach (var f in new[] { Binary, Unit })
            if (File.Exists(f)) File.Delete(f);
        await Shell.RunAsync("systemctl", new[] { "daemon-reload" }, log);
        log("Server data in /var/lib/featherpanel was left in place.");
    }

    public static string KernelSwapAdvice(string kernel)
    {
        var parts = kernel.Split('.', '-');
        if (parts.Length >= 2 && int.TryParse(parts[0], out var major) && int.TryParse(parts[1], out var minor)
            && (major < 6 || (major == 6 && minor < 1)))
            return $"Kernel {major}.{minor} is older than 6.1: add 'swapaccount=1' to GRUB_CMDLINE_LINUX_DEFAULT, then update-grub and reboot for container swap limits.";
        return "";
    }
}

public static class Download
{
    public static async Task ToFileAsync(string url, string destination, Action<string> log, Action<string> note)
    {
        log($"Downloading {url}");
        using var http = new HttpClient { Timeout = TimeSpan.FromMinutes(10) };
        http.DefaultRequestHeaders.UserAgent.ParseAdd("FeatherCli-Installer");
        using var res = await http.GetAsync(url, HttpCompletionOption.ResponseHeadersRead);
        if (!res.IsSuccessStatusCode)
            throw new InstallerException($"Download failed ({(int)res.StatusCode}): {url}");

        var total = res.Content.Headers.ContentLength;
        var tmp = destination + ".download";
        await using (var src = await res.Content.ReadAsStreamAsync())
        await using (var dst = File.Create(tmp))
        {
            var buffer = new byte[81920];
            long read = 0;
            int n;
            var lastNote = DateTime.MinValue;
            while ((n = await src.ReadAsync(buffer)) > 0)
            {
                await dst.WriteAsync(buffer.AsMemory(0, n));
                read += n;
                if (DateTime.UtcNow - lastNote > TimeSpan.FromMilliseconds(200))
                {
                    note(total is > 0 ? $"{read * 100 / total.Value}% of {total.Value / 1048576.0:0.0} MB" : $"{read / 1048576.0:0.0} MB");
                    lastNote = DateTime.UtcNow;
                }
            }
        }

        var head = new byte[4];
        await using (var f = File.OpenRead(tmp)) _ = await f.ReadAsync(head);
        if (!(head[0] == 0x7f && head[1] == 'E' && head[2] == 'L' && head[3] == 'F'))
        {
            File.Delete(tmp);
            throw new InstallerException("The download is not a Linux executable.", url);
        }
        File.Move(tmp, destination, overwrite: true);
        note("download complete");
    }
}
