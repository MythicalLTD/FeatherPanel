using System.Net;
using System.Text;
using FeatherCli.Installer.Flows;
using FeatherCli.Installer.Services;
using FeatherCli.Installer.Ui;

namespace FeatherCli.Tests;

public class PanelApiTests
{
    /// <summary>Answers like the panel: register sets the session cookie, admin calls need it back.</summary>
    private sealed class FakePanel : HttpMessageHandler
    {
        public List<(string Method, string Path, string? Cookie, string Body)> Calls { get; } = new();

        protected override async Task<HttpResponseMessage> SendAsync(HttpRequestMessage request, CancellationToken ct)
        {
            var body = request.Content == null ? "" : await request.Content.ReadAsStringAsync(ct);
            var cookie = request.Headers.TryGetValues("Cookie", out var v) ? string.Join(";", v) : null;
            Calls.Add((request.Method.Method, request.RequestUri!.AbsolutePath, cookie, body));
            HttpResponseMessage Json(int status, string json) =>
                new((HttpStatusCode)status) { Content = new StringContent(json, Encoding.UTF8, "application/json") };

            switch (request.RequestUri.AbsolutePath)
            {
                case "/api/system/settings":
                    return Json(200, """{"success":true,"data":{"settings":{"app_name":"FeatherPanel","registration_enabled":"true","telemetry":true}}}""");
                case "/api/user/auth/register":
                    var r = Json(200, """{"success":true,"message":"ok","data":{"requires_email_verification":false}}""");
                    r.Headers.Add("Set-Cookie", "remember_token=abc%2B123; expires=Fri, 01 Jan 2100 00:00:00 GMT; path=/; secure; httponly; samesite=Lax");
                    return r;
                case "/api/admin/settings":
                    return cookie == "remember_token=abc+123"
                        ? Json(200, """{"success":true,"message":"saved","data":{}}""")
                        : Json(401, """{"success":false,"error_message":"Unauthorized","error_code":"UNAUTHORIZED"}""");
                default:
                    return new HttpResponseMessage(HttpStatusCode.NotFound) { Content = new StringContent("<html>not found</html>") };
            }
        }
    }

    [Fact]
    public async Task RegisterKeepsTheSessionForAdminCalls()
    {
        var fake = new FakePanel();
        using var api = new PanelApi(0, "http://panel.test", fake);
        Assert.False((await api.SaveSettingsAsync(new Dictionary<string, string> { ["app_name"] = "x" })).Ok);

        var reg = await api.RegisterAsync("admin", "a@b.co", "Sup3r-secret!", "Ada", "Lovelace");
        Assert.True(reg.Ok);
        Assert.True(api.SignedIn);

        var save = await api.SaveSettingsAsync(new Dictionary<string, string> { ["app_name"] = "My Host" });
        Assert.True(save.Ok);
        var patch = fake.Calls.Last();
        Assert.Equal("PATCH", patch.Method);
        Assert.Contains("\"app_name\":\"My Host\"", patch.Body);
        Assert.Contains("\"first_name\":\"Ada\"", fake.Calls.Single(c => c.Path == "/api/user/auth/register").Body);
    }

    [Fact]
    public async Task ErrorsCarryTheCode()
    {
        using var api = new PanelApi(0, "http://panel.test", new FakePanel());
        var r = await api.SaveSettingsAsync(new Dictionary<string, string>());
        Assert.False(r.Ok);
        Assert.Equal(401, r.Status);
        Assert.Equal("UNAUTHORIZED", r.Code);
        Assert.Equal("Unauthorized", r.Message);
    }

    [Fact]
    public async Task HtmlIsNotSuccess()
    {
        using var api = new PanelApi(0, "http://panel.test", new FakePanel());
        var r = await api.SendAsync(HttpMethod.Get, "/nope", null);
        Assert.False(r.Ok);
        Assert.Equal(404, r.Status);
    }

    [Fact]
    public async Task PublicSettingsAreStrings()
    {
        using var api = new PanelApi(0, "http://panel.test", new FakePanel());
        var s = await api.PublicSettingsAsync();
        Assert.Equal("FeatherPanel", s["app_name"]);
        Assert.Equal("true", s["telemetry"]);
        Assert.True(await api.WaitReadyAsync(TimeSpan.FromSeconds(2)));
    }

    [Theory]
    [InlineData("remember_token=abc; path=/; HttpOnly", "abc")]
    [InlineData("remember_token=a%3Db; path=/", "a=b")]
    [InlineData("remember_token=; expires=Thu, 01 Jan 1970 00:00:00 GMT; path=/", "")]
    [InlineData("remember_token=old; expires=Thu, 01 Jan 1970 00:00:00 GMT; path=/", "")]
    [InlineData("PHPSESSID=zzz; path=/", null)]
    public void ReadsTheSessionCookie(string header, string? expected) =>
        Assert.Equal(expected, PanelApi.SessionFromSetCookie(header));
}

