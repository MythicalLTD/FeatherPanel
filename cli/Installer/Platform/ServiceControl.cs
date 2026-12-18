using System.Globalization;
using FeatherCli.Installer.Core;

namespace FeatherCli.Installer.Platform;

public enum ServiceKind { Container, Unit }

/// <summary>A panel container or a systemd unit, with what the Services page shows about it.</summary>
public sealed record ServiceRow(
    ServiceKind Kind,
    string Name,
    string Description,
    bool Running,
    string State,
    string Detail,
    double? CpuPercent,
    long? MemoryBytes,
    bool? EnabledAtBoot)
{
    /// <summary>Stable key for histories and selection across refreshes.</summary>
    public string Key => $"{Kind}:{Name}";
    public bool IsTimer => Name.EndsWith(".timer", StringComparison.Ordinal);
    public string ShortName => Kind == ServiceKind.Unit && Name.EndsWith(".service", StringComparison.Ordinal) ? Name[..^8] : Name;
}

/// <summary>Lists, starts, stops and restarts the panel's containers and the systemd units FeatherPanel uses.</summary>
public static class ServiceControl
{
    /// <summary>Units worth showing when they exist on this machine, with a plain description.</summary>
    public static readonly (string Unit, string Description)[] KnownUnits =
    {
        ("docker.service", "container engine"),
        ("featherwings.service", "Wings, game servers"),
        ("featherquilld.service", "Quilld, web hosting"),
        ("featherproxy.service", "Proxy, WireGuard mesh"),
        ("feathernest.service", "Nest, per-server databases"),
        ("feathertail.service", "Tail, Proxmox agent"),
        ("featherpanel-docker-updater.service", "in-panel updater"),
        ("cloudflared.service", "Cloudflare tunnel"),
        ("nginx.service", "web server"),
        ("apache2.service", "web server"),
        ("mariadb.service", "MariaDB on the host (database host or source install)"),
        ("redis-server.service", "Redis on the host"),
        ("featherpanel-auto-update.timer", "automatic updates"),
        ("featherpanel-auto-backup.timer", "scheduled backups"),
        ("certbot.timer", "certificate renewal"),
    };

    private static readonly Dictionary<string, (ulong Ns, DateTime At)> LastCpu = new();

    public static IEnumerable<ServiceRow> Containers(IReadOnlyList<ContainerStat> containers) =>
        containers.Select(c => new ServiceRow(
            ServiceKind.Container,
            c.Service,
            c.Image,
            c.State == "running",
            c.State,
            c.Status,
            ParsePercent(c.Cpu),
            ParseSize(c.Mem),
            null));

    public static async Task<IReadOnlyList<ServiceRow>> UnitsAsync()
    {
        if (!Shell.CommandExists("systemctl")) return Array.Empty<ServiceRow>();
        var args = new List<string> { "show", "--no-pager", "-p", "Id,LoadState,ActiveState,SubState,MemoryCurrent,CPUUsageNSec,UnitFileState,ActiveEnterTimestamp", "--" };
        args.AddRange(KnownUnits.Select(u => u.Unit));
        var result = await Shell.RunAsync("systemctl", args);
        return ParseShow(result.Output, DateTime.UtcNow);
    }

    /// <summary>
    /// Parses `systemctl show` output: one block of Key=Value lines per unit, blocks separated by a blank line.
    /// Units that are not installed (LoadState=not-found) are skipped. CPU is the share of one core since the last call.
    /// </summary>
    public static IReadOnlyList<ServiceRow> ParseShow(string output, DateTime now)
    {
        var rows = new List<ServiceRow>();
        foreach (var block in output.Replace("\r", "").Split("\n\n", StringSplitOptions.RemoveEmptyEntries))
        {
            var f = block.Split('\n')
                .Select(l => l.Split('=', 2))
                .Where(p => p.Length == 2)
                .GroupBy(p => p[0])
                .ToDictionary(g => g.Key, g => g.First()[1]);
            var id = f.GetValueOrDefault("Id", "");
            if (id.Length == 0 || f.GetValueOrDefault("LoadState") != "loaded") continue;

            var active = f.GetValueOrDefault("ActiveState", "unknown");
            var sub = f.GetValueOrDefault("SubState", "");
            double? cpu = null;
            if (ulong.TryParse(f.GetValueOrDefault("CPUUsageNSec"), out var ns) && ns != ulong.MaxValue)
            {
                if (LastCpu.TryGetValue(id, out var last) && now > last.At && ns >= last.Ns)
                    cpu = (ns - last.Ns) / ((now - last.At).TotalMilliseconds * 1_000_000) * 100;
                LastCpu[id] = (ns, now);
            }
            long? mem = long.TryParse(f.GetValueOrDefault("MemoryCurrent"), out var m) && m >= 0 && m < long.MaxValue / 2 ? m : null;
            var file = f.GetValueOrDefault("UnitFileState", "");
            bool? enabled = file switch { "enabled" or "enabled-runtime" or "static" or "alias" => true, "disabled" or "masked" => false, _ => null };

            var detail = active == "active" ? sub : active == "failed" ? "failed" : sub;
            var since = f.GetValueOrDefault("ActiveEnterTimestamp", "");
            if (active == "active" && TryParseSystemdTime(since, out var started))
                detail = $"{sub} · up {Uptime(now - started)}";

            var description = KnownUnits.FirstOrDefault(u => u.Unit == id).Description ?? "";
            rows.Add(new ServiceRow(ServiceKind.Unit, id, description, active == "active", active, detail, cpu, mem, enabled));
        }
        return rows;
    }

