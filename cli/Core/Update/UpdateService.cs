using System.Reflection;
using System.Runtime.InteropServices;
using System.Security.Cryptography;
using Newtonsoft.Json;

namespace FeatherCli.Core.Update;

public sealed class UpdateManifest
{
    [JsonProperty("channel")]
    public string Channel { get; set; } = "";

    [JsonProperty("version")]
    public string Version { get; set; } = "";

    [JsonProperty("commit")]
    public string Commit { get; set; } = "";

    [JsonProperty("assets")]
    public Dictionary<string, string> Assets { get; set; } = new();
}

public sealed class UpdateCheckResult
{
    public required UpdateManifest Manifest { get; init; }
    public required bool UpdateAvailable { get; init; }
}

public sealed class UpdateService
{
    public const string ManifestName = "feathercli-version.json";
    private const string ReleasesBase = "https://github.com/mythicalltd/featherpanel/releases/";
    private static readonly TimeSpan NoticeInterval = TimeSpan.FromHours(24);

    private readonly HttpClient _http;
    private readonly string _stateFile;

    public UpdateService(HttpClient http, string configDirectory)
    {
        _http = http;
        if (!_http.DefaultRequestHeaders.UserAgent.Any())
        {
            _http.DefaultRequestHeaders.UserAgent.ParseAdd($"FeatherCli/{CurrentVersion}");
        }
        _stateFile = Path.Combine(configDirectory, "update-check.json");
    }

    public static string CurrentVersion =>
        Assembly.GetExecutingAssembly()
            .GetCustomAttribute<AssemblyInformationalVersionAttribute>()?
            .InformationalVersion ?? "0.0.0";

    public static string CurrentChannel => Metadata("FeatherChannel") ?? "stable";

    public static string CurrentCommit => Metadata("FeatherCommit") ?? "unknown";

    private static string? Metadata(string key) =>
        Assembly.GetExecutingAssembly()
            .GetCustomAttributes<AssemblyMetadataAttribute>()
            .FirstOrDefault(a => a.Key == key)?.Value;

    public static string ReleaseUrl(string channel, string file)
    {
        // FEATHERCLI_UPDATE_URL points at a mirror laid out as <url>/<channel>/<file>.
        var mirror = Environment.GetEnvironmentVariable("FEATHERCLI_UPDATE_URL");
        if (!string.IsNullOrWhiteSpace(mirror))
        {
            return $"{mirror.TrimEnd('/')}/{channel}/{file}";
        }
        return ReleasesBase + (channel == "dev" ? "download/featherpanel-nightly/" : "latest/download/") + file;
    }

    /// <summary>Release asset name for the running OS and CPU, e.g. feathercli-linux-x64 or feathercli-win-arm64.exe.</summary>
    public static string? AssetName()
    {
        string os;
        if (OperatingSystem.IsWindows()) os = "win";
        else if (OperatingSystem.IsMacOS()) os = "osx";
        else if (OperatingSystem.IsLinux()) os = "linux";
        else return null;

        var arch = RuntimeInformation.ProcessArchitecture switch
        {
            Architecture.X64 => "x64",
            Architecture.Arm64 => "arm64",
            Architecture.X86 when os == "win" => "x86",
            Architecture.Arm when os == "linux" => "arm",
            _ => null,
        };
        if (arch == null) return null;
        return $"feathercli-{os}-{arch}" + (os == "win" ? ".exe" : "");
    }

    /// <summary>Name of the APT package that owns the running binary, if it was installed from a .deb.</summary>
    public static string? AptPackage()
    {
        var path = Environment.ProcessPath;
        if (path == null || !OperatingSystem.IsLinux() || !path.StartsWith("/usr/", StringComparison.Ordinal))
        {
            return null;
        }
        var name = Path.GetFileName(path);
        return File.Exists($"/usr/share/doc/{name}/copyright") ? name : null;
    }

    public async Task<UpdateCheckResult> CheckAsync(string channel, CancellationToken ct = default)
    {
        var json = await _http.GetStringAsync(ReleaseUrl(channel, ManifestName), ct);
        var manifest = JsonConvert.DeserializeObject<UpdateManifest>(json)
            ?? throw new InvalidOperationException("Release manifest is empty.");
        return new UpdateCheckResult { Manifest = manifest, UpdateAvailable = IsNewer(manifest, channel) };
    }

    private static bool IsNewer(UpdateManifest remote, string channel)
    {
        if (channel != CurrentChannel)
        {
            return true;
        }
        if (channel == "dev")
        {
            return !string.IsNullOrEmpty(remote.Commit) && !string.Equals(remote.Commit, CurrentCommit, StringComparison.OrdinalIgnoreCase);
        }
        var local = ParseVersion(CurrentVersion);
        var latest = ParseVersion(remote.Version);
        if (local != null && latest != null)
        {
            return latest > local;
        }
        return !string.Equals(remote.Version.TrimStart('v'), CurrentVersion.Split('+')[0], StringComparison.OrdinalIgnoreCase);
    }

