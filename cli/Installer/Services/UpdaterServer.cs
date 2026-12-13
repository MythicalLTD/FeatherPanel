using System.Net;
using System.Net.Sockets;
using System.Security.Cryptography;
using System.Text;
using System.Text.RegularExpressions;
using FeatherCli.Installer.Core;
using Newtonsoft.Json;
using Newtonsoft.Json.Linq;

namespace FeatherCli.Installer.Services;

/// <summary>One panel update started through the updater, persisted so it survives updater restarts.</summary>
public sealed class UpdateJob
{
    public string Id { get; set; } = "";
    public string State { get; set; } = "running"; // running | succeeded | failed | interrupted
    public string Channel { get; set; } = "stable";
    public string? Branch { get; set; }
    public string? Sha { get; set; }
    public bool Backup { get; set; } = true;
    public string? RequestedBy { get; set; }
    public DateTime StartedAt { get; set; }
    public DateTime? FinishedAt { get; set; }
    public int? ExitCode { get; set; }
}

public static class UpdateJobs
{
    public const string Dir = "/var/lib/featherpanel-updater";
    public const string JobEnv = "FEATHERPANEL_UPDATE_JOB";

    private static string JobFile(string id) => Path.Combine(Dir, $"{id}.json");
    public static string LogFile(string id) => Path.Combine(Dir, $"{id}.log");
    public static string Unit(string id) => $"featherpanel-update-{id}";

    public static void Save(UpdateJob job)
    {
        Directory.CreateDirectory(Dir);
        var tmp = JobFile(job.Id) + ".tmp";
        File.WriteAllText(tmp, JsonConvert.SerializeObject(job, Formatting.Indented));
        File.Move(tmp, JobFile(job.Id), overwrite: true);
    }

    public static UpdateJob? Load(string id)
    {
        if (!Regex.IsMatch(id, "^[a-z0-9-]{1,40}$") || !File.Exists(JobFile(id))) return null;
        try { return JsonConvert.DeserializeObject<UpdateJob>(File.ReadAllText(JobFile(id))); }
        catch { return null; }
    }

    public static UpdateJob? Latest()
    {
        if (!Directory.Exists(Dir)) return null;
        var newest = new DirectoryInfo(Dir).GetFiles("*.json").OrderByDescending(f => f.LastWriteTimeUtc).FirstOrDefault();
        return newest == null ? null : Load(Path.GetFileNameWithoutExtension(newest.Name));
    }

    /// <summary>Called by `install update` when it runs as a job: records the outcome for the panel.</summary>
    public static void FinishFromEnvironment(bool ok)
    {
        var id = InstallerOptions.Env(JobEnv);
        if (id == null || Load(id) is not { } job) return;
        job.State = ok ? "succeeded" : "failed";
        job.ExitCode = ok ? 0 : 1;
        job.FinishedAt = DateTime.UtcNow;
        Save(job);
    }

    /// <summary>A job whose systemd unit is gone but never reported back (killed, reboot) is marked interrupted.</summary>
    public static async Task<UpdateJob?> RefreshAsync(UpdateJob? job)
    {
        if (job is not { State: "running" }) return job;
        var active = await Shell.SucceedsAsync("systemctl", "is-active", "--quiet", Unit(job.Id));
        if (active || DateTime.UtcNow - job.StartedAt < TimeSpan.FromSeconds(10)) return job;
        job.State = "interrupted";
        job.FinishedAt = DateTime.UtcNow;
        Save(job);
        return job;
    }

    /// <summary>Keeps the newest 20 jobs.</summary>
    public static void Prune()
    {
        if (!Directory.Exists(Dir)) return;
        foreach (var f in new DirectoryInfo(Dir).GetFiles("*.json").OrderByDescending(f => f.LastWriteTimeUtc).Skip(20))
        {
            var id = Path.GetFileNameWithoutExtension(f.Name);
            f.Delete();
            if (File.Exists(LogFile(id))) File.Delete(LogFile(id));
        }
    }
}

