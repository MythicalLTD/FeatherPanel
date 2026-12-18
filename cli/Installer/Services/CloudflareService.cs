using System.Net.Http.Headers;
using System.Text;
using FeatherCli.Installer.Core;
using FeatherCli.Installer.Platform;
using Newtonsoft.Json.Linq;

namespace FeatherCli.Installer.Services;

public sealed record CfAccount(string Id, string Name);

public sealed record TunnelStatus(bool CloudflaredInstalled, bool ServiceActive, string? Hostname, string? TunnelName, string? Version);

/// <summary>
/// Cloudflare Tunnel for the panel: creates the tunnel, ingress rule and proxied CNAME through the API,
/// then runs cloudflared as a systemd service (port of the Cloudflare functions in install.bash).
/// </summary>
public sealed class CloudflareService
{
    private const string Api = "https://api.cloudflare.com/client/v4";
    private readonly HttpClient _http;
    public string Email { get; }
    public string ApiKey { get; }

    public CloudflareService(string email, string apiKey)
    {
        Email = email;
        ApiKey = apiKey;
        _http = new HttpClient { Timeout = TimeSpan.FromSeconds(30) };
        _http.DefaultRequestHeaders.Add("X-Auth-Email", email);
        _http.DefaultRequestHeaders.Add("X-Auth-Key", apiKey);
    }

    public static CloudflareService? FromEnvFile()
    {
        var env = EnvFile.Read();
        return env.TryGetValue("CF_EMAIL", out var e) && e.Length > 0 && env.TryGetValue("CF_API_KEY", out var k) && k.Length > 0
            ? new CloudflareService(e, k)
            : null;
    }

    private async Task<JToken> CallAsync(HttpMethod method, string path, object? body = null)
    {
        using var req = new HttpRequestMessage(method, Api + path);
        if (body != null)
            req.Content = new StringContent(JToken.FromObject(body).ToString(), Encoding.UTF8, "application/json");
        using var res = await _http.SendAsync(req);
        var text = await res.Content.ReadAsStringAsync();
        JObject json;
        try { json = JObject.Parse(text); }
        catch { throw new InstallerException($"Cloudflare returned HTTP {(int)res.StatusCode}.", text.Length > 200 ? text[..200] : text); }

        if (json["success"]?.Value<bool>() != true)
        {
            var errors = json["errors"]?.Select(e => $"{e["code"]}: {e["message"]}") ?? Array.Empty<string>();
            var msg = string.Join("; ", errors);
            throw new InstallerException($"Cloudflare API error: {msg}",
                msg.Contains("10000") || msg.Contains("Authentication")
                    ? "Check the account email and Global API Key (My Profile → API Tokens → Global API Key)."
                    : null);
        }
        return json["result"] ?? JValue.CreateNull();
    }

    public async Task<IReadOnlyList<CfAccount>> AccountsAsync() =>
        (await CallAsync(HttpMethod.Get, "/accounts")).Select(a => new CfAccount(a["id"]!.ToString(), a["name"]!.ToString())).ToList();

    public async Task<string?> FindTunnelAsync(string accountId, string name)
    {
        var list = await CallAsync(HttpMethod.Get, $"/accounts/{accountId}/cfd_tunnel?is_deleted=false&name={Uri.EscapeDataString(name)}");
        return list.FirstOrDefault()?["id"]?.ToString();
    }

    public async Task<string> CreateTunnelAsync(string accountId, string name) =>
        (await CallAsync(HttpMethod.Post, $"/accounts/{accountId}/cfd_tunnel", new { name, config_src = "cloudflare" }))["id"]!.ToString();

    public async Task<string> TunnelTokenAsync(string accountId, string tunnelId) =>
        (await CallAsync(HttpMethod.Get, $"/accounts/{accountId}/cfd_tunnel/{tunnelId}/token")).ToString();

