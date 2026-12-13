using FeatherCli.Installer.Core;

namespace FeatherCli.Installer.Platform;

public sealed record HostStats(double Load1, int Cpus, long MemTotalMb, long MemUsedMb, long DiskTotalGb, long DiskUsedGb, TimeSpan Uptime, double CpuPercent);

public sealed record ContainerStat(string Service, string State, string Status, string Image, string Cpu, string Mem);

/// <summary>Cheap, frequently polled host numbers for the dashboard.</summary>
public static class LiveStats
{
    private static (long idle, long total)? _lastCpu;

    public static HostStats Host()
    {
        double load = 0;
        try { load = double.Parse(File.ReadAllText("/proc/loadavg").Split(' ')[0], System.Globalization.CultureInfo.InvariantCulture); } catch { }

        long total = 0, available = 0;
        try
        {
            foreach (var line in File.ReadLines("/proc/meminfo"))
            {
                var parts = line.Split(' ', StringSplitOptions.RemoveEmptyEntries);
                if (parts[0] == "MemTotal:") total = long.Parse(parts[1]) / 1024;
                else if (parts[0] == "MemAvailable:") available = long.Parse(parts[1]) / 1024;
            }
        }
        catch { }

        long diskTotal = 0, diskUsed = 0;
        try
        {
            var d = new DriveInfo("/");
            diskTotal = d.TotalSize >> 30;
            diskUsed = (d.TotalSize - d.AvailableFreeSpace) >> 30;
        }
        catch { }

        var uptime = TimeSpan.Zero;
        try { uptime = TimeSpan.FromSeconds(double.Parse(File.ReadAllText("/proc/uptime").Split(' ')[0], System.Globalization.CultureInfo.InvariantCulture)); } catch { }

        return new HostStats(load, Environment.ProcessorCount, total, total - available, diskTotal, diskUsed, uptime, CpuPercent());
    }

    private static double CpuPercent()
    {
        try
        {
            var f = File.ReadLines("/proc/stat").First().Split(' ', StringSplitOptions.RemoveEmptyEntries).Skip(1).Select(long.Parse).ToArray();
            var idle = f[3] + (f.Length > 4 ? f[4] : 0);
            var total = f.Sum();
            var pct = 0.0;
            if (_lastCpu is { } last && total > last.total)
                pct = 100.0 * (1 - (double)(idle - last.idle) / (total - last.total));
            _lastCpu = (idle, total);
            return Math.Clamp(pct, 0, 100);
        }
        catch
        {
            return 0;
        }
    }

    public static async Task<IReadOnlyList<ContainerStat>> PanelContainersAsync()
    {
        if (!File.Exists(InstallerPaths.ComposeFile) || !Shell.CommandExists("docker")) return Array.Empty<ContainerStat>();
        var ps = await Shell.RunAsync("docker", new[] { "compose", "-f", InstallerPaths.ComposeFile, "ps", "-a", "--format", "{{.Name}}\t{{.Service}}\t{{.State}}\t{{.Status}}\t{{.Image}}" },
            workingDirectory: InstallerPaths.PanelRoot);
        var rows = ps.Output.Split('\n', StringSplitOptions.RemoveEmptyEntries).Select(l => l.Split('\t')).Where(p => p.Length == 5).ToList();
        if (rows.Count == 0) return Array.Empty<ContainerStat>();

        var stats = new Dictionary<string, (string cpu, string mem)>();
        var running = rows.Where(r => r[2] == "running").Select(r => r[0]).ToList();
        if (running.Count > 0)
        {
            var s = await Shell.RunAsync("docker", new[] { "stats", "--no-stream", "--format", "{{.Name}}\t{{.CPUPerc}}\t{{.MemUsage}}" }.Concat(running));
            foreach (var p in s.Output.Split('\n', StringSplitOptions.RemoveEmptyEntries).Select(l => l.Split('\t')).Where(p => p.Length == 3))
                stats[p[0]] = (p[1], p[2].Split('/')[0].Trim());
        }
        return rows.Select(r => new ContainerStat(r[1], r[2], r[3], r[4].Split('/').Last(),
            stats.TryGetValue(r[0], out var st) ? st.cpu : "", stats.TryGetValue(r[0], out st) ? st.mem : "")).ToList();
    }
}