/// <summary>
/// The host updater the panel talks to (replaces the socat + bash handler from install.bash).
/// It listens only on Docker's host-gateway address, accepts only clients from the panel's Docker
/// networks, and requires DOCKER_UPDATER_TOKEN. Updates run as their own systemd unit, so they keep
/// going while the panel containers and this service are recreated.
///
/// API (all requests need the X-Featherpanel-Update-Token header):
///   POST /update     {"channel":"stable|dev","branch":"develop","sha":"abc1234","backup":true} → job
///   GET  /status     channel, branch, images, schedule, running job
///   GET  /job        latest job (or ?id=), with log lines from ?since=N
///   GET  /branches   branches of MythicalLTD/FeatherPanel (cached)
/// </summary>
public static class UpdaterServer
{
    public const int Port = HostIntegrationService.UpdaterPort;
    private const int MaxBody = 64 * 1024;
    private static readonly string[] PanelNetworkNames = { "featherpanel" };

    private static (DateTime At, List<(IPAddress Net, int Bits)> Ranges) _allowed = (DateTime.MinValue, new());
    private static (DateTime At, JArray Branches) _branches = (DateTime.MinValue, new JArray());
    private static readonly SemaphoreSlim StartGate = new(1, 1);

    public static async Task<int> ServeAsync(CancellationToken ct)
    {
        var bind = await HostGatewayAsync();
        if (bind == null)
        {
            Console.Error.WriteLine("Could not find Docker's host-gateway address (docker0). Is Docker running?");
            return 1;
        }

        var listener = new TcpListener(bind, Port);
        listener.Server.SetSocketOption(SocketOptionLevel.Socket, SocketOptionName.ReuseAddress, true);
        listener.Start();
        Console.WriteLine($"featherpanel updater listening on {bind}:{Port} (panel networks only)");
        InstallLog.Info($"Host updater (feathercli) listening on {bind}:{Port}");

        using var reg = ct.Register(listener.Stop);
        while (!ct.IsCancellationRequested)
        {
            TcpClient client;
            try { client = await listener.AcceptTcpClientAsync(ct); }
            catch (OperationCanceledException) { break; }
            catch (SocketException) when (ct.IsCancellationRequested) { break; }
            _ = Task.Run(() => HandleAsync(client, bind, ct), ct);
        }
        return 0;
    }

    // ---- network policy ---------------------------------------------------------------------

    /// <summary>The address `host.docker.internal:host-gateway` resolves to: the default bridge gateway.</summary>
    public static async Task<IPAddress?> HostGatewayAsync()
    {
        var r = await Shell.RunAsync("docker", new[] { "network", "inspect", "bridge", "--format", "{{range .IPAM.Config}}{{.Gateway}} {{end}}" });
        foreach (var part in r.Output.Split(' ', StringSplitOptions.RemoveEmptyEntries))
            if (IPAddress.TryParse(part.Trim(), out var ip) && ip.AddressFamily == AddressFamily.InterNetwork) return ip;

        var docker0 = System.Net.NetworkInformation.NetworkInterface.GetAllNetworkInterfaces().FirstOrDefault(n => n.Name == "docker0");
        return docker0?.GetIPProperties().UnicastAddresses
            .FirstOrDefault(a => a.Address.AddressFamily == AddressFamily.InterNetwork)?.Address;
    }

