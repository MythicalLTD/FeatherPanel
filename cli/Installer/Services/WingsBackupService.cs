using System.Text.RegularExpressions;
using FeatherCli.Installer.Core;

namespace FeatherCli.Installer.Services;

public enum WingsBackupMode { Volumes, Full, UserBackupsOnly }

/// <summary>Node-level Wings backups and migration packages (port of the wings backup functions in install.bash).</summary>
public static class WingsBackupService
{
    public const string BackupDir = "/var/lib/featherpanel/wings_backup";
    public const string MigrationDir = "/var/lib/featherpanel/wings_migrations";
    public const string ConfigFile = "/etc/featherpanel/config.yml";

    public static string VolumesDir => ReadConfigValue("data") is { } d && Directory.Exists(d) ? d : "/var/lib/featherpanel/volumes";
    public static string ServerBackupsDir => ReadConfigValue("backup_directory") ?? "/var/lib/featherpanel/backups";

    private static string? ReadConfigValue(string key)
    {
        if (!File.Exists(ConfigFile)) return null;
        var m = Regex.Match(File.ReadAllText(ConfigFile), $@"(?m)^\s*{key}:\s*""?([^""#\r\n]+)""?");
        return m.Success ? m.Groups[1].Value.Trim() : null;
    }

    public static IReadOnlyList<ArchiveFile> List()
    {
        var files = new List<ArchiveFile>();
        foreach (var (dir, kind) in new[] { (BackupDir, ArchiveKind.Backup), (MigrationDir, ArchiveKind.Migration) })
        {
            if (!Directory.Exists(dir)) continue;
            foreach (var f in Directory.GetFiles(dir, "*.tar.gz"))
            {
                var info = new FileInfo(f);
                files.Add(new ArchiveFile(info.FullName, kind, info.Length, info.LastWriteTime));
            }
        }
        return files.OrderByDescending(f => f.Created).ToList();
    }

    private static async Task<bool> CliSupportsNodeBackupAsync() =>
        Shell.CommandExists("featherwings") && await Shell.SucceedsAsync("featherwings", "node-backup", "--help");

    private static async Task<bool> StopAsync(Action<string> log)
    {
        if (!await Shell.ServiceActiveAsync("featherwings")) return false;
        log("Stopping featherwings for a consistent copy");
        await Shell.RunAsync("systemctl", new[] { "stop", "featherwings" }, log);
        return true;
    }

    private static Task StartAsync(Action<string> log) => Shell.RunAsync("systemctl", new[] { "start", "featherwings" }, log);

    public static async Task<string> CreateAsync(ArchiveKind kind, WingsBackupMode mode, bool stopService, Action<string> log, Action<string> note)
    {
        var dir = kind == ArchiveKind.Backup ? BackupDir : MigrationDir;
        Directory.CreateDirectory(dir);
        var stopped = stopService && await StopAsync(log);
        try
        {
            if (await CliSupportsNodeBackupAsync())
            {
                var args = kind == ArchiveKind.Backup
                    ? new[] { "node-backup", "create", "--mode", ModeArg(mode) }
                    : new[] { "node-backup", "export", "--out", MigrationDir };
                if ((await Shell.RunAsync("featherwings", args, log)).Ok) return dir;
                log("featherwings node-backup failed; falling back to tar");
            }

            var name = $"featherwings_{(kind == ArchiveKind.Backup ? "backup" : "migration")}_{DateTime.Now:yyyyMMdd_HHmmss}.tar.gz";
            var target = Path.Combine(dir, name);
            var stage = Directory.CreateTempSubdirectory("featherwings-backup-").FullName;
            try
            {
                if (kind == ArchiveKind.Migration) mode = WingsBackupMode.Full;
                await File.WriteAllTextAsync(Path.Combine(stage, kind == ArchiveKind.Backup ? "backup_info.txt" : "migration_info.txt"),
                    $"FeatherWings Node {(kind == ArchiveKind.Backup ? "Backup" : "Migration")}\nMode: {ModeArg(mode)}\nCreated: {DateTimeOffset.Now:O}\n" +
                    $"Hostname: {Environment.MachineName}\nVolumes: {VolumesDir}\nBackups: {ServerBackupsDir}\nConfig: {ConfigFile}\n");

                // Symlink the sources into the staging dir and let tar follow them (-h): no full copy needed.
                if (mode is WingsBackupMode.Volumes or WingsBackupMode.Full)
                {
                    if (!Directory.Exists(VolumesDir)) throw new InstallerException($"Volumes directory not found: {VolumesDir}");
                    File.CreateSymbolicLink(Path.Combine(stage, "volumes"), VolumesDir);
                }
                if (mode is WingsBackupMode.UserBackupsOnly or WingsBackupMode.Full && Directory.Exists(ServerBackupsDir))
                    File.CreateSymbolicLink(Path.Combine(stage, "backups"), ServerBackupsDir);
                if (mode == WingsBackupMode.Full && File.Exists(ConfigFile))
                {
                    Directory.CreateDirectory(Path.Combine(stage, "config"));
                    File.Copy(ConfigFile, Path.Combine(stage, "config", "config.yml"));
                }

                note("archiving");
                var r = await Shell.RunAsync("tar", new[] { "-czhf", target, "-C", stage, "." }, log);
                if (!r.Ok) throw new InstallerException("tar failed while writing the archive.", "Check free disk space.");
                Unix.Chmod(target, UnixFileMode.UserRead | UnixFileMode.UserWrite);
                note(PanelBackupService.Size(new FileInfo(target).Length));
                return target;
            }
            finally
            {
                Directory.Delete(stage, true);
            }
        }
        finally
        {
            if (stopped) await StartAsync(log);
        }
    }

    public static async Task RestoreAsync(string archive, Action<string> log, Action<string> note)
    {
        var stopped = await StopAsync(log);
        try
        {
            if (await CliSupportsNodeBackupAsync() &&
                (await Shell.RunAsync("featherwings", new[] { "node-backup", "import", "--file", archive }, log)).Ok)
                return;

            var stage = Directory.CreateTempSubdirectory("featherwings-restore-").FullName;
            try
            {
                note("extracting");
                if (!(await Shell.RunAsync("tar", new[] { "-xzf", archive, "-C", stage }, log)).Ok)
                    throw new InstallerException("The archive could not be extracted.");
                async Task CopyTree(string from, string to)
                {
                    if (!Directory.Exists(from)) return;
                    Directory.CreateDirectory(to);
                    note($"restoring {to}");
                    await Shell.RunAsync("cp", new[] { "-a", from + "/.", to + "/" }, log);
                }
                await CopyTree(Path.Combine(stage, "volumes"), VolumesDir);
                await CopyTree(Path.Combine(stage, "backups"), ServerBackupsDir);
                var cfg = Path.Combine(stage, "config", "config.yml");
                if (File.Exists(cfg))
                {
                    Directory.CreateDirectory(Path.GetDirectoryName(ConfigFile)!);
                    if (File.Exists(ConfigFile)) File.Copy(ConfigFile, ConfigFile + $".bak.{DateTime.Now:yyyyMMddHHmmss}");
                    File.Copy(cfg, ConfigFile, overwrite: true);
                    log("config.yml restored (previous one kept as .bak)");
                }
            }
            finally
            {
                Directory.Delete(stage, true);
            }
        }
        finally
        {
            if (stopped || File.Exists(ConfigFile)) await StartAsync(log);
        }
    }

    private static string ModeArg(WingsBackupMode m) => m switch
    {
        WingsBackupMode.Full => "full",
        WingsBackupMode.UserBackupsOnly => "user_backups_only",
        _ => "volumes",
    };
}
