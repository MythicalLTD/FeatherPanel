using System.Net;
using System.Net.NetworkInformation;
using System.Net.Sockets;
using System.Security.Cryptography;
using FeatherCli.Installer.Core;

namespace FeatherCli.Installer.Services;

/// <summary>
/// One database engine FeatherPanel can hand out databases from. <see cref="PanelType"/> is the value for
/// Admin → Database Hosts; <see cref="Port"/> is what the panel connects to (ClickHouse is spoken over HTTP).
/// </summary>
public sealed record DbEngine(
    string Id, string Title, string Image, int Port, string DataPath, string PanelType, string Hint,
    string PasswordEnv, string UserEnv, string DefaultUser)
{
    public string Container => $"featherdb-{Id}";
    public string Volume => $"featherdb-{Id}-data";
}

/// <summary>A database host container this tool created (found by its label, so `docker ps` is the only state).</summary>
public sealed record DbHostInstance(DbEngine Engine, string Container, string State, string Status, string Image, string? Bind, int? HostPort)
{
    public bool Running => State == "running";
}

public sealed record DbHostCredentials(string Type, string Host, int Port, string User, string Password, string? PanelHost);

/// <summary>
/// Runs database hosts in Docker: every engine the panel can provision (MariaDB, MySQL, PostgreSQL, MongoDB,
/// ClickHouse, Redis), each in its own container with a named volume and a generated admin login. The login lives
/// only in the container's environment, so it can be shown again later without a file on disk.
/// </summary>
public static class DatabaseHostService
{
    public const string Label = "featherpanel.dbhost";

    public static readonly DbEngine[] Engines =
    {
        new("mariadb", "MariaDB", "mariadb:11", 3306, "/var/lib/mysql", "mariadb", "MySQL-compatible; the usual choice for game servers",
            "MARIADB_PASSWORD", "MARIADB_USER", "featherworker"),
        new("mysql", "MySQL", "mysql:8.4", 3306, "/var/lib/mysql", "mysql", "Oracle MySQL 8.4 LTS",
            "MYSQL_PASSWORD", "MYSQL_USER", "featherworker"),
        new("postgresql", "PostgreSQL", "postgres:17", 5432, "/var/lib/postgresql/data", "postgresql", "for apps that want Postgres",
            "POSTGRES_PASSWORD", "POSTGRES_USER", "featherworker"),
        new("mongodb", "MongoDB", "mongo:8", 27017, "/data/db", "mongodb", "document store; needs a CPU with AVX",
            "MONGO_INITDB_ROOT_PASSWORD", "MONGO_INITDB_ROOT_USERNAME", "featherworker"),
        new("clickhouse", "ClickHouse", "clickhouse/clickhouse-server:latest", 8123, "/var/lib/clickhouse", "clickhouse", "analytics; the panel talks HTTP on 8123",
            "CLICKHOUSE_PASSWORD", "CLICKHOUSE_USER", "featherworker"),
        new("redis", "Redis", "redis:7", 6379, "/data", "redis", "key-value cache with a password",
            "REDIS_PASSWORD", "", "default"),
    };

    public static DbEngine? Engine(string id) => Engines.FirstOrDefault(e => e.Id == id);

    public static async Task<IReadOnlyList<DbHostInstance>> ListAsync()
    {
        if (!Shell.CommandExists("docker")) return Array.Empty<DbHostInstance>();
        var r = await Shell.RunAsync("docker", new[]
        {
            "ps", "-a", "--filter", $"label={Label}",
            "--format", "{{.Names}}\t{{.State}}\t{{.Status}}\t{{.Image}}\t{{.Label \"" + Label + "\"}}\t{{.Ports}}",
        });
        return r.Ok ? ParseList(r.Output) : Array.Empty<DbHostInstance>();
    }

    public static IReadOnlyList<DbHostInstance> ParseList(string output) =>
        output.Split('\n', StringSplitOptions.RemoveEmptyEntries)
            .Select(l => l.Split('\t'))
            .Where(p => p.Length >= 5 && Engine(p[4].Trim()) != null)
            .Select(p =>
            {
                var (bind, port) = ParsePorts(p.Length > 5 ? p[5] : "", Engine(p[4].Trim())!.Port);
                return new DbHostInstance(Engine(p[4].Trim())!, p[0], p[1], p[2], p[3], bind, port);
            })
            .OrderBy(i => Array.IndexOf(Engines, i.Engine))
            .ToList();