    private static async Task<List<(IPAddress Net, int Bits)>> AllowedRangesAsync(bool force = false)
    {
        if (!force && DateTime.UtcNow - _allowed.At < TimeSpan.FromMinutes(1)) return _allowed.Ranges;
        var ranges = new List<(IPAddress, int)>();
        // Networks the panel containers are attached to; before the first start, networks named featherpanel*.
        var networkIds = new HashSet<string>();
        var containers = (await Shell.RunAsync("docker", new[] { "ps", "-aq", "--filter", "name=^featherpanel_" })).Output
            .Split('\n', StringSplitOptions.RemoveEmptyEntries | StringSplitOptions.TrimEntries);
        if (containers.Length > 0)
        {
            var r = await Shell.RunAsync("docker", new[] { "inspect", "--format", "{{range .NetworkSettings.Networks}}{{.NetworkID}} {{end}}" }.Concat(containers));
            foreach (var id in r.Output.Split(new[] { ' ', '\n' }, StringSplitOptions.RemoveEmptyEntries)) networkIds.Add(id.Trim());
        }
        if (networkIds.Count == 0)
            foreach (var id in (await Shell.RunAsync("docker", new[] { "network", "ls", "-q", "--filter", $"name=^{PanelNetworkNames[0]}" })).Output
                         .Split('\n', StringSplitOptions.RemoveEmptyEntries | StringSplitOptions.TrimEntries))
                networkIds.Add(id);
        foreach (var id in networkIds)
        {
            var r = await Shell.RunAsync("docker", new[] { "network", "inspect", id, "--format", "{{range .IPAM.Config}}{{.Subnet}} {{end}}" });
            foreach (var cidr in r.Output.Split(' ', StringSplitOptions.RemoveEmptyEntries))
            {
                var parts = cidr.Trim().Split('/');
                if (parts.Length == 2 && IPAddress.TryParse(parts[0], out var net) && int.TryParse(parts[1], out var bits)
                    && net.AddressFamily == AddressFamily.InterNetwork)
                    ranges.Add((net, bits));
            }
        }
        _allowed = (DateTime.UtcNow, ranges);
        return ranges;
    }

    private static bool InRange(IPAddress ip, IPAddress net, int bits)
    {
        var a = ip.MapToIPv4().GetAddressBytes();
        var b = net.GetAddressBytes();
        for (var i = 0; i < 4 && bits > 0; i++, bits -= 8)
        {
            var mask = bits >= 8 ? 0xFF : (byte)(0xFF << (8 - bits));
            if ((a[i] & mask) != (b[i] & mask)) return false;
        }
        return true;
    }

    private static async Task<bool> ClientAllowedAsync(IPAddress remote, IPAddress bind)
    {
        if (remote.MapToIPv4().Equals(bind)) return true; // the host itself, e.g. curl from a root shell
        if ((await AllowedRangesAsync()).Any(r => InRange(remote, r.Net, r.Bits))) return true;
        // The panel network may have been recreated since the last lookup.
        return (await AllowedRangesAsync(force: true)).Any(r => InRange(remote, r.Net, r.Bits));
    }

    private static bool TokenValid(string? presented)
    {
        var expected = EnvFile.Get("DOCKER_UPDATER_TOKEN")?.Trim('"', '\'', ' ');
        if (string.IsNullOrEmpty(expected) || string.IsNullOrEmpty(presented)) return false;
        return CryptographicOperations.FixedTimeEquals(Encoding.UTF8.GetBytes(presented.Trim()), Encoding.UTF8.GetBytes(expected));
    }

    // ---- HTTP ---------------------------------------------------------------------------------

    private sealed record Request(string Method, string Path, Dictionary<string, string> Query, Dictionary<string, string> Headers, string Body);

    private static async Task HandleAsync(TcpClient client, IPAddress bind, CancellationToken ct)
    {
        using var _ = client;
        client.ReceiveTimeout = 10_000;
        client.SendTimeout = 10_000;
        var stream = client.GetStream();
        var remote = ((IPEndPoint)client.Client.RemoteEndPoint!).Address;
        try
        {
            if (!await ClientAllowedAsync(remote, bind))
            {
                await RespondAsync(stream, 403, Error("Requests are accepted from the FeatherPanel containers only"));
                return;
            }
            using var timeout = CancellationTokenSource.CreateLinkedTokenSource(ct);
            timeout.CancelAfter(TimeSpan.FromSeconds(10));
            var req = await ReadRequestAsync(stream, timeout.Token);
            if (req == null)
            {
                await RespondAsync(stream, 400, Error("Malformed request"));
                return;
            }
            if (!TokenValid(req.Headers.GetValueOrDefault("x-featherpanel-update-token")))
            {
                await RespondAsync(stream, 403, Error("Invalid updater token"));
                return;
            }
            var (status, body) = await RouteAsync(req);
            await RespondAsync(stream, status, body);
        }
        catch (Exception ex)
        {
            InstallLog.Warn($"updater: {remote}: {ex.Message}");
            try { await RespondAsync(stream, 500, Error("Updater error: " + ex.Message)); } catch { }
        }
    }

