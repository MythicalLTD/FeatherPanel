using FeatherCli.Installer.Core;

namespace FeatherCli.Installer.Services;

public enum ArchiveKind { Backup, Migration }

public sealed record ArchiveFile(string Path, ArchiveKind Kind, long Size, DateTime Created)
{
    public string Name => System.IO.Path.GetFileName(Path);
}

/// <summary>
/// Panel backups and migration packages. Both are the same tarball: every featherpanel_* Docker volume
/// (raw MariaDB files included) plus docker-compose.yml and .env. Format is compatible with install.bash.
/// </summary>
public static class PanelBackupService
{
    public static readonly string MigrationDir = InstallerPaths.PanelRoot + "/migrations";
    private static readonly string[] KnownVolumes =
    {
        "featherpanel_mariadb_data", "featherpanel_redis_data", "featherpanel_featherpanel_attachments",
        "featherpanel_featherpanel_config", "featherpanel_featherpanel_snapshots", "featherpanel_featherpanel_data",
    };

    public static IReadOnlyList<ArchiveFile> List(bool includeHomeDirs = false)
    {
        var found = new List<ArchiveFile>();
        void Scan(string dir, string pattern, ArchiveKind kind, SearchOption depth)
        {
            if (!Directory.Exists(dir)) return;
            try
            {
                foreach (var f in Directory.EnumerateFiles(dir, pattern, depth))
                {
                    var info = new FileInfo(f);
                    if (found.All(x => x.Path != info.FullName))
                        found.Add(new ArchiveFile(info.FullName, kind, info.Length, info.LastWriteTime));
                }
            }
            catch (UnauthorizedAccessException) { }
        }

        Scan(InstallerPaths.BackupDir, "featherpanel_backup_*.tar.gz", ArchiveKind.Backup, SearchOption.TopDirectoryOnly);
        Scan(MigrationDir, "featherpanel_migration_*.tar.gz", ArchiveKind.Migration, SearchOption.TopDirectoryOnly);
        if (includeHomeDirs)
        {
            Scan("/root", "featherpanel_migration_*.tar.gz", ArchiveKind.Migration, SearchOption.TopDirectoryOnly);
            if (Directory.Exists("/home"))
                foreach (var home in Directory.GetDirectories("/home"))
                    Scan(home, "featherpanel_migration_*.tar.gz", ArchiveKind.Migration, SearchOption.TopDirectoryOnly);
        }
        return found.OrderByDescending(f => f.Created).ToList();
    }

    public static async Task<List<string>> VolumesAsync()
    {
        var volumes = new List<string>();
        foreach (var container in new[] { "featherpanel_mysql", "featherpanel_backend", "featherpanel_redis" })
        {
            var r = await Shell.RunAsync("docker", new[] { "inspect", container, "--format", "{{range .Mounts}}{{if eq .Type \"volume\"}}{{.Name}}\n{{end}}{{end}}" });
            if (r.Ok) volumes.AddRange(r.Output.Split('\n', StringSplitOptions.RemoveEmptyEntries | StringSplitOptions.TrimEntries));
        }
        if (volumes.Count == 0)
        {
            var r = await Shell.RunAsync("docker", new[] { "volume", "ls", "--format", "{{.Name}}" });
            volumes.AddRange(r.Output.Split('\n', StringSplitOptions.RemoveEmptyEntries | StringSplitOptions.TrimEntries).Where(v => v.StartsWith("featherpanel_")));
        }
        if (volumes.Count == 0) volumes.AddRange(KnownVolumes);

        var existing = new List<string>();
        foreach (var v in volumes.Distinct())
            if (await Shell.SucceedsAsync("docker", "volume", "inspect", v)) existing.Add(v);
        return existing;
    }

