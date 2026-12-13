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

    public static async Task<string> CreateAsync(ArchiveKind kind, Action<string> log, Action<string> note, Action<double>? progress = null)
    {
        progress ??= _ => { };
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
            note("measuring volumes");
            var volumes = await VolumesAsync();
            var sizes = new Dictionary<string, VolumeSize>();
            foreach (var v in volumes) sizes[v] = await MeasureAsync(v);
            var totalBytes = sizes.Values.Sum(x => x.Bytes);
            log($"{volumes.Count} volumes, {Size(totalBytes)} in {sizes.Values.Sum(x => x.Files):N0} files → {target}");

            // Volumes fill 0–90 % of the bar by their size on disk; packing the archive takes the rest.
            double Weight(string v) => totalBytes > 0 ? (double)Math.Max(sizes[v].Bytes, 1) / Math.Max(totalBytes, 1) : 1.0 / volumes.Count;
            var before = 0.0;
            var index = 0;
            foreach (var v in volumes)
            {
                index++;
                var size = sizes[v];
                var label = $"volume {index}/{volumes.Count}: {v}";
                note(label);
                log($"▸ {v}  {(size.Bytes > 0 ? $"{Size(size.Bytes)}, {size.Files:N0} files" : "size unknown")}");
                var clock = System.Diagnostics.Stopwatch.StartNew();
                var share = Weight(v);
                var start = before;
                var r = await RunWatchedAsync(
                    new[] { "-v", $"{v}:/source:ro", "-v", $"{volDir}:/backup", "alpine", "tar", "czf", $"/backup/{v}.tar.gz", "-C", "/source", "." },
                    log,
                    read =>
                    {
                        if (size.Bytes <= 0) return;
                        var f = Math.Min(0.99, (double)read / size.Bytes);
                        progress(0.9 * (start + share * f));
                        note($"{label} · {(int)(f * 100)}%");
                    });
                before += share;
                progress(0.9 * before);
                var archive = Path.Combine(volDir, $"{v}.tar.gz");
                if (!r.Ok) log($"✗ {v}: could not archive it (exit {r.ExitCode})");
                else log($"✓ {v} → {Size(File.Exists(archive) ? new FileInfo(archive).Length : 0)} in {clock.Elapsed.TotalSeconds:0.0}s");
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

            note("packing the archive");
            var parts = Directory.EnumerateFiles(temp, "*", SearchOption.AllDirectories).Sum(f => new FileInfo(f).Length);
            log($"packing {Size(parts)} into {Path.GetFileName(target)}");
            var packing = Shell.RunAsync("tar", new[] { "-czf", target, "-C", temp, "." }, log);
            while (!packing.IsCompleted)
            {
                await Task.WhenAny(packing, Task.Delay(400));
                var written = File.Exists(target) ? new FileInfo(target).Length : 0;
                if (parts > 0) progress(0.9 + 0.1 * Math.Min(0.99, (double)written / parts));
            }
            var tar = await packing;
            if (!tar.Ok) throw new InstallerException("Could not write the archive.", "Check free disk space.");
            Unix.Chmod(target, UnixFileMode.UserRead | UnixFileMode.UserWrite);
            progress(1);
            note($"{new FileInfo(target).Length / 1048576.0:0.0} MB");
            log($"✓ saved {target} ({Size(new FileInfo(target).Length)})");
            return target;
        }
        finally
        {
            Directory.Delete(temp, recursive: true);
        }
    }

    /// <summary>Restores volumes (database first) and optionally config, then starts the stack.</summary>
    public static async Task RestoreAsync(string archive, bool restoreConfig, Action<string> log, Action<string> note, Action<double>? progress = null)
    {
        progress ??= _ => { };
        var temp = Directory.CreateTempSubdirectory("featherpanel-restore-").FullName;
        try
        {
            note("extracting");
            log($"extracting {Path.GetFileName(archive)} ({Size(new FileInfo(archive).Length)})");
            progress(0.02);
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
            var totalBytes = Math.Max(1, ordered.Sum(f => new FileInfo(f).Length));
            var restored = 0L;
            progress(0.1);
            var n = 0;
            foreach (var file in ordered)
            {
                var volume = Path.GetFileName(file)[..^".tar.gz".Length];
                var length = new FileInfo(file).Length;
                note($"volume {++n}/{ordered.Count}: {volume}");
                log($"▸ {volume} ({Size(length)} compressed)");
                await Shell.RunAsync("docker", new[] { "volume", "rm", "-f", volume }, log);
                if (!(await Shell.RunAsync("docker", new[] { "volume", "create", volume }, log)).Ok)
                    throw new InstallerException($"Could not create volume {volume}.");
                var r = await Shell.RunAsync("docker", new[] { "run", "--rm", "-v", $"{volume}:/target", "-v", $"{volDir}:/backup:ro", "alpine", "tar", "xzf", $"/backup/{Path.GetFileName(file)}", "-C", "/target" }, log);
                if (!r.Ok)
                {
                    if (volume.Contains("mariadb_data")) throw new InstallerException("Restoring the database volume failed.");
                    log($"warning: {volume} was not restored");
                }
                else log($"✓ {volume}");
                restored += length;
                progress(0.1 + 0.8 * restored / totalBytes);
            }

            note("starting containers");
            progress(0.92);
            await DockerPanelService.UpAsync(log);
            DockerPanelService.MarkInstalled();
        }
        finally
        {
            Directory.Delete(temp, recursive: true);
        }
    }

    public readonly record struct VolumeSize(long Bytes, int Files);

    /// <summary>Bytes and files in a volume, read from its mountpoint (0 when Docker keeps it out of reach, e.g. Docker Desktop).</summary>
    public static async Task<VolumeSize> MeasureAsync(string volume)
    {
        var r = await Shell.RunAsync("docker", new[] { "volume", "inspect", "-f", "{{.Mountpoint}}", volume });
        var path = r.Ok ? r.Output.Trim() : "";
        return path.Length > 0 && Directory.Exists(path) ? Measure(path) : default;
    }

    public static VolumeSize Measure(string path)
    {
        long bytes = 0;
        var files = 0;
        var options = new EnumerationOptions { RecurseSubdirectories = true, IgnoreInaccessible = true, AttributesToSkip = FileAttributes.ReparsePoint };
        try
        {
            foreach (var f in new DirectoryInfo(path).EnumerateFiles("*", options))
            {
                bytes += f.Length;
                files++;
            }
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
        {
            // A file vanished mid-walk (a live database); the total is an estimate anyway.
        }
        return new VolumeSize(bytes, files);
    }

    /// <summary>
    /// `docker run --rm` with a name, reporting how many bytes the container's main process has read so far. The
    /// count comes from /proc/&lt;pid&gt;/io on the host (containers are host processes), so tar needs no verbose flag.
    /// </summary>
    private static async Task<ShellResult> RunWatchedAsync(string[] runArgs, Action<string> log, Action<long> onRead)
    {
        var name = $"featherpanel-backup-{Guid.NewGuid().ToString("N")[..8]}";
        var task = Shell.RunAsync("docker", new[] { "run", "--rm", "--name", name }.Concat(runArgs), log);
        int? pid = null;
        while (!task.IsCompleted)
        {
            await Task.WhenAny(task, Task.Delay(500));
            if (task.IsCompleted) break;
            if (pid == null)
            {
                var p = await Shell.RunAsync("docker", new[] { "inspect", "-f", "{{.State.Pid}}", name });
                if (p.Ok && int.TryParse(p.Output.Trim(), out var id) && id > 0) pid = id;
                continue;
            }
            if (ReadBytes(pid.Value) is { } read) onRead(read);
        }
        return await task;
    }

    /// <summary>"rchar" from /proc/&lt;pid&gt;/io: bytes the process has read, files and pipes included.</summary>
    public static long? ReadBytes(int pid)
    {
        try
        {
            return ParseRchar(File.ReadAllText($"/proc/{pid}/io"));
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
        {
            return null;
        }
    }

    public static long? ParseRchar(string io)
    {
        foreach (var line in io.Split('\n'))
            if (line.StartsWith("rchar:") && long.TryParse(line[6..].Trim(), out var v)) return v;
        return null;
    }

    public static string Size(long bytes) => bytes switch
    {
        >= 1L << 30 => $"{bytes / (double)(1L << 30):0.0} GB",
        >= 1L << 20 => $"{bytes / (double)(1L << 20):0.0} MB",
        _ => $"{bytes / 1024.0:0} KB",
    };
}