    private static async Task<Request?> ReadRequestAsync(NetworkStream stream, CancellationToken ct)
    {
        var buffer = new MemoryStream();
        var chunk = new byte[4096];
        int headerEnd;
        while ((headerEnd = IndexOf(buffer.GetBuffer(), (int)buffer.Length, "\r\n\r\n"u8)) < 0)
        {
            if (buffer.Length > 16 * 1024) return null;
            var n = await stream.ReadAsync(chunk, ct);
            if (n == 0) return null;
            buffer.Write(chunk, 0, n);
        }

        var head = Encoding.ASCII.GetString(buffer.GetBuffer(), 0, headerEnd).Split("\r\n");
        var first = head[0].Split(' ');
        if (first.Length < 3 || !first[2].StartsWith("HTTP/")) return null;
        var headers = new Dictionary<string, string>(StringComparer.OrdinalIgnoreCase);
        foreach (var line in head.Skip(1))
        {
            var i = line.IndexOf(':');
            if (i > 0) headers[line[..i].Trim()] = line[(i + 1)..].Trim();
        }

        var length = headers.TryGetValue("content-length", out var cl) && int.TryParse(cl, out var len) ? len : 0;
        if (length is < 0 or > MaxBody) return null;
        var bodyStart = headerEnd + 4;
        while (buffer.Length - bodyStart < length)
        {
            var n = await stream.ReadAsync(chunk, ct);
            if (n == 0) break;
            buffer.Write(chunk, 0, n);
        }
        var body = Encoding.UTF8.GetString(buffer.GetBuffer(), bodyStart, (int)Math.Min(length, buffer.Length - bodyStart));

        var target = first[1];
        var q = target.IndexOf('?');
        var path = q < 0 ? target : target[..q];
        var query = new Dictionary<string, string>(StringComparer.OrdinalIgnoreCase);
        if (q >= 0)
            foreach (var pair in target[(q + 1)..].Split('&', StringSplitOptions.RemoveEmptyEntries))
            {
                var kv = pair.Split('=', 2);
                query[Uri.UnescapeDataString(kv[0])] = kv.Length > 1 ? Uri.UnescapeDataString(kv[1]) : "";
            }
        return new Request(first[0].ToUpperInvariant(), path.TrimEnd('/') is "" ? "/" : path.TrimEnd('/'), query, headers, body);
    }

    private static int IndexOf(byte[] data, int length, ReadOnlySpan<byte> needle) =>
        data.AsSpan(0, length).IndexOf(needle);

    private static async Task RespondAsync(Stream stream, int status, JObject body)
    {
        var payload = Encoding.UTF8.GetBytes(body.ToString(Formatting.None));
        var reason = status switch { 200 => "OK", 202 => "Accepted", 400 => "Bad Request", 403 => "Forbidden", 404 => "Not Found", 409 => "Conflict", _ => "Internal Server Error" };
        var head = $"HTTP/1.1 {status} {reason}\r\nContent-Type: application/json\r\nContent-Length: {payload.Length}\r\nConnection: close\r\n\r\n";
        await stream.WriteAsync(Encoding.ASCII.GetBytes(head));
        await stream.WriteAsync(payload);
        await stream.FlushAsync();
    }

    private static JObject Error(string message) => new() { ["success"] = false, ["message"] = message };
    private static JObject Ok(string message, JToken? data = null) => new() { ["success"] = true, ["message"] = message, ["data"] = data };

    private static async Task<(int, JObject)> RouteAsync(Request req) => (req.Method, req.Path) switch
    {
        ("POST", "/update") => await StartUpdateAsync(req),
        ("GET", "/status") => (200, Ok("Updater status", await StatusAsync())),
        ("GET", "/job") => await JobAsync(req),
        ("GET", "/branches") => (200, Ok("Branches", await BranchesAsync())),
        _ => (404, Error("Not found")),
    };

    // ---- endpoints ----------------------------------------------------------------------------