    /// <summary>Parses systemd's "Mon 2026-12-13 08:00:01 UTC" timestamps.</summary>
    public static bool TryParseSystemdTime(string value, out DateTime utc)
    {
        utc = default;
        var parts = value.Split(' ', StringSplitOptions.RemoveEmptyEntries);
        if (parts.Length < 3) return false;
        if (!DateTime.TryParseExact($"{parts[1]} {parts[2]}", "yyyy-MM-dd HH:mm:ss", CultureInfo.InvariantCulture, DateTimeStyles.AssumeLocal, out var local))
            return false;
        utc = parts.Length > 3 && parts[3] == "UTC" ? DateTime.SpecifyKind(local, DateTimeKind.Utc) : local.ToUniversalTime();
        return true;
    }

    public static string Uptime(TimeSpan t) =>
        t.TotalDays >= 1 ? $"{(int)t.TotalDays}d {t.Hours}h" : t.TotalHours >= 1 ? $"{(int)t.TotalHours}h {t.Minutes}m" : $"{Math.Max(0, (int)t.TotalMinutes)}m";

    /// <summary>"1.25%" → 1.25; empty or unparsable → null.</summary>
    public static double? ParsePercent(string? value) =>
        double.TryParse(value?.Trim().TrimEnd('%'), NumberStyles.Float, CultureInfo.InvariantCulture, out var v) ? v : null;

    /// <summary>Docker sizes such as "120.5MiB", "1.2GiB", "512kB" → bytes.</summary>
    public static long? ParseSize(string? value)
    {
        if (string.IsNullOrWhiteSpace(value)) return null;
        var s = value.Trim();
        var i = 0;
        while (i < s.Length && (char.IsDigit(s[i]) || s[i] == '.')) i++;
        if (i == 0 || !double.TryParse(s[..i], NumberStyles.Float, CultureInfo.InvariantCulture, out var n)) return null;
        var unit = s[i..].Trim().ToLowerInvariant();
        double mult = unit switch
        {
            "b" or "" => 1,
            "kb" => 1e3, "kib" => 1024,
            "mb" => 1e6, "mib" => 1024 * 1024,
            "gb" => 1e9, "gib" => 1024.0 * 1024 * 1024,
            "tb" => 1e12, "tib" => 1024.0 * 1024 * 1024 * 1024,
            _ => -1,
        };
        return mult < 0 ? null : (long)(n * mult);
    }

    public static string Size(long bytes) => bytes switch
    {
        >= 1L << 30 => $"{bytes / (double)(1L << 30):0.0} GB",
        >= 1L << 20 => $"{bytes / (double)(1L << 20):0} MB",
        >= 1L << 10 => $"{bytes / (double)(1L << 10):0} KB",
        _ => $"{bytes} B",
    };

    /// <summary>start, stop or restart a container (through compose) or a unit. Throws with the tool's output when it fails.</summary>
    public static async Task ControlAsync(ServiceRow row, string verb, Action<string>? log = null)
    {
        if (verb is not ("start" or "stop" or "restart")) throw new ArgumentOutOfRangeException(nameof(verb));
        var result = row.Kind == ServiceKind.Container
            ? await Shell.RunAsync("docker", new[] { "compose", "-f", InstallerPaths.ComposeFile, verb, row.Name }, log, workingDirectory: InstallerPaths.PanelRoot)
            : await Shell.RunAsync("systemctl", new[] { verb, row.Name }, log);
        if (!result.Ok)
            throw new InstallerException($"Could not {verb} {row.ShortName}.", LastLines(result.Output, 4));
    }

    /// <summary>Turns starting at boot on or off for a unit.</summary>
    public static async Task SetBootAsync(ServiceRow row, bool enabled, Action<string>? log = null)
    {
        var result = await Shell.RunAsync("systemctl", new[] { enabled ? "enable" : "disable", row.Name }, log);
        if (!result.Ok) throw new InstallerException($"Could not {(enabled ? "enable" : "disable")} {row.ShortName}.", LastLines(result.Output, 4));
    }

    /// <summary>The command that follows the row's logs until Ctrl+C.</summary>
    public static (string File, string[] Args) LogsCommand(ServiceRow row) => row.Kind == ServiceKind.Container
        ? ("docker", new[] { "compose", "-f", InstallerPaths.ComposeFile, "logs", "-f", "--tail", "100", row.Name })
        : ("journalctl", new[] { "-u", row.Name, "-f", "-n", "100", "--no-pager" });

    private static string? LastLines(string output, int n)
    {
        var lines = output.Split('\n', StringSplitOptions.RemoveEmptyEntries);
        return lines.Length == 0 ? null : string.Join("\n", lines.TakeLast(n));
    }
}
