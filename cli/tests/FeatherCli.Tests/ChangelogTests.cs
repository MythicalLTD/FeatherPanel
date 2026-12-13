using FeatherCli.Installer.Services;
using FeatherCli.Installer.Tui;

namespace FeatherCli.Tests;

public class ChangelogTests
{
    private const string Page = """
        {"component":"changelogs/index","props":{"errors":{},"releases":[
          {"version":"v1.5.6","description":"Release v1.5.6","is_security_release":false,"changelog_added":["Thing A"],"changelog_improved":[],"changelog_fixed":["Bug 1","Bug 2"],"changelog_removed":[],"changelog_updated":[],"github_html_url":"https://github.com/x/releases/tag/v1.5.6","published_at":"2026-11-20T10:00:00+00:00"},
          {"version":"v1.5.7","description":"Release v1.5.7","is_security_release":true,"changelog_added":[],"changelog_improved":["Faster"],"changelog_fixed":["Bug 3"],"changelog_removed":[],"changelog_updated":[],"github_html_url":"https://github.com/x/releases/tag/v1.5.7","published_at":"2026-12-02T18:27:22+00:00"},
          {"version":"v1.1.0-hotfix","description":"Hotfix for login","is_security_release":false,"changelog_added":[],"changelog_improved":[],"changelog_fixed":["Login"],"changelog_removed":[],"changelog_updated":[],"github_html_url":null,"published_at":null},
          {"version":"v1.1.0","description":"","is_security_release":false,"changelog_added":[],"changelog_improved":[],"changelog_fixed":[],"changelog_removed":[],"changelog_updated":[],"github_html_url":null,"published_at":null}
        ]}}
        """;

    [Fact]
    public void ReadsAndSortsTheChangelogPage()
    {
        var releases = ChangelogService.FromInertia(Page);
        Assert.Equal(new[] { "v1.5.7", "v1.5.6", "v1.1.0-hotfix", "v1.1.0" }, releases.Select(r => r.Version));
        var latest = releases[0];
        Assert.True(latest.Security);
        Assert.Null(latest.Description); // "Release v1.5.7" adds nothing
        Assert.Equal(new[] { "Faster" }, latest.Improved);
        Assert.Equal(new DateTime(2026, 12, 2, 18, 27, 22, DateTimeKind.Utc), latest.Published);
        Assert.Equal("Hotfix for login", releases[2].Description);
    }

    [Theory]
    [InlineData("1.5.7", "v1.5.6", true)]
    [InlineData("v1.0.4.1", "1.0.4", true)]
    [InlineData("1.1.0-hotfix", "1.1.0", true)]
    [InlineData("1.2.0-rc1", "1.2.0", false)]
    [InlineData("1.10.0", "1.9.9", true)]
    public void ComparesVersions(string a, string b, bool aIsNewer)
    {
        var releases = ChangelogService.FromInertia("{\"props\":{\"releases\":[{\"version\":\"" + a + "\"},{\"version\":\"" + b + "\"}]}}");
        Assert.Equal(aIsNewer ? a : b, releases[0].Version);
    }

    [Theory]
    [InlineData("develop")]
    [InlineData("")]
    [InlineData(null)]
    [InlineData("7")]
    public void NonVersionsAreUnknown(string? text) => Assert.Null(ChangelogService.Key(text));

    [Fact]
    public void NewerThanInstalled()
    {
        var releases = ChangelogService.FromInertia(Page);
        Assert.Equal(new[] { "v1.5.7", "v1.5.6" }, ChangelogService.Newer(releases, "1.2.0").Select(r => r.Version));
        Assert.Equal(new[] { "v1.5.7" }, ChangelogService.Newer(releases, "1.5.6").Select(r => r.Version));
        Assert.Empty(ChangelogService.Newer(releases, "1.5.7"));
        Assert.Equal(2, ChangelogService.Newer(releases, "develop", unknownCount: 2).Count);
        Assert.True(ChangelogService.IsLatest(releases, "1.5.7"));
        Assert.True(ChangelogService.IsLatest(releases, "1.6.0"));
        Assert.False(ChangelogService.IsLatest(releases, "1.5.6"));
        Assert.False(ChangelogService.IsLatest(releases, null));
    }