    /// <summary>The published address for the engine's port in `docker ps` Ports, e.g. "10.0.0.5:3306->3306/tcp".</summary>
    public static (string? Bind, int? Port) ParsePorts(string ports, int containerPort)
    {
        foreach (var part in ports.Split(',', StringSplitOptions.TrimEntries))
        {
            var arrow = part.IndexOf("->", StringComparison.Ordinal);
            if (arrow < 0 || !part[(arrow + 2)..].StartsWith($"{containerPort}/")) continue;
            var host = part[..arrow];
            var colon = host.LastIndexOf(':');
            if (colon < 0 || !int.TryParse(host[(colon + 1)..], out var hp)) continue;
            var bind = host[..colon].Trim('[', ']');
            return (bind == "::" ? "0.0.0.0" : bind, hp);
        }
        return (null, null);
    }

    /// <summary>The login stored in the container's environment.</summary>
    public static async Task<DbHostCredentials?> CredentialsAsync(DbHostInstance host)
    {
        var r = await Shell.RunAsync("docker", new[] { "inspect", "-f", "{{range .Config.Env}}{{println .}}{{end}}", host.Container });
        if (!r.Ok) return null;
        var env = ParseEnv(r.Output);
        var e = host.Engine;
        var user = e.UserEnv.Length > 0 && env.TryGetValue(e.UserEnv, out var u) ? u : e.DefaultUser;
        if (!env.TryGetValue(e.PasswordEnv, out var password)) return null;
        var address = host.Bind is null or "0.0.0.0" ? await PrivateOrPublicAddressAsync() : host.Bind;
        return new DbHostCredentials(e.PanelType, address, host.HostPort ?? e.Port, user, password,
            await OnPanelNetworkAsync(host.Container) ? host.Container : null);
    }

    public static Dictionary<string, string> ParseEnv(string output) =>
        output.Split('\n', StringSplitOptions.RemoveEmptyEntries)
            .Select(l => l.TrimEnd('\r'))
            .Where(l => l.Contains('='))
            .GroupBy(l => l[..l.IndexOf('=')])
            .ToDictionary(g => g.Key, g => g.Last()[(g.Key.Length + 1)..]);

    // ---- create -------------------------------------------------------------------------------

    public sealed record CreateOptions(DbEngine Engine, string Bind, int Port, bool JoinPanelNetwork);

    public static async Task<DbHostCredentials> CreateAsync(CreateOptions o, Action<string> log, Action<string> note)
    {
        var e = o.Engine;
        var password = Password(32);
        var image = e.Id == "mongodb" && !CpuHasAvx() ? "mongo:4.4" : e.Image;
        if (image != e.Image) log("This CPU has no AVX; MongoDB 5+ needs it, so mongo:4.4 is used.");

        note($"pull {image}");
        var pull = await Shell.RunAsync("docker", new[] { "pull", image }, log);
        if (!pull.Ok) throw new InstallerException($"Could not pull {image}.", "Check the internet connection and Docker Hub rate limits.");

        var args = new List<string>
        {
            "run", "-d", "--name", e.Container, "--restart", "unless-stopped",
            "--label", $"{Label}={e.Id}",
            "-v", $"{e.Volume}:{e.DataPath}",
            "-p", $"{(o.Bind.Contains(':') ? $"[{o.Bind}]" : o.Bind)}:{o.Port}:{e.Port}",
        };
        foreach (var (k, v) in Environment(e, password)) args.AddRange(new[] { "-e", $"{k}={v}" });
        if (e.Id == "clickhouse") args.AddRange(new[] { "--ulimit", "nofile=262144:262144" });
        args.Add(image);
        if (e.Id == "redis") args.AddRange(new[] { "sh", "-c", "exec redis-server --requirepass \"$REDIS_PASSWORD\" --appendonly yes" });

        note("start the container");
        var run = await Shell.RunAsync("docker", args, log);
        if (!run.Ok) throw new InstallerException($"Could not start {e.Container}.", PortHint(run.Output, o.Port));

        if (o.JoinPanelNetwork && await PanelNetworkAsync() is { } network)
        {
            var join = await Shell.RunAsync("docker", new[] { "network", "connect", network, e.Container }, log);
            if (!join.Ok) log($"Could not join {network}; the panel reaches it over {o.Bind}:{o.Port} instead.");
        }

        note("wait until it accepts logins");
        await WaitReadyAsync(e, log, TimeSpan.FromMinutes(4));
        var host = (await ListAsync()).FirstOrDefault(h => h.Container == e.Container)
                   ?? new DbHostInstance(e, e.Container, "running", "", image, o.Bind, o.Port);
        return await CredentialsAsync(host) ?? throw new InstallerException("The container started but its login could not be read.");
    }

