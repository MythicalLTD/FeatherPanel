using System.Collections.Concurrent;
using FeatherCli.Installer.Core;

namespace FeatherCli.Installer.Services;

public sealed record ArchiveDetails(IReadOnlyDictionary<string, string> Info, IReadOnlyList<string> Volumes, bool HasConfig);

public sealed record VerifyResult(bool Ok, string Message, DateTime At);

/// <summary>Reads what is inside a backup tarball and checks it is intact.</summary>
public static class ArchiveInspector
{
    private static readonly ConcurrentDictionary<string, (DateTime Mtime, ArchiveDetails Details)> Cache = new();
    private static readonly ConcurrentDictionary<string, VerifyResult> Verified = new();

    public static bool IsPanel(ArchiveFile a) => a.Name.StartsWith("featherpanel_");

    public static VerifyResult? LastVerify(string path) => Verified.TryGetValue(path, out var v) ? v : null;

    public static ArchiveDetails? Cached(string path) =>
        Cache.TryGetValue(path, out var hit) && File.Exists(path) && hit.Mtime == File.GetLastWriteTimeUtc(path) ? hit.Details : null;

    /// <summary>
    /// Panel archives are small (a handful of nested volume tarballs), so they are listed in full.
    /// Wings archives hold every server's files: only the info file is read, and tar stops at the first match.
    /// </summary>
    public static async Task<ArchiveDetails> DetailsAsync(ArchiveFile archive, CancellationToken ct = default)
    {
        if (Cached(archive.Path) is { } hit) return hit;
        var mtime = File.GetLastWriteTimeUtc(archive.Path);

        string infoText;
        var volumes = new List<string>();
        var hasConfig = false;
        if (IsPanel(archive))
        {
            var list = await Shell.RunAsync("tar", new[] { "-tzf", archive.Path }, ct: ct);
            var entries = list.Output.Split('\n', StringSplitOptions.RemoveEmptyEntries | StringSplitOptions.TrimEntries);
            foreach (var e in entries)
            {
                var name = e.StartsWith("./") ? e[2..] : e;
                if (name.StartsWith("volumes/") && name.EndsWith(".tar.gz")) volumes.Add(name["volumes/".Length..^".tar.gz".Length]);
                if (name.StartsWith("config/") && name.Length > "config/".Length) hasConfig = true;
            }
            var infoName = entries.FirstOrDefault(e => e.EndsWith("backup_info.txt") || e.EndsWith("migration_info.txt"));
            infoText = infoName == null ? "" : (await Shell.RunAsync("tar", new[] { "-xzOf", archive.Path, infoName }, ct: ct)).Output;
        }
        else
        {
            infoText = (await Shell.RunAsync("tar", new[] { "-xzOf", archive.Path, "--wildcards", "--occurrence=1", "*_info.txt" }, ct: ct)).Output;
        }

        var info = new Dictionary<string, string>();
        foreach (var line in infoText.Split('\n'))
        {
            var i = line.IndexOf(':');
            if (i > 0 && i < 40) info.TryAdd(line[..i].Trim(), line[(i + 1)..].Trim());
        }
        var details = new ArchiveDetails(info, volumes, hasConfig);
        Cache[archive.Path] = (mtime, details);
        return details;
    }

    /// <summary>
    /// Reads the whole archive once (gzip CRC and tar structure fail on any damage). Panel backups must also
    /// contain the database volume. The listing is counted in the pipe so huge Wings archives never hit memory.
    /// </summary>
    public static async Task<VerifyResult> VerifyAsync(ArchiveFile archive, Action<string> log)
    {
        const string script = "set -o pipefail; tar -tzf \"$1\" | awk '/mariadb_data/ { db = 1 } END { print NR, db + 0 }'";
        var r = await Shell.RunAsync("bash", new[] { "-c", script, "verify", archive.Path }, log);
        var last = r.Output.Split('\n', StringSplitOptions.RemoveEmptyEntries).LastOrDefault()?.Split(' ') ?? Array.Empty<string>();
        VerifyResult result;
        if (!r.Ok)
            result = new(false, "damaged: gzip or tar could not read it to the end", DateTime.Now);
        else if (IsPanel(archive) && last is [_, "0"])
            result = new(false, "no database volume (mariadb_data) inside", DateTime.Now);
        else
            result = new(true, $"intact · {(last.Length > 0 ? last[0] : "?")} entries", DateTime.Now);
        Verified[archive.Path] = result;
        log(result.Message);
        return result;
    }
}
