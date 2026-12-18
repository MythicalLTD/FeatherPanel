using System.Net.Sockets;
using System.Runtime.InteropServices;
using FeatherCli.Installer.Core;

namespace FeatherCli.Installer.Platform;

public enum EolStatus { Supported, Warning, Extended, Eol, Unknown }

public sealed record DockerStatus(bool Installed, bool DaemonRunning, bool ComposeWorks, string? Version);

public sealed class SystemInfo
{
    public string OsId { get; private init; } = "unknown";
    public string OsVersion { get; private init; } = "unknown";
    public string OsPrettyName { get; private init; } = "Unknown";
    public string Machine { get; private init; } = RuntimeInformation.OSArchitecture.ToString();
    public string Kernel { get; private init; } = "unknown";
    public string Virtualization { get; private init; } = "unknown";
    public bool HasIpv6 { get; private init; }
    public long MemoryMb { get; private init; }
    public long DiskFreeGb { get; private init; }
    public EolStatus Eol { get; private init; } = EolStatus.Unknown;
    public DateOnly? EolDate { get; private init; }
    public DateOnly? ExtendedEolDate { get; private init; }
    public DockerStatus Docker { get; private init; } = new(false, false, false, null);

    public bool IsSupportedOs => (OsId, OsVersion) switch
    {
        ("debian", "11" or "12" or "13") => true,
        ("ubuntu" or "ubuntu-server", "20.04" or "22.04" or "24.04" or "25.04" or "25.10" or "26.04") => true,
        _ => false,
    };

    public bool IsArm64 => Machine is "aarch64" or "arm64";
    public bool IsLegacyArm => Machine is "armv7l" or "armv6l";
    public bool IsX64 => Machine is "x86_64" or "amd64";

    /// <summary>OpenVZ and LXC cannot run Docker reliably; install.bash refuses them too.</summary>
    public bool IsIncompatibleVirtualization => Virtualization is "openvz" or "ovz" or "openvz7" or "lxc" or "lxc-libvirt" or "vz";

    public static async Task<SystemInfo> DetectAsync()
    {
        var osRelease = ReadOsRelease();
        var osId = osRelease.GetValueOrDefault("ID", "unknown");
        var osVersion = osRelease.GetValueOrDefault("VERSION_ID", "unknown");
        var (eol, eolDate, extDate) = EvaluateEol(osId, osVersion, DateOnly.FromDateTime(DateTime.UtcNow));

        var machine = (await Shell.RunAsync("uname", new[] { "-m" })).Output.Trim();
        var kernel = (await Shell.RunAsync("uname", new[] { "-r" })).Output.Trim();

        var virt = "unknown";
        if (Shell.CommandExists("systemd-detect-virt"))
        {
            var r = await Shell.RunAsync("systemd-detect-virt", Array.Empty<string>());
            virt = string.IsNullOrWhiteSpace(r.Output) ? "none" : r.Output.Trim();
        }
        else if (Directory.Exists("/proc/vz") && !Directory.Exists("/proc/bc"))
        {
            virt = "openvz";
        }

        return new SystemInfo
        {
            OsId = osId,
            OsVersion = osVersion,
            OsPrettyName = osRelease.GetValueOrDefault("PRETTY_NAME", $"{osId} {osVersion}"),
            Machine = string.IsNullOrEmpty(machine) ? RuntimeInformation.OSArchitecture.ToString().ToLowerInvariant() : machine,
            Kernel = kernel,
            Virtualization = virt,
            HasIpv6 = File.Exists("/proc/net/if_inet6"),
            MemoryMb = ReadMemoryMb(),
            DiskFreeGb = ReadDiskFreeGb(),
            Eol = eol,
            EolDate = eolDate,
            ExtendedEolDate = extDate,
            Docker = await DetectDockerAsync(),
        };
    }

    public static async Task<DockerStatus> DetectDockerAsync()
    {
        if (!Shell.CommandExists("docker")) return new DockerStatus(false, false, false, null);
        var version = (await Shell.RunAsync("docker", new[] { "--version" })).Output.Trim();
        var daemon = await Shell.SucceedsAsync("docker", "info");
        var compose = daemon && await Shell.SucceedsAsync("docker", "compose", "version");
        return new DockerStatus(true, daemon, compose, version);
    }