    public static async Task<string> CreateAsync(ArchiveKind kind, Action<string> log, Action<string> note)
    {
        var running = (await Shell.RunAsync("docker", new[] { "ps", "--format", "{{.Names}}" })).Output;
        if (!running.Contains("featherpanel_backend") && !running.Contains("featherpanel_mysql"))
            throw new InstallerException("The panel containers are not running.", "Start the panel first so its volumes can be found.");

        var dir = kind == ArchiveKind.Backup ? InstallerPaths.BackupDir : MigrationDir;
        Directory.CreateDirectory(dir);
        var name = $"featherpanel_{(kind == ArchiveKind.Backup ? "backup" : "migration")}_{DateTime.Now:yyyyMMdd_HHmmss}.tar.gz";
        var target = Path.Combine(dir, name);
        var temp = Directory.CreateTempSubdirectory("featherpanel-backup-").FullName;
        try
        {
            var volDir = Directory.CreateDirectory(Path.Combine(temp, "volumes")).FullName;
            var volumes = await VolumesAsync();
            var done = 0;
            foreach (var v in volumes)
            {
                note($"volume {++done}/{volumes.Count}: {v}");
                var r = await Shell.RunAsync("docker", new[] { "run", "--rm", "-v", $"{v}:/source:ro", "-v", $"{volDir}:/backup", "alpine", "tar", "czf", $"/backup/{v}.tar.gz", "-C", "/source", "." }, log);
                if (!r.Ok) log($"warning: could not archive {v}");
            }
            if (!Directory.EnumerateFiles(volDir, "*mariadb_data*.tar.gz").Any())
                throw new InstallerException("The database volume (mariadb_data) could not be archived.");

            var cfg = Directory.CreateDirectory(Path.Combine(temp, "config")).FullName;
            foreach (var f in new[] { InstallerPaths.ComposeFile, InstallerPaths.EnvFile })
                if (File.Exists(f)) File.Copy(f, Path.Combine(cfg, Path.GetFileName(f)));

            var version = System.Text.RegularExpressions.Regex.Match(
                File.Exists(InstallerPaths.ComposeFile) ? await File.ReadAllTextAsync(InstallerPaths.ComposeFile) : "",
                @"featherpanel-backend:(\S+)").Groups[1].Value;
            await File.WriteAllTextAsync(Path.Combine(temp, kind == ArchiveKind.Backup ? "backup_info.txt" : "migration_info.txt"),
                $"FeatherPanel {(kind == ArchiveKind.Backup ? "Backup" : "Migration Package")}\nCreated: {DateTime.Now:R}\nName: {name}\n" +
                $"Source Server: {Environment.MachineName}\nVersion: {(version.Length > 0 ? version : "unknown")}\n" +
                "Backup Method: Volume-only backup\nCreated by: feathercli install\n");
            if (kind == ArchiveKind.Migration)
                await File.WriteAllTextAsync(Path.Combine(temp, "README_MIGRATION.txt"),
                    "Copy this file to the new server (scp/rsync/SFTP) into /var/www/featherpanel/migrations/ or /root,\n" +
                    "then run: sudo feathercli install  →  Backups → Import migration package.\n");

            note("compressing");
            var tar = await Shell.RunAsync("tar", new[] { "-czf", target, "-C", temp, "." }, log);
            if (!tar.Ok) throw new InstallerException("Could not write the archive.", "Check free disk space.");
            Unix.Chmod(target, UnixFileMode.UserRead | UnixFileMode.UserWrite);
            note($"{new FileInfo(target).Length / 1048576.0:0.0} MB");
            return target;
        }
        finally
        {
            Directory.Delete(temp, recursive: true);
        }
    }

    /// <summary>Restores volumes (database first) and optionally config, then starts the stack.</summary>
    public static async Task RestoreAsync(string archive, bool restoreConfig, Action<string> log, Action<string> note)
    {
        var temp = Directory.CreateTempSubdirectory("featherpanel-restore-").FullName;
        try
        {
            note("extracting");
            if (!(await Shell.RunAsync("tar", new[] { "-xzf", archive, "-C", temp }, log)).Ok)
                throw new InstallerException("The archive could not be extracted.");
            var volDir = Path.Combine(temp, "volumes");
            var volumes = Directory.Exists(volDir) ? Directory.GetFiles(volDir, "*.tar.gz") : Array.Empty<string>();
            if (!volumes.Any(v => v.Contains("mariadb_data")))
                throw new InstallerException("This archive has no database volume (mariadb_data).");

            if (restoreConfig || !File.Exists(InstallerPaths.ComposeFile))
            {
                Directory.CreateDirectory(InstallerPaths.PanelRoot);
                foreach (var f in new[] { "docker-compose.yml", ".env" })
                {
                    var src = Path.Combine(temp, "config", f);
                    if (!File.Exists(src)) continue;
                    File.Copy(src, Path.Combine(InstallerPaths.PanelRoot, f), overwrite: true);
                    log($"Restored {f}");
                }
                if (File.Exists(InstallerPaths.EnvFile)) Unix.Chmod(InstallerPaths.EnvFile, UnixFileMode.UserRead | UnixFileMode.UserWrite);
            }
            if (!File.Exists(InstallerPaths.ComposeFile))
                throw new InstallerException("No docker-compose.yml on this server or in the archive.");

            note("stopping containers");
            await Shell.RunAsync("docker", new[] { "compose", "-f", InstallerPaths.ComposeFile, "down" }, log, workingDirectory: InstallerPaths.PanelRoot);

            var ordered = volumes.OrderBy(v => v.Contains("mariadb_data") ? 0 : 1).ToList();
            var n = 0;
            foreach (var file in ordered)
            {
                var volume = Path.GetFileName(file)[..^".tar.gz".Length];
                note($"volume {++n}/{ordered.Count}: {volume}");
                await Shell.RunAsync("docker", new[] { "volume", "rm", "-f", volume }, log);
                if (!(await Shell.RunAsync("docker", new[] { "volume", "create", volume }, log)).Ok)
                    throw new InstallerException($"Could not create volume {volume}.");
                var r = await Shell.RunAsync("docker", new[] { "run", "--rm", "-v", $"{volume}:/target", "-v", $"{volDir}:/backup:ro", "alpine", "tar", "xzf", $"/backup/{Path.GetFileName(file)}", "-C", "/target" }, log);
                if (!r.Ok)
                {
                    if (volume.Contains("mariadb_data")) throw new InstallerException("Restoring the database volume failed.");
                    log($"warning: {volume} was not restored");
                }
            }

            note("starting containers");
            await DockerPanelService.UpAsync(log);
            DockerPanelService.MarkInstalled();
        }
        finally
        {
            Directory.Delete(temp, recursive: true);
        }
    }

    public static string Size(long bytes) => bytes switch
    {
        >= 1L << 30 => $"{bytes / (double)(1L << 30):0.0} GB",
        >= 1L << 20 => $"{bytes / (double)(1L << 20):0.0} MB",
        _ => $"{bytes / 1024.0:0} KB",
    };
}