    private static async Task<(int, JObject)> StartUpdateAsync(Request req)
    {
        JObject input;
        try { input = req.Body.Trim().Length == 0 ? new JObject() : JObject.Parse(req.Body); }
        catch (JsonException) { return (400, Error("Body must be JSON")); }

        var channel = (input["channel"]?.ToString() ?? "").ToLowerInvariant();
        var branch = input["branch"]?.ToString();
        var sha = input["sha"]?.ToString();
        if (channel is not ("" or "stable" or "dev")) return (400, Error("channel must be 'stable' or 'dev'"));
        if (branch != null && !Regex.IsMatch(branch, @"^[A-Za-z0-9._/-]{1,100}$")) return (400, Error("Invalid branch name"));
        if (!string.IsNullOrEmpty(sha) && !Regex.IsMatch(sha, "^[0-9a-fA-F]{7,40}$")) return (400, Error("sha must be 7–40 hex characters"));
        if (channel == "" && (branch != null || !string.IsNullOrEmpty(sha))) channel = "dev";
        // Old panels send no channel: keep whatever the server runs now.
        if (channel == "") channel = DockerPanelService.ComposeUsesDev() ? "dev" : "stable";
        var backup = input["backup"]?.Type == JTokenType.Boolean ? input["backup"]!.Value<bool>() : (bool?)null;

        await StartGate.WaitAsync();
        try
        {
            if (await UpdateJobs.RefreshAsync(UpdateJobs.Latest()) is { State: "running" } running)
                return (409, new JObject
                {
                    ["success"] = false, ["message"] = "An update is already running",
                    ["data"] = JobJson(running, int.MaxValue),
                });

            var job = new UpdateJob
            {
                Id = $"{DateTime.UtcNow:yyyyMMdd-HHmmss}-{RandomNumberGenerator.GetHexString(4, lowercase: true)}",
                Channel = channel,
                Branch = channel == "dev" ? branch ?? DockerPanelService.ComposeDevBranch() ?? "develop" : null,
                Sha = channel == "dev" && !string.IsNullOrEmpty(sha) ? sha : null,
                Backup = backup ?? InstallerConfig.Load().Get("BACKUP_BEFORE_UPDATE", "yes") == "yes",
                RequestedBy = input["requested_by"]?["username"]?.ToString(),
                StartedAt = DateTime.UtcNow,
            };
            UpdateJobs.Save(job);
            UpdateJobs.Prune();

            var exe = HostIntegrationService.FeatherCliPath();
            var args = new List<string>
            {
                $"--unit={UpdateJobs.Unit(job.Id)}", "--collect", "--quiet",
                $"--setenv={UpdateJobs.JobEnv}={job.Id}", "--setenv=FEATHERCLI_NO_ANIMATION=1",
                "--setenv=PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin",
                $"--property=StandardOutput=append:{UpdateJobs.LogFile(job.Id)}",
                $"--property=StandardError=append:{UpdateJobs.LogFile(job.Id)}",
                exe, "install", "update", "--unattended",
            };
            if (job.Channel == "stable") args.Add("--stable");
            else
            {
                args.AddRange(new[] { "--dev-branch", job.Branch! });
                if (job.Sha != null) args.AddRange(new[] { "--dev-sha", job.Sha });
            }
            args.Add(job.Backup ? "--backup" : "--no-backup");

            var r = await Shell.RunAsync("systemd-run", args);
            if (!r.Ok)
            {
                job.State = "failed";
                job.FinishedAt = DateTime.UtcNow;
                UpdateJobs.Save(job);
                return (500, Error("Could not start the update: " + r.Output.Trim()));
            }
            InstallLog.Info($"Panel update {job.Id} started from the panel ({job.Channel}{(job.Branch != null ? $" {job.Branch}" : "")}) by {job.RequestedBy ?? "?"}");
            return (202, Ok("Update started. The panel restarts during the update; this page reconnects by itself.", JobJson(job, 0)));
        }
        finally
        {
            StartGate.Release();
        }
    }

