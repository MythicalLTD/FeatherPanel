namespace FeatherCli.Installer.Core;

/// <summary>
/// Reads and writes /var/www/featherpanel/.featherpanel.conf (KEY=value lines), the file install.bash keeps
/// its preferences in. Unknown keys and comments are preserved on save.
/// </summary>
public sealed class InstallerConfig
{
    private readonly List<string> _lines = new();
    private readonly Dictionary<string, string> _values = new(StringComparer.Ordinal);

    public string Path { get; }

    private InstallerConfig(string path) => Path = path;

    public static InstallerConfig Load(string? path = null)
    {
        path ??= InstallerPaths.ConfigFile;
        var config = new InstallerConfig(path);
        if (!File.Exists(path)) return config;

        foreach (var line in File.ReadAllLines(path))
        {
            config._lines.Add(line);
            var trimmed = line.Trim();
            if (trimmed.Length == 0 || trimmed.StartsWith('#')) continue;
            var eq = trimmed.IndexOf('=');
            if (eq <= 0) continue;
            var key = trimmed[..eq].Trim();
            var value = trimmed[(eq + 1)..].Trim().Trim('"', '\'');
            config._values[key] = value;
        }

        // Same migrations install.bash's load_config applies.
        if (!config._values.ContainsKey("PANEL_PORT") && config._values.TryGetValue("FRONTEND_PORT", out var legacyPort))
            config._values["PANEL_PORT"] = legacyPort;
        return config;
    }

    public string Get(string key, string fallback = "") =>
        _values.TryGetValue(key, out var v) && v.Length > 0 ? v : fallback;

    public bool GetBool(string key) => Get(key).Equals("yes", StringComparison.OrdinalIgnoreCase)
                                       || Get(key).Equals("true", StringComparison.OrdinalIgnoreCase);

    public void Set(string key, string value) => _values[key] = value;

    public int PanelPort
    {
        get => int.TryParse(Get("PANEL_PORT"), out var p) && p is >= 1 and <= 65535 ? p : InstallerPaths.DefaultPanelPort;
        set => Set("PANEL_PORT", value.ToString());
    }

    public string RegistryBase => Get("IMAGE_REGISTRY", "ghcr") switch
    {
        "docker" => "docker.io",
        "quay" => "quay.io",
        "custom" => Get("CUSTOM_REGISTRY_URL", "ghcr.io"),
        _ => "ghcr.io",
    };

    public void Save()
    {
        var written = new HashSet<string>(StringComparer.Ordinal);
        var output = new List<string>();
        foreach (var line in _lines)
        {
            var trimmed = line.Trim();
            var eq = trimmed.IndexOf('=');
            if (trimmed.StartsWith('#') || eq <= 0)
            {
                output.Add(line);
                continue;
            }
            var key = trimmed[..eq].Trim();
            if (_values.TryGetValue(key, out var value))
            {
                output.Add($"{key}={Quote(value)}");
                written.Add(key);
            }
            else
            {
                output.Add(line);
            }
        }

        if (output.Count == 0) output.Add("# FeatherPanel Configuration (written by feathercli install)");
        foreach (var (key, value) in _values)
            if (!written.Contains(key)) output.Add($"{key}={Quote(value)}");

        Directory.CreateDirectory(System.IO.Path.GetDirectoryName(Path)!);
        File.WriteAllLines(Path, output);
        if (!OperatingSystem.IsWindows())
            File.SetUnixFileMode(Path, UnixFileMode.UserRead | UnixFileMode.UserWrite);
    }

    private static string Quote(string value) =>
        value.Length == 0 || value.Any(char.IsWhiteSpace) || value.Contains('/') ? $"\"{value}\"" : value;
}
