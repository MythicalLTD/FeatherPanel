namespace FeatherCli.Installer.Core;

/// <summary>
/// KEY="value" files such as /var/www/featherpanel/.env. Updates keys in place and keeps everything else,
/// so writing Cloudflare settings never wipes DOCKER_UPDATER_TOKEN (install.bash overwrote the whole file).
/// </summary>
public static class EnvFile
{
    public static Dictionary<string, string> Read(string? path = null)
    {
        path ??= InstallerPaths.EnvFile;
        var result = new Dictionary<string, string>(StringComparer.Ordinal);
        if (!File.Exists(path)) return result;
        foreach (var raw in File.ReadAllLines(path))
        {
            var line = raw.Trim();
            if (line.Length == 0 || line.StartsWith('#')) continue;
            if (line.StartsWith("export ")) line = line[7..];
            var eq = line.IndexOf('=');
            if (eq <= 0) continue;
            result[line[..eq].Trim()] = line[(eq + 1)..].Trim().Trim('"', '\'');
        }
        return result;
    }

    public static string? Get(string key, string? path = null) =>
        Read(path).TryGetValue(key, out var v) && v.Length > 0 ? v : null;

    public static void Set(IReadOnlyDictionary<string, string?> values, string? path = null)
    {
        path ??= InstallerPaths.EnvFile;
        Directory.CreateDirectory(Path.GetDirectoryName(path)!);
        var lines = File.Exists(path) ? File.ReadAllLines(path).ToList() : new List<string>();
        foreach (var (key, value) in values)
        {
            var idx = lines.FindIndex(l => l.TrimStart().StartsWith(key + "="));
            if (value == null)
            {
                if (idx >= 0) lines.RemoveAt(idx);
                continue;
            }
            var line = $"{key}=\"{value.Replace("\"", "\\\"")}\"";
            if (idx >= 0) lines[idx] = line; else lines.Add(line);
        }
        File.WriteAllLines(path, lines);
        Unix.Chmod(path, UnixFileMode.UserRead | UnixFileMode.UserWrite);
    }
}