    /// <summary>Finds the zone by walking up the hostname (works for multi-part TLDs like example.co.uk).</summary>
    public async Task<(string Id, string Name)> FindZoneAsync(string hostname)
    {
        var parts = hostname.Split('.');
        for (var i = 0; i < parts.Length - 1; i++)
        {
            var candidate = string.Join('.', parts[i..]);
            var zones = await CallAsync(HttpMethod.Get, $"/zones?name={Uri.EscapeDataString(candidate)}");
            if (zones.FirstOrDefault() is { } z) return (z["id"]!.ToString(), candidate);
        }
        throw new InstallerException($"No Cloudflare zone found for {hostname}.", "Add the domain to this Cloudflare account first.");
    }

    public async Task UpsertCnameAsync(string zoneId, string hostname, string target)
    {
        var existing = await CallAsync(HttpMethod.Get, $"/zones/{zoneId}/dns_records?name={Uri.EscapeDataString(hostname)}");
        var record = new { type = "CNAME", name = hostname, content = target, proxied = true };
        var cname = existing.FirstOrDefault(r => r["type"]?.ToString() == "CNAME");
        if (cname != null)
        {
            await CallAsync(HttpMethod.Put, $"/zones/{zoneId}/dns_records/{cname["id"]}", record);
            return;
        }
        if (existing.FirstOrDefault(r => r["type"]?.ToString() is "A" or "AAAA") is { } conflicting)
            throw new InstallerException($"{hostname} already has an {conflicting["type"]} record.",
                "Delete the A/AAAA record in Cloudflare DNS so the tunnel CNAME can be created.");
        await CallAsync(HttpMethod.Post, $"/zones/{zoneId}/dns_records", record);
    }

    /// <summary>Adds or updates hostname → service, keeping other ingress rules and the 404 catch-all last.</summary>
    public async Task SetIngressAsync(string accountId, string tunnelId, string hostname, string service)
    {
        JArray ingress;
        try
        {
            var current = await CallAsync(HttpMethod.Get, $"/accounts/{accountId}/cfd_tunnel/{tunnelId}/configurations");
            ingress = current["config"]?["ingress"] as JArray ?? new JArray();
        }
        catch (InstallerException)
        {
            ingress = new JArray();
        }

        var rules = ingress.Where(r => r["service"]?.ToString() != "http_status:404" && r["hostname"]?.ToString() != hostname).ToList();
        rules.Add(JObject.FromObject(new { hostname, service }));
        rules.Add(JObject.FromObject(new { service = "http_status:404" }));
        await CallAsync(HttpMethod.Put, $"/accounts/{accountId}/cfd_tunnel/{tunnelId}/configurations",
            new { config = new { ingress = new JArray(rules) } });
    }

    public async Task DeleteAsync(Action<string> log)
    {
        var env = EnvFile.Read();
        string? Val(string k) => env.TryGetValue(k, out var v) && v.Length > 0 ? v : null;
        if (Val("ZONE_ID") is { } zone && Val("CF_HOSTNAME") is { } host)
        {
            var records = await CallAsync(HttpMethod.Get, $"/zones/{zone}/dns_records?type=CNAME&name={Uri.EscapeDataString(host)}");
            foreach (var r in records)
            {
                await CallAsync(HttpMethod.Delete, $"/zones/{zone}/dns_records/{r["id"]}");
                log($"Deleted DNS record {host}");
            }
        }
        if (Val("ACCOUNT_ID") is { } account && Val("TUNNEL_ID") is { } tunnel)
        {
            try { await CallAsync(HttpMethod.Delete, $"/accounts/{account}/cfd_tunnel/{tunnel}/connections"); } catch { /* no live connections */ }
            await CallAsync(HttpMethod.Delete, $"/accounts/{account}/cfd_tunnel/{tunnel}");
            log($"Deleted tunnel {Val("TUNNEL_NAME") ?? tunnel}");
        }
    }

    public static string TunnelNameFor(string hostname) =>
        "FeatherPanel-" + new string(hostname.ToLowerInvariant().Select(c => char.IsLetterOrDigit(c) || c == '-' ? c : '-').ToArray());

