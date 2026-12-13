using FeatherCli.Installer.Core;
using FeatherCli.Installer.Platform;

namespace FeatherCli.Installer.Services;

public enum InstallMethod { Apt, Direct }

/// <summary>FeatherWings game-server daemon (port of install_wings / update_wings / uninstall_wings).</summary>
public static class WingsService
{
    private const string Binary = "/usr/local/bin/featherwings";
    private const string Unit = "/etc/systemd/system/featherwings.service";

    public static bool IsInstalled => File.Exists(Binary) || Shell.CommandExists("featherwings");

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
        foreach (var unit in new[] { Unit, "/etc/systemd/system/wings.service" })
            if (File.Exists(unit)) File.Delete(unit);
        await Shell.RunAsync("systemctl", new[] { "daemon-reload" });

        var r = await Shell.RunAsync("apt-get", new[] { "install", "-y", pkg }, log, Shell.AptEnv);
        if (!r.Ok) throw new InstallerException($"Could not install {pkg} from the MythicalSystems repository.");
        await Shell.RunAsync("systemctl", new[] { "enable", "featherwings" }, log);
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