    public static IReadOnlyList<(string Key, string Value)> Environment(DbEngine e, string password) => e.Id switch
    {
        "mariadb" => new[] { ("MARIADB_ROOT_PASSWORD", Password(32)), ("MARIADB_USER", e.DefaultUser), ("MARIADB_PASSWORD", password), ("MARIADB_AUTO_UPGRADE", "1") },
        "mysql" => new[] { ("MYSQL_ROOT_PASSWORD", Password(32)), ("MYSQL_USER", e.DefaultUser), ("MYSQL_PASSWORD", password) },
        "postgresql" => new[] { ("POSTGRES_USER", e.DefaultUser), ("POSTGRES_PASSWORD", password) },
        "mongodb" => new[] { ("MONGO_INITDB_ROOT_USERNAME", e.DefaultUser), ("MONGO_INITDB_ROOT_PASSWORD", password) },
        "clickhouse" => new[] { ("CLICKHOUSE_USER", e.DefaultUser), ("CLICKHOUSE_PASSWORD", password), ("CLICKHOUSE_DEFAULT_ACCESS_MANAGEMENT", "1") },
        "redis" => new[] { ("REDIS_PASSWORD", password) },
        _ => Array.Empty<(string, string)>(),
    };

    /// <summary>
    /// Shell run inside the container until it succeeds. For MariaDB and MySQL it also gives the panel's user the
    /// global grants it needs to create databases and users for servers (the image only grants its own database).
    /// Secrets come from the container's environment, so they never appear on the host's process list.
    /// </summary>
    public static string ReadyScript(DbEngine e) => e.Id switch
    {
        // Over TCP, so it only succeeds once the real server is up (the image's init server has networking off).
        "mariadb" => "mariadb -h 127.0.0.1 -uroot -p\"$MARIADB_ROOT_PASSWORD\" -e \"GRANT ALL PRIVILEGES ON *.* TO '$MARIADB_USER'@'%' WITH GRANT OPTION; FLUSH PRIVILEGES;\"",
        "mysql" => "mysql -h 127.0.0.1 -uroot -p\"$MYSQL_ROOT_PASSWORD\" -e \"GRANT ALL PRIVILEGES ON *.* TO '$MYSQL_USER'@'%' WITH GRANT OPTION; FLUSH PRIVILEGES;\"",
        "postgresql" => "pg_isready -h 127.0.0.1 -U \"$POSTGRES_USER\"",
        "mongodb" => "(command -v mongosh >/dev/null && mongosh --quiet -u \"$MONGO_INITDB_ROOT_USERNAME\" -p \"$MONGO_INITDB_ROOT_PASSWORD\" --authenticationDatabase admin --eval 'db.adminCommand(\"ping\").ok' || mongo --quiet -u \"$MONGO_INITDB_ROOT_USERNAME\" -p \"$MONGO_INITDB_ROOT_PASSWORD\" --authenticationDatabase admin --eval 'db.adminCommand(\"ping\").ok') | grep -q 1",
        "clickhouse" => "clickhouse-client --user \"$CLICKHOUSE_USER\" --password \"$CLICKHOUSE_PASSWORD\" -q 'SELECT 1'",
        "redis" => "redis-cli -a \"$REDIS_PASSWORD\" --no-auth-warning ping | grep -q PONG",
        _ => "true",
    };

    private static async Task WaitReadyAsync(DbEngine e, Action<string> log, TimeSpan timeout)
    {
        var until = DateTime.UtcNow + timeout;
        var script = ReadyScript(e);
        string last = "";
        while (DateTime.UtcNow < until)
        {
            var state = await Shell.RunAsync("docker", new[] { "inspect", "-f", "{{.State.Status}}", e.Container });
            if (state.Output.Trim() is "exited" or "dead")
            {
                var logs = await Shell.RunAsync("docker", new[] { "logs", "--tail", "15", e.Container });
                foreach (var l in logs.Output.Split('\n').TakeLast(15)) log(l);
                throw new InstallerException($"{e.Container} stopped while starting.", $"See: docker logs {e.Container}");
            }
            var r = await Shell.RunAsync("docker", new[] { "exec", e.Container, "sh", "-c", script });
            if (r.Ok) return;
            last = r.Output.Trim();
            await Task.Delay(2000);
        }
        throw new InstallerException($"{e.Title} did not accept logins within {timeout.TotalMinutes:0} minutes.",
            last.Length > 0 ? $"Last answer: {last.Split('\n').Last()}" : $"See: docker logs {e.Container}");
    }

    private static string? PortHint(string output, int port) =>
        output.Contains("address already in use") || output.Contains("port is already allocated")
            ? $"Port {port} is taken. Pick another port."
            : output.Contains("is already in use by container") ? "A container with that name exists; remove it first." : null;

    // ---- control ------------------------------------------------------------------------------

