using System.Net;
using System.Text.Json;
using System.Text.Json.Nodes;
using FeatherCli.Installer.Core;

namespace FeatherCli.Installer.Services;

/// <summary>
/// Talks to the panel's HTTP API on the local port, as the browser would: the session cookie from register or
/// login signs the admin calls. No Origin header is sent, so the panel's cross-site check doesn't apply.
/// </summary>
public sealed class PanelApi : IDisposable
{
    private readonly HttpClient _http;
    private string? _session;

    public string BaseUrl { get; }

    public PanelApi(int port, string? baseUrl = null, HttpMessageHandler? handler = null)
    {
        BaseUrl = (baseUrl ?? $"http://127.0.0.1:{port}").TrimEnd('/');
        // Cookies are handled by hand: the panel marks them Secure behind an HTTPS proxy, and a cookie jar would
        // then refuse to send them back over the plain local port.
        _http = new HttpClient(handler ?? new HttpClientHandler { UseCookies = false, AllowAutoRedirect = false })
        {
            Timeout = TimeSpan.FromSeconds(30),
        };
        _http.DefaultRequestHeaders.UserAgent.ParseAdd("feathercli");
        _http.DefaultRequestHeaders.Accept.ParseAdd("application/json");
    }

    public bool SignedIn => _session != null;

    public sealed record Result(bool Ok, int Status, string Message, string? Code, JsonNode? Data);

    /// <summary>Waits until the API answers with JSON (first boot runs migrations, which takes a while).</summary>
    public async Task<bool> WaitReadyAsync(TimeSpan timeout, Action<string>? note = null, CancellationToken ct = default)
    {
        var until = DateTime.UtcNow + timeout;
        var tries = 0;
        while (DateTime.UtcNow < until && !ct.IsCancellationRequested)
        {
            tries++;
            try
            {
                var r = await SendAsync(HttpMethod.Get, "/api/system/settings", null, ct);
                if (r.Ok && r.Data?["settings"] != null) return true;
                note?.Invoke($"API answered {r.Status}, waiting ({tries})");
            }
            catch (Exception ex) when (ex is HttpRequestException or TaskCanceledException or JsonException)
            {
                note?.Invoke($"waiting for the API ({tries})");
            }
            await Task.Delay(TimeSpan.FromSeconds(3), ct);
        }
        return false;
    }

    /// <summary>The public settings (app_name, app_url, registration_enabled, captcha …) as strings.</summary>
    public async Task<Dictionary<string, string>> PublicSettingsAsync(CancellationToken ct = default)
    {
        var r = await SendAsync(HttpMethod.Get, "/api/system/settings", null, ct);
        var map = new Dictionary<string, string>();
        if (r.Data?["settings"] is JsonObject o)
            foreach (var (k, v) in o) map[k] = v is JsonValue jv ? jv.ToString() : v?.ToJsonString() ?? "";
        return map;
    }

    public async Task<Result> RegisterAsync(string username, string email, string password, string firstName, string lastName, CancellationToken ct = default)
    {
        var r = await SendAsync(HttpMethod.Put, "/api/user/auth/register", new
        {
            username, email, password, first_name = firstName, last_name = lastName,
        }, ct);
        return r;
    }

    public Task<Result> LoginAsync(string usernameOrEmail, string password, CancellationToken ct = default) =>
        SendAsync(HttpMethod.Put, "/api/user/auth/login", new { username_or_email = usernameOrEmail, password }, ct);

    /// <summary>Saves admin settings in one call; the panel validates all of them before it stores any.</summary>
    public Task<Result> SaveSettingsAsync(IReadOnlyDictionary<string, string> settings, CancellationToken ct = default) =>
        SendAsync(HttpMethod.Patch, "/api/admin/settings", settings, ct);

    public Task<Result> CompleteSetupAsync(CancellationToken ct = default) =>
        SendAsync(HttpMethod.Post, "/api/admin/setup/complete", new { }, ct);

    public async Task<Result> SendAsync(HttpMethod method, string path, object? body, CancellationToken ct = default)
    {
        using var req = new HttpRequestMessage(method, BaseUrl + path);
        // A plain string body carries Content-Length; JsonContent streams chunked, which some proxies refuse.
        if (body != null) req.Content = new StringContent(JsonSerializer.Serialize(body), System.Text.Encoding.UTF8, "application/json");
        if (_session != null) req.Headers.Add("Cookie", $"remember_token={_session}");
        using var res = await _http.SendAsync(req, ct);
        Capture(res);
        var text = await res.Content.ReadAsStringAsync(ct);
        JsonNode? json = null;
        try
        {
            json = text.Length > 0 ? JsonNode.Parse(text) : null;
        }
        catch (JsonException)
        {
            // Not JSON: a proxy error page or the frontend's HTML. Report the status below.
        }
        if (json is not JsonObject obj)
            return new Result(false, (int)res.StatusCode, res.IsSuccessStatusCode ? "The panel did not answer with JSON" : $"HTTP {(int)res.StatusCode}", null, null);
        var ok = res.IsSuccessStatusCode && obj["success"]?.GetValue<bool>() != false;
        var message = (obj["error_message"] ?? obj["message"])?.ToString() ?? $"HTTP {(int)res.StatusCode}";
        return new Result(ok, (int)res.StatusCode, message, obj["error_code"]?.ToString(), obj["data"]);
    }

