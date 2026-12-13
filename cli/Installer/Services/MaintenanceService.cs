using FeatherCli.Installer.Core;

namespace FeatherCli.Installer.Services;

public enum Schedule { Off, Daily, Weekly }

/// <summary>
/// Scheduled panel updates and backups as systemd timers. install.bash stores AUTO_UPDATE in
/// .featherpanel.conf but never acts on it; these timers make the setting real.
/// </summary>
public static class MaintenanceService
{
    public const string UpdateUnit = "featherpanel-auto-update";
    public const string BackupUnit = "featherpanel-auto-backup";
    public const int DefaultKeep = 7;

    public sealed record Job(string Unit, string ConfigKey, string Description, string Args, string Time);

    public static readonly Job Update = new(UpdateUnit, "AUTO_UPDATE", "FeatherPanel automatic update", "install update --unattended", "04:00");
    public static readonly Job Backup = new(BackupUnit, "AUTO_BACKUP", "FeatherPanel scheduled backup", "install backup --unattended", "03:00");

    public static Schedule Current(InstallerConfig config, Job job)
    {
        var enabled = config.Get(job.ConfigKey, "no").Equals("yes", StringComparison.OrdinalIgnoreCase);
        if (!enabled) return Schedule.Off;
        return config.Get(job.ConfigKey + "_SCHEDULE", "daily").Equals("weekly", StringComparison.OrdinalIgnoreCase)
            ? Schedule.Weekly : Schedule.Daily;
    }

    public static int Keep(InstallerConfig config) =>
        int.TryParse(config.Get("BACKUP_KEEP", DefaultKeep.ToString()), out var n) && n > 0 ? n : DefaultKeep;

    public static bool TimerActive(Job job) => File.Exists($"/etc/systemd/system/{job.Unit}.timer");

    /// <summary>Writes (or removes) the timer and saves the choice so install.bash shows the same setting.</summary>
    public static async Task ApplyAsync(InstallerConfig config, Job job, Schedule schedule, Action<string> log)
    {
        var service = $"/etc/systemd/system/{job.Unit}.service";
        var timer = $"/etc/systemd/system/{job.Unit}.timer";

        config.Set(job.ConfigKey, schedule == Schedule.Off ? "no" : "yes");
        if (schedule != Schedule.Off) config.Set(job.ConfigKey + "_SCHEDULE", schedule == Schedule.Weekly ? "weekly" : "daily");
        config.Save();

        if (schedule == Schedule.Off)
        {
            await Shell.RunAsync("systemctl", new[] { "disable", "--now", $"{job.Unit}.timer" }, log);
            foreach (var f in new[] { service, timer })
                if (File.Exists(f)) File.Delete(f);
            await Shell.RunAsync("systemctl", new[] { "daemon-reload" }, log);
            log($"{job.Description} turned off");
            return;
        }

        // Running through `dotnet FeatherCli.dll` (development) would point the timer at dotnet itself.
        var exe = Environment.ProcessPath is { } p && !Path.GetFileNameWithoutExtension(p).Equals("dotnet", StringComparison.OrdinalIgnoreCase)
            ? p : "/usr/local/bin/feathercli";
        await File.WriteAllTextAsync(service, $"""
            [Unit]
            Description={job.Description}
            After=network-online.target docker.service
            Wants=network-online.target

            [Service]
            Type=oneshot
            Environment=FEATHERCLI_NO_ANIMATION=1
            ExecStart={exe} {job.Args}
            Nice=10

            """);
        var calendar = schedule == Schedule.Weekly ? $"Sun *-*-* {job.Time}:00" : $"*-*-* {job.Time}:00";
        await File.WriteAllTextAsync(timer, $"""
            [Unit]
            Description={job.Description} ({schedule.ToString().ToLowerInvariant()})

            [Timer]
            OnCalendar={calendar}
            RandomizedDelaySec=30m
            Persistent=true

            [Install]
            WantedBy=timers.target

            """);
        await Shell.RunAsync("systemctl", new[] { "daemon-reload" }, log);
        var r = await Shell.RunAsync("systemctl", new[] { "enable", "--now", $"{job.Unit}.timer" }, log);
        if (!r.Ok) throw new InstallerException($"Could not enable {job.Unit}.timer.", $"systemctl status {job.Unit}.timer");
        log($"{job.Description}: {schedule.ToString().ToLowerInvariant()} around {job.Time}");
    }

    public static async Task<string?> NextRunAsync(Job job)
    {
        if (!TimerActive(job)) return null;
        var r = await Shell.RunAsync("systemctl", new[] { "show", $"{job.Unit}.timer", "-p", "NextElapseUSecRealtime", "--value" });
        var v = r.Output.Trim();
        return r.Ok && v.Length > 0 && v != "n/a" ? v : null;
    }

    /// <summary>Deletes the oldest panel backups beyond the retention count. Migrations are never touched.</summary>
    public static IReadOnlyList<string> Prune(InstallerConfig config, Action<string> log)
    {
        var keep = Keep(config);
        var removed = new List<string>();
        foreach (var old in PanelBackupService.List().Where(a => a.Kind == ArchiveKind.Backup).OrderByDescending(a => a.Created).Skip(keep))
        {
            File.Delete(old.Path);
            var meta = old.Path[..^".tar.gz".Length] + ".meta.json";
            if (File.Exists(meta)) File.Delete(meta);
            removed.Add(old.Name);
            log($"Removed old backup {old.Name} (keeping {keep})");
        }
        return removed;
    }
}