    public static async Task ControlAsync(DbHostInstance host, string verb, Action<string>? log = null)
    {
        var r = await Shell.RunAsync("docker", new[] { verb, host.Container }, log);
        if (!r.Ok) throw new InstallerException($"docker {verb} {host.Container} failed.", r.Output.Trim().Split('\n').LastOrDefault());
    }

    /// <summary>Removes the container; with <paramref name="deleteData"/> also its volume (every database in it).</summary>
    public static async Task RemoveAsync(DbHostInstance host, bool deleteData, Action<string>? log = null)
    {
        await Shell.RunAsync("docker", new[] { "rm", "-f", host.Container }, log);
        if (deleteData) await Shell.RunAsync("docker", new[] { "volume", "rm", host.Engine.Volume }, log);
    }

    // ---- network ------------------------------------------------------------------------------

    /// <summary>The panel stack's Docker network, if the panel runs on this machine.</summary>
    public static async Task<string?> PanelNetworkAsync()
    {
        if (!Shell.CommandExists("docker")) return null;
        var r = await Shell.RunAsync("docker", new[] { "network", "ls", "--filter", "label=com.docker.compose.network=featherpanel_network", "--format", "{{.Name}}" });
        return r.Ok ? r.Output.Split('\n', StringSplitOptions.RemoveEmptyEntries).FirstOrDefault()?.Trim() : null;
    }

    private static async Task<bool> OnPanelNetworkAsync(string container)
    {
        var network = await PanelNetworkAsync();
        if (network == null) return false;
        var r = await Shell.RunAsync("docker", new[] { "inspect", "-f", "{{range $k, $v := .NetworkSettings.Networks}}{{$k}} {{end}}", container });
        return r.Ok && r.Output.Split(' ', StringSplitOptions.RemoveEmptyEntries).Contains(network);
    }

    /// <summary>IPv4 addresses on this machine's interfaces, private ranges first. Loopback and Docker bridges are left out.</summary>
    public static IReadOnlyList<(string Address, string Interface, bool Private)> LocalAddresses()
    {
        var list = new List<(string, string, bool)>();
        foreach (var nic in NetworkInterface.GetAllNetworkInterfaces())
        {
            if (nic.OperationalStatus != OperationalStatus.Up || nic.NetworkInterfaceType == NetworkInterfaceType.Loopback) continue;
            if (nic.Name.StartsWith("docker") || nic.Name.StartsWith("br-") || nic.Name.StartsWith("veth")) continue;
            foreach (var a in nic.GetIPProperties().UnicastAddresses)
                if (a.Address.AddressFamily == AddressFamily.InterNetwork)
                    list.Add((a.Address.ToString(), nic.Name, IsPrivate(a.Address)));
        }
        return list.OrderByDescending(x => x.Item3).ToList();
    }

    public static bool IsPrivate(IPAddress ip)
    {
        var b = ip.GetAddressBytes();
        if (b.Length != 4) return false;
        return b[0] == 10 || (b[0] == 172 && b[1] is >= 16 and <= 31) || (b[0] == 192 && b[1] == 168) || (b[0] == 100 && b[1] is >= 64 and <= 127);
    }

    private static async Task<string> PrivateOrPublicAddressAsync()
    {
        var local = LocalAddresses();
        var pub = local.Where(a => !a.Private).Select(a => a.Address).FirstOrDefault();
        if (pub != null) return pub;
        var (v4, _) = await Platform.SystemInfo.DetectPublicIpsAsync();
        return v4 ?? local.Select(a => a.Address).FirstOrDefault() ?? "YOUR_SERVER_IP";
    }

    public static bool PortFree(int port) =>
        !IPGlobalProperties.GetIPGlobalProperties().GetActiveTcpListeners().Any(e => e.Port == port);

    /// <summary>The engine's port if free, else the next free one above it.</summary>
    public static int SuggestPort(int preferred)
    {
        for (var p = preferred; p < preferred + 50; p++)
            if (PortFree(p)) return p;
        return preferred;
    }

    // ---- helpers ------------------------------------------------------------------------------

    private static bool CpuHasAvx()
    {
        try
        {
            return File.ReadAllText("/proc/cpuinfo").Split('\n').Any(l => l.StartsWith("flags") && l.Split(' ').Contains("avx"));
        }
        catch (IOException)
        {
            return true;
        }
    }

    /// <summary>Letters and digits only, so the password survives every client's connection string.</summary>
    public static string Password(int length)
    {
        const string alphabet = "ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789";
        return string.Concat(Enumerable.Range(0, length).Select(_ => alphabet[RandomNumberGenerator.GetInt32(alphabet.Length)]));
    }
}