    // ---- cloudflared on this host ------------------------------------------------------------

    public static async Task InstallCloudflaredAsync(Action<string> log)
    {
        // Older installs ran cloudflared in Docker; two connectors for one token fight each other.
        if (Shell.CommandExists("docker"))
            await Shell.RunAsync("docker", new[] { "rm", "-f", "cloudflared" });

        if (Shell.CommandExists("cloudflared"))
        {
            log("cloudflared already installed");
            return;
        }

        const string keyring = "/usr/share/keyrings/cloudflare-public-v2.gpg";
        const string list = "/etc/apt/sources.list.d/cloudflared.list";
        Directory.CreateDirectory("/usr/share/keyrings");
        if (!File.Exists(list))
        {
            var key = await Shell.RunAsync("curl", new[] { "-fsSL", "-o", keyring, "https://pkg.cloudflare.com/cloudflare-public-v2.gpg" }, log);
            if (!key.Ok) throw new InstallerException("Could not download the Cloudflare APT key.");
            await File.WriteAllTextAsync(list, $"deb [signed-by={keyring}] https://pkg.cloudflare.com/cloudflared any main\n");
        }
        await Apt.UpdateAsync(log);
        await Apt.EnsureAsync(new[] { "cloudflared" }, log);
    }

    public static async Task InstallServiceAsync(string token, Action<string> log)
    {
        const string unit = "/etc/systemd/system/cloudflared.service";
        if (File.Exists(unit) && (await File.ReadAllTextAsync(unit)).Contains($"--token {token}"))
        {
            log("cloudflared service already uses this token; restarting");
            await Shell.RunAsync("systemctl", new[] { "enable", "cloudflared" }, log);
            await Shell.RunAsync("systemctl", new[] { "restart", "cloudflared" }, log);
        }
        else
        {
            await RemoveServiceAsync(log);
            var r = await Shell.RunAsync("cloudflared", new[] { "service", "install", token }, log);
            if (!r.Ok) throw new InstallerException("cloudflared service install failed.", "Try running: cloudflared tunnel run --token <token>");
        }

        for (var i = 0; i < 10 && !await Shell.ServiceActiveAsync("cloudflared"); i++) await Task.Delay(1000);
        if (!await Shell.ServiceActiveAsync("cloudflared"))
            throw new InstallerException("cloudflared is installed but not running.", "Check: journalctl -u cloudflared -n 50");
    }

    /// <summary>cloudflared refuses a second `service install` while any of its units exist.</summary>
    public static async Task RemoveServiceAsync(Action<string> log)
    {
        var units = new[] { "/etc/systemd/system/cloudflared.service", "/etc/systemd/system/cloudflared-update.service", "/etc/systemd/system/cloudflared-update.timer" };
        if (!units.Any(File.Exists)) return;
        await Shell.RunAsync("systemctl", new[] { "stop", "cloudflared", "cloudflared-update.service", "cloudflared-update.timer" }, log);
        if (Shell.CommandExists("cloudflared")) await Shell.RunAsync("cloudflared", new[] { "service", "uninstall" }, log);
        foreach (var u in units) if (File.Exists(u)) File.Delete(u);
        if (Directory.Exists("/etc/systemd/system/cloudflared.service.d")) Directory.Delete("/etc/systemd/system/cloudflared.service.d", true);
        await Shell.RunAsync("systemctl", new[] { "daemon-reload" }, log);
    }

    public static async Task<TunnelStatus> StatusAsync()
    {
        var installed = Shell.CommandExists("cloudflared");
        var version = installed ? (await Shell.RunAsync("cloudflared", new[] { "--version" })).Output.Split('\n')[0].Trim() : null;
        var env = EnvFile.Read();
        return new TunnelStatus(installed, installed && await Shell.ServiceActiveAsync("cloudflared"),
            env.GetValueOrDefault("CF_HOSTNAME"), env.GetValueOrDefault("TUNNEL_NAME"), version);
    }
}