    private void Capture(HttpResponseMessage res)
    {
        if (!res.Headers.TryGetValues("Set-Cookie", out var cookies)) return;
        foreach (var c in cookies)
        {
            var token = SessionFromSetCookie(c);
            if (token != null) _session = token.Length == 0 ? null : token;
        }
    }

    /// <summary>The remember_token value from a Set-Cookie header, "" when it clears the cookie, null for other cookies.</summary>
    public static string? SessionFromSetCookie(string header)
    {
        var first = header.Split(';', 2)[0].Trim();
        var eq = first.IndexOf('=');
        if (eq <= 0 || first[..eq] != "remember_token") return null;
        var value = WebUtility.UrlDecode(first[(eq + 1)..]);
        if (value.Length == 0 || value == "deleted") return "";
        var expires = header.Split(';').Select(p => p.Trim()).FirstOrDefault(p => p.StartsWith("expires=", StringComparison.OrdinalIgnoreCase));
        if (expires != null && DateTime.TryParse(expires[8..], System.Globalization.CultureInfo.InvariantCulture,
                System.Globalization.DateTimeStyles.AdjustToUniversal | System.Globalization.DateTimeStyles.AssumeUniversal, out var when)
            && when < DateTime.UtcNow)
            return "";
        return value;
    }

    public void Dispose() => _http.Dispose();
}

/// <summary>
/// Reads the panel database directly through its MariaDB container: counts for the dashboard and whether any
/// account exists yet. Credentials come from the container's own environment, so nothing is read from disk here.
/// </summary>
public static class PanelDb
{
    public const string Container = "featherpanel_mysql";

    public static async Task<string?> QueryAsync(string sql, CancellationToken ct = default)
    {
        using var cts = CancellationTokenSource.CreateLinkedTokenSource(ct);
        cts.CancelAfter(TimeSpan.FromSeconds(8));
        try
        {
            var r = await Shell.RunAsync("docker", new[]
            {
                "exec", Container, "sh", "-c",
                "mariadb -uroot -p\"$MARIADB_ROOT_PASSWORD\" \"${MARIADB_DATABASE:-featherpanel}\" -N -B -e \"$0\"", sql,
            }, ct: cts.Token);
            return r.Ok ? r.Output.Trim() : null;
        }
        catch (OperationCanceledException)
        {
            return null;
        }
    }

    public sealed record Counts(int Users, int Servers, int ServersRunning, int Nodes, int Locations, int Databases,
        string? AppName, string? AppUrl, bool SetupCompleted, long DbBytes);

    public static async Task<Counts?> CountsAsync(CancellationToken ct = default)
    {
        const string sql =
            "SELECT " +
            "(SELECT COUNT(*) FROM featherpanel_users WHERE deleted='false')," +
            "(SELECT COUNT(*) FROM featherpanel_servers)," +
            "(SELECT COUNT(*) FROM featherpanel_servers WHERE status='running')," +
            "(SELECT COUNT(*) FROM featherpanel_nodes)," +
            "(SELECT COUNT(*) FROM featherpanel_locations)," +
            "(SELECT COUNT(*) FROM featherpanel_databases)," +
            "(SELECT value FROM featherpanel_settings WHERE name='app_name' ORDER BY id DESC LIMIT 1)," +
            "(SELECT value FROM featherpanel_settings WHERE name='app_url' ORDER BY id DESC LIMIT 1)," +
            "(SELECT value FROM featherpanel_settings WHERE name='setup_completed' ORDER BY id DESC LIMIT 1)," +
            "(SELECT COALESCE(SUM(data_length+index_length),0) FROM information_schema.tables WHERE table_schema=DATABASE())";
        var line = await QueryAsync(sql, ct);
        return line == null ? null : ParseCounts(line);
    }

    /// <summary>Parses the tab-separated row of <see cref="CountsAsync"/>. "NULL" marks a missing setting.</summary>
    public static Counts? ParseCounts(string line)
    {
        var p = line.Split('\n')[0].Split('\t');
        if (p.Length < 10) return null;
        int N(int i) => int.TryParse(p[i], out var n) ? n : 0;
        string? S(int i) => p[i] is "NULL" or "" ? null : p[i];
        return new Counts(N(0), N(1), N(2), N(3), N(4), N(5), S(6), S(7), p[8] == "true",
            long.TryParse(p[9], out var b) ? b : 0);
    }
}