    private static Version? ParseVersion(string value)
    {
        var core = value.TrimStart('v').Split('+', '-', '~')[0];
        return Version.TryParse(core, out var v) ? v : null;
    }

    /// <summary>Downloads the binary for this platform, checks its SHA-256 against the manifest and swaps it in place of the running executable.</summary>
    public async Task<string> InstallAsync(UpdateManifest manifest, string channel, CancellationToken ct = default)
    {
        var asset = AssetName() ?? throw new PlatformNotSupportedException(
            $"No FeatherCLI build for {RuntimeInformation.OSDescription} {RuntimeInformation.ProcessArchitecture}.");
        if (!manifest.Assets.TryGetValue(asset, out var expectedHash))
        {
            throw new InvalidOperationException($"The {channel} release has no {asset}.");
        }

        var target = Environment.ProcessPath ?? throw new InvalidOperationException("Cannot locate the running executable.");
        var directory = Path.GetDirectoryName(target)!;
        var download = Path.Combine(directory, $".{Path.GetFileName(target)}.{Guid.NewGuid():N}.new");

        try
        {
            await using (var response = await _http.GetStreamAsync(ReleaseUrl(channel, asset), ct))
            await using (var file = File.Create(download))
            {
                await response.CopyToAsync(file, ct);
            }

            string actualHash;
            await using (var file = File.OpenRead(download))
            {
                actualHash = Convert.ToHexString(await SHA256.HashDataAsync(file, ct));
            }
            if (!string.Equals(actualHash, expectedHash, StringComparison.OrdinalIgnoreCase))
            {
                throw new InvalidOperationException($"Checksum mismatch for {asset}; the download was discarded.");
            }

            if (OperatingSystem.IsWindows())
            {
                // A running .exe cannot be overwritten, but it can be renamed out of the way.
                var old = target + ".old";
                if (File.Exists(old)) File.Delete(old);
                File.Move(target, old);
                File.Move(download, target);
            }
            else
            {
                File.SetUnixFileMode(download,
                    UnixFileMode.UserRead | UnixFileMode.UserWrite | UnixFileMode.UserExecute |
                    UnixFileMode.GroupRead | UnixFileMode.GroupExecute |
                    UnixFileMode.OtherRead | UnixFileMode.OtherExecute);
                File.Move(download, target, overwrite: true);
            }
        }
        finally
        {
            if (File.Exists(download)) File.Delete(download);
        }

        TryWriteState(new UpdateState { LastCheck = DateTime.UtcNow });
        return target;
    }

    /// <summary>Removes the executable a previous Windows update renamed aside.</summary>
    public static void CleanupPreviousUpdate()
    {
        var path = Environment.ProcessPath;
        if (path == null || !OperatingSystem.IsWindows()) return;
        try
        {
            if (File.Exists(path + ".old")) File.Delete(path + ".old");
        }
        catch (IOException) { }
        catch (UnauthorizedAccessException) { }
    }

    /// <summary>
    /// Returns a one-line "update available" notice at most once a day, or null.
    /// Never throws: network or disk problems just mean no notice.
    /// </summary>
    public async Task<string?> GetNoticeAsync(CancellationToken ct)
    {
        try
        {
            var state = ReadState();
            if (state.LastCheck is { } last && DateTime.UtcNow - last < NoticeInterval)
            {
                return null;
            }
            var channel = CurrentChannel;
            var result = await CheckAsync(channel, ct);
            TryWriteState(new UpdateState { LastCheck = DateTime.UtcNow });
            if (!result.UpdateAvailable) return null;

            var command = Path.GetFileNameWithoutExtension(Environment.ProcessPath) ?? "feathercli";
            var pkg = AptPackage();
            var how = pkg != null
                ? $"sudo apt update && sudo apt install --only-upgrade {pkg}"
                : $"{command} update";
            return $"A new FeatherCLI {channel} build is available ({result.Manifest.Version}). Run: {how}";
        }
        catch (Exception)
        {
            return null;
        }
    }

    private sealed class UpdateState
    {
        [JsonProperty("last_check")]
        public DateTime? LastCheck { get; set; }
    }

    private UpdateState ReadState()
    {
        try
        {
            return File.Exists(_stateFile)
                ? JsonConvert.DeserializeObject<UpdateState>(File.ReadAllText(_stateFile)) ?? new UpdateState()
                : new UpdateState();
        }
        catch (Exception)
        {
            return new UpdateState();
        }
    }

    private void TryWriteState(UpdateState state)
    {
        try
        {
            Directory.CreateDirectory(Path.GetDirectoryName(_stateFile)!);
            File.WriteAllText(_stateFile, JsonConvert.SerializeObject(state));
        }
        catch (Exception) { }
    }
}