    [Fact]
    public void SummarisesAndWritesMarkdown()
    {
        var newer = ChangelogService.Newer(ChangelogService.FromInertia(Page), "1.5.5");
        Assert.Equal("2 releases · 1 added · 1 improved · 3 fixed · security fixes", ChangelogService.Summary(newer));
        var md = ChangelogService.Markdown(newer, "1.5.6");
        Assert.Contains("## v1.5.7 · 2 Dec 2026 · security release\n", md);
        Assert.Contains("## v1.5.6 · 20 Nov 2026 · installed\n", md);
        Assert.Contains("**Fixed**\n\n- Bug 1\n- Bug 2\n", md);
        Assert.Contains("<https://github.com/x/releases/tag/v1.5.7>", md);
        Assert.DoesNotContain("Release v1.5.7", md);
    }

    [Fact]
    public void GitHubFallbackKeepsNotesAndSkipsPrereleases()
    {
        const string json = """
            [{"tag_name":"v1.5.8-beta","prerelease":true,"body":"beta"},
             {"tag_name":"v1.5.7","prerelease":false,"draft":false,"body":"### Fixed\n- Security: XSS","html_url":"https://github.com/x/v1.5.7","published_at":"2026-12-02T18:27:22Z"}]
            """;
        var releases = ChangelogService.FromGitHub(json);
        var only = Assert.Single(releases);
        Assert.Equal("v1.5.7", only.Version);
        Assert.True(only.Security);
        Assert.Contains("- Security: XSS", ChangelogService.Markdown(releases, null));
    }

    [Fact]
    public void BadJsonGivesNothing() =>
        Assert.Empty(ChangelogService.FromInertia("""{"props":{"errors":{}}}"""));
}

public class CertificateDueTests
{
    private static CertInfo Cert(string name, int days) => new(name, CertSource.LetsEncrypt, "", "", name, new[] { name }, "LE",
        DateTime.UtcNow.AddDays(-60), DateTime.UtcNow.AddDays(days).AddHours(1), "ECDSA");

    [Fact]
    public void DueMeansExpiredOrWithinTwoWeeks()
    {
        var due = CertificateService.Due(new[] { Cert("ok", 60), Cert("soon", 10), Cert("gone", -30), Cert("edge", CertificateService.DueDays) });
        Assert.Equal(new[] { "gone", "soon", "edge" }, due.Select(c => c.Name));
    }

    [Fact]
    public async Task UnknownHostsResolveToNothing() =>
        Assert.Empty(await CertificateService.ResolveAsync("does-not-exist.invalid"));
}

public class HelpTextTests
{
    [Theory]
    [InlineData("Overview")]
    [InlineData("Panel")]
    [InlineData("Services")]
    [InlineData("Daemons")]
    [InlineData("Access")]
    [InlineData("Certificates")]
    [InlineData("Backups")]
    [InlineData("Databases")]
    [InlineData("Settings")]
    [InlineData("Health")]
    [InlineData("Logs")]
    public void EverySectionIsExplained(string section) => Assert.NotEmpty(HelpText.About(section));

    [Fact]
    public void LabelSpecificTextWinsOverTheKey()
    {
        var restart = new TuiAction('r', "Restart", () => Task.CompletedTask);
        var leftovers = new TuiAction('r', "Remove leftovers of the old install", () => Task.CompletedTask);
        Assert.StartsWith("Restarts", HelpText.Action("Panel", restart));
        Assert.StartsWith("Removes what an earlier install", HelpText.Action("Panel", leftovers));
        Assert.Null(HelpText.Action("Nowhere", restart));
    }
}