    private static async Task<(int, JObject)> JobAsync(Request req)
    {
        var job = req.Query.TryGetValue("id", out var id) ? UpdateJobs.Load(id) : UpdateJobs.Latest();
        job = await UpdateJobs.RefreshAsync(job);
        if (job == null) return (404, Error("No update has run yet"));
        var since = req.Query.TryGetValue("since", out var s) && int.TryParse(s, out var n) ? Math.Max(0, n) : 0;
        return (200, Ok("Update job", JobJson(job, since)));
    }

    private static JObject JobJson(UpdateJob job, int since)
    {
        var o = JObject.FromObject(job, JsonSerializer.Create(new JsonSerializerSettings
        {
            ContractResolver = new Newtonsoft.Json.Serialization.DefaultContractResolver { NamingStrategy = new Newtonsoft.Json.Serialization.SnakeCaseNamingStrategy() },
        }));
        var lines = File.Exists(UpdateJobs.LogFile(job.Id))
            ? File.ReadAllLines(UpdateJobs.LogFile(job.Id)).Select(SupportService.Redact).ToArray()
            : Array.Empty<string>();
        o["log"] = new JArray(lines.Skip(since).TakeLast(500));
        o["log_next"] = lines.Length;

        // StepRunner prints "[3/9] Pull images" in non-interactive mode.
        var step = lines.Select(l => Regex.Match(l, @"^\[(\d+)/(\d+)\]\s+(.+)$")).LastOrDefault(m => m.Success);
        if (step != null)
        {
            o["step"] = int.Parse(step.Groups[1].Value);
            o["steps"] = int.Parse(step.Groups[2].Value);
            o["step_title"] = step.Groups[3].Value;
        }
        return o;
    }

    private static async Task<JObject> StatusAsync()
    {
        var config = InstallerConfig.Load();
        var images = new JObject();
        if (File.Exists(InstallerPaths.ComposeFile))
            foreach (Match m in Regex.Matches(File.ReadAllText(InstallerPaths.ComposeFile), @"image:\s*(\S*mythicalltd/(featherpanel-[\w-]+):(\S+))"))
                images[m.Groups[2].Value] = m.Groups[3].Value;
        var job = await UpdateJobs.RefreshAsync(UpdateJobs.Latest());
        return new JObject
        {
            ["updater"] = "feathercli",
            ["updater_version"] = typeof(UpdaterServer).Assembly.GetName().Version?.ToString(3),
            ["channel"] = DockerPanelService.ComposeUsesDev() ? "dev" : "stable",
            ["branch"] = DockerPanelService.ComposeDevBranch(),
            ["images"] = images,
            ["registry"] = config.RegistryBase,
            ["backup_before_update"] = config.Get("BACKUP_BEFORE_UPDATE", "yes") == "yes",
            ["auto_update"] = MaintenanceService.Current(config, MaintenanceService.Update).ToString().ToLowerInvariant(),
            ["rollback_pinned"] = File.Exists(DockerPanelService.RollbackFile),
            ["busy"] = job?.State == "running",
            ["job"] = job == null ? null : JobJson(job, int.MaxValue),
        };
    }

    private static async Task<JArray> BranchesAsync()
    {
        if (DateTime.UtcNow - _branches.At < TimeSpan.FromMinutes(10) && _branches.Branches.Count > 0) return _branches.Branches;
        using var http = new HttpClient { Timeout = TimeSpan.FromSeconds(15) };
        http.DefaultRequestHeaders.UserAgent.ParseAdd("feathercli-updater");
        var json = JArray.Parse(await http.GetStringAsync("https://api.github.com/repos/MythicalLTD/FeatherPanel/branches?per_page=100"));
        var names = json.Select(b => b["name"]?.ToString()).Where(n => !string.IsNullOrEmpty(n)).ToList();
        // develop first: that is where the nightly images come from.
        var ordered = names.OrderBy(n => n switch { "develop" => 0, "main" => 1, _ => 2 }).ThenBy(n => n, StringComparer.Ordinal);
        _branches = (DateTime.UtcNow, new JArray(ordered.Select(n => new JObject
        {
            ["name"] = n,
            ["sha"] = json.FirstOrDefault(b => b["name"]?.ToString() == n)?["commit"]?["sha"]?.ToString(),
        })));
        return _branches.Branches;
    }
}