public class PanelDbTests
{
    [Fact]
    public void ParsesTheCountsRow()
    {
        var c = PanelDb.ParseCounts("3\t12\t9\t2\t1\t4\tMy Host\thttps://panel.example.com\ttrue\t5242880");
        Assert.NotNull(c);
        Assert.Equal(3, c!.Users);
        Assert.Equal(12, c.Servers);
        Assert.Equal(9, c.ServersRunning);
        Assert.Equal(2, c.Nodes);
        Assert.Equal("My Host", c.AppName);
        Assert.True(c.SetupCompleted);
        Assert.Equal(5242880, c.DbBytes);
    }

    [Fact]
    public void NullSettingsAndShortRows()
    {
        var c = PanelDb.ParseCounts("0\t0\t0\t0\t0\t0\tNULL\tNULL\tNULL\t0");
        Assert.Null(c!.AppName);
        Assert.False(c.SetupCompleted);
        Assert.Null(PanelDb.ParseCounts("1\t2"));
    }
}

public class OobeTests
{
    [Fact]
    public void SettingsCoverEveryFeature()
    {
        var a = new OobeAnswers { PanelName = "X", PanelUrl = "https://x.io", Timezone = "UTC", Registration = false, Telemetry = false };
        a.Enabled.Add("module_game_enabled");
        var s = a.Settings();
        Assert.Equal("true", s["module_game_enabled"]);
        Assert.Equal("false", s["module_web_enabled"]);
        Assert.Equal("false", s["registration_enabled"]);
        Assert.Equal("false", s["telemetry"]);
        Assert.False(s.ContainsKey("app_support_url"));
        Assert.All(OobeFlow.Features, f => Assert.True(s.ContainsKey(f.Key)));
    }

    [Theory]
    [InlineData("https://panel.example.com", true)]
    [InlineData("http://1.2.3.4:4831", true)]
    [InlineData("panel.example.com", false)]
    [InlineData("ftp://x.io", false)]
    [InlineData("https://x.io/?a=1", false)]
    public void Urls(string url, bool ok) => Assert.Equal(ok, OobeFlow.UrlError(url) == null);

    [Fact]
    public void InstallAddressBeatsThePlaceholder()
    {
        Assert.Equal("https://my.host", OobeFlow.BestUrl("https://my.host/", "https://featherpanel.mythical.systems"));
        Assert.Equal("https://real.host", OobeFlow.BestUrl("http://<server-ip>:4831", "https://real.host/"));
    }

    [Theory]
    [InlineData("Ada", "ada")]
    [InlineData("Jo", "admin")]
    [InlineData("Zoë-Ann", "zoann")]
    public void UsernameSuggestion(string first, string expected) => Assert.Equal(expected, OobeFlow.Suggest(first));

    [Theory]
    [InlineData("UTC", true)]
    [InlineData("Europe/Berlin", true)]
    [InlineData("Etc/UTC", false)]
    [InlineData("Mars/Olympus", false)]
    public void Timezones(string tz, bool ok) => Assert.Equal(ok, OobeFlow.TimezoneValid(tz));

    [Theory]
    [InlineData("USERNAME_ALREADY_EXISTS", true, "username")]
    [InlineData("PASSWORD_POLICY_VIOLATION", true, "password")]
    [InlineData("INVALID_CREDENTIALS", false, "login")]
    [InlineData("INVALID_CREDENTIALS", true, null)]
    [InlineData("CAPTCHA_TOKEN_REQUIRED", true, null)]
    public void FixableErrors(string code, bool creating, string? field) =>
        Assert.Equal(field, OobeFlow.Fixable(new PanelApi.Result(false, 400, "x", code, null), creating));
}

public class PasswordMeterTests
{
    [Theory]
    [InlineData("", 0)]
    [InlineData("password1", 0)]
    [InlineData("aaaaaaaaaaaa", 1)]
    [InlineData("Tr0ub4dor&3x", 3)]
    [InlineData("correct horse battery staple", 4)]
    public void Scores(string password, int expected) => Assert.Equal(expected, PasswordMeter.Score(password));
}

public class FeatureKeyTests
{
    [Theory]
    [InlineData("game", "module_game_enabled")]
    [InlineData("Tickets", "ticket_system_enabled")]
    [InlineData("kb", "knowledgebase_enabled")]
    [InlineData("vps", "module_vds_enabled")]
    [InlineData("status_page_enabled", "status_page_enabled")]
    [InlineData("nope", null)]
    public void Names(string name, string? key) => Assert.Equal(key, OobeFlow.FeatureKey(name));
}