    /// <summary>EOL table copied from install.bash check_eol_status.</summary>
    public static (EolStatus, DateOnly?, DateOnly?) EvaluateEol(string os, string version, DateOnly today)
    {
        (string? eol, string? ext) dates = (os, version) switch
        {
            ("debian", "11") => ("2024-08-14", "2026-08-31"),
            ("debian", "12") => ("2026-06-10", "2028-06-30"),
            ("debian", "13") => ("2028-08-09", "2030-06-30"),
            ("ubuntu" or "ubuntu-server", "20.04") => ("2025-05-01", "2030-04-01"),
            ("ubuntu" or "ubuntu-server", "22.04") => ("2027-06-01", "2032-05-01"),
            ("ubuntu" or "ubuntu-server", "24.04") => ("2029-06-01", "2034-05-01"),
            ("ubuntu" or "ubuntu-server", "25.04") => ("2026-01-15", null),
            ("ubuntu" or "ubuntu-server", "25.10") => ("2026-07-01", null),
            ("ubuntu" or "ubuntu-server", "26.04") => ("2031-05-01", "2036-05-01"),
            _ => (null, null),
        };
        if (dates.eol == null) return (EolStatus.Unknown, null, null);

        var eolDate = DateOnly.Parse(dates.eol);
        DateOnly? extDate = dates.ext == null ? null : DateOnly.Parse(dates.ext);

        if (today >= eolDate)
            return (extDate is { } e && today < e ? EolStatus.Extended : EolStatus.Eol, eolDate, extDate);
        if (eolDate.DayNumber - today.DayNumber < 90)
            return (EolStatus.Warning, eolDate, extDate);
        return (EolStatus.Supported, eolDate, extDate);
    }

    public static async Task<(string? V4, string? V6)> DetectPublicIpsAsync()
    {
        async Task<string?> Fetch(AddressFamily family, params string[] urls)
        {
            foreach (var url in urls)
            {
                try
                {
                    using var handler = new SocketsHttpHandler
                    {
                        ConnectCallback = async (ctx, ct) =>
                        {
                            var socket = new Socket(family, SocketType.Stream, ProtocolType.Tcp);
                            try
                            {
                                await socket.ConnectAsync(ctx.DnsEndPoint, ct);
                                return new NetworkStream(socket, ownsSocket: true);
                            }
                            catch
                            {
                                socket.Dispose();
                                throw;
                            }
                        },
                    };
                    using var http = new HttpClient(handler) { Timeout = TimeSpan.FromSeconds(8) };
                    http.DefaultRequestHeaders.UserAgent.ParseAdd("curl/8");
                    var ip = (await http.GetStringAsync(url)).Trim();
                    if (System.Net.IPAddress.TryParse(ip, out var parsed) && parsed.AddressFamily == family)
                        return ip;
                }
                catch
                {
                    // try the next provider
                }
            }
            return null;
        }

        var v4 = Fetch(AddressFamily.InterNetwork, "https://ifconfig.me/ip", "https://ipinfo.io/ip");
        var v6 = Fetch(AddressFamily.InterNetworkV6, "https://ifconfig.co/ip");
        return (await v4, await v6);
    }

    private static Dictionary<string, string> ReadOsRelease()
    {
        var result = new Dictionary<string, string>();
        if (!File.Exists("/etc/os-release")) return result;
        foreach (var line in File.ReadAllLines("/etc/os-release"))
        {
            var eq = line.IndexOf('=');
            if (eq <= 0) continue;
            result[line[..eq]] = line[(eq + 1)..].Trim('"');
        }
        return result;
    }

    private static long ReadMemoryMb()
    {
        try
        {
            var line = File.ReadLines("/proc/meminfo").FirstOrDefault(l => l.StartsWith("MemTotal:"));
            var kb = long.Parse(line!.Split(' ', StringSplitOptions.RemoveEmptyEntries)[1]);
            return kb / 1024;
        }
        catch
        {
            return 0;
        }
    }

    private static long ReadDiskFreeGb()
    {
        try
        {
            var root = Directory.Exists("/var") ? "/var" : "/";
            return new DriveInfo(root).AvailableFreeSpace / 1024 / 1024 / 1024;
        }
        catch
        {
            return 0;
        }
    }
}
