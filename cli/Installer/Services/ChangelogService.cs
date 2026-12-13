using System.Globalization;
using System.Text;
using System.Text.Json;
using FeatherCli.Installer.Core;

namespace FeatherCli.Installer.Services;

/// <summary>One FeatherPanel release with its changelog, grouped the way mythicalsystems.org/changelogs shows it.</summary>
public sealed record PanelRelease(
    string Version,
    DateTime? Published,
    bool Security,
    string? Description,
    IReadOnlyList<string> Added,
    IReadOnlyList<string> Improved,
    IReadOnlyList<string> Fixed,
    IReadOnlyList<string> Updated,
    IReadOnlyList<string> Removed,
    string? Url,
    string? Notes = null)
{
    public int Changes => Added.Count + Improved.Count + Fixed.Count + Updated.Count + Removed.Count;
}

/// <summary>
/// What changed between the installed panel and the newest release. The changelog comes from
/// mythicalsystems.org/changelogs (structured: added, improved, fixed…) through <see cref="Inertia"/>; GitHub releases
/// are the fallback. Shown before an update and from the Panel section.
/// </summary>
public static class ChangelogService
{
    public const string PageUrl = "https://www.mythicalsystems.org/changelogs?project=featherpanel";
    private const string GitHubApi = "https://api.github.com/repos/MythicalLTD/FeatherPanel/releases?per_page=30";

    private static (DateTime At, IReadOnlyList<PanelRelease> Releases)? _cache;

    /// <summary>Newest first. Kept for an hour; empty when neither source answers.</summary>
    public static IReadOnlyList<PanelRelease>? Cached => _cache?.Releases;

    public static async Task<IReadOnlyList<PanelRelease>> ReleasesAsync(CancellationToken ct = default)
    {
        if (_cache is { } c && DateTime.UtcNow - c.At < TimeSpan.FromHours(1)) return c.Releases;
        using var http = new HttpClient { Timeout = TimeSpan.FromSeconds(15) };
        http.DefaultRequestHeaders.UserAgent.ParseAdd("feathercli");
        IReadOnlyList<PanelRelease> releases = Array.Empty<PanelRelease>();
        try
        {
            var json = await Inertia.FetchAsync(http, PageUrl, "changelogs/index", "releases", ct);
            if (json != null) releases = FromInertia(json);
        }
        catch (Exception ex) when (ex is HttpRequestException or TaskCanceledException or JsonException)
        {
            InstallLog.Warn($"Changelog from mythicalsystems.org failed: {ex.Message}");
        }
        if (releases.Count == 0)
        {
            try
            {
                releases = FromGitHub(await http.GetStringAsync(GitHubApi, ct));
            }
            catch (Exception ex) when (ex is HttpRequestException or TaskCanceledException or JsonException)
            {
                InstallLog.Warn($"Changelog from GitHub failed: {ex.Message}");
            }
        }
        // A failure is remembered for 10 minutes so the dashboard's background refresh doesn't hammer either site.
        _cache = (releases.Count > 0 ? DateTime.UtcNow : DateTime.UtcNow - TimeSpan.FromMinutes(50), releases);
        return releases;
    }

    /// <summary>Reads <c>props.releases</c> of the changelogs page.</summary>
    public static IReadOnlyList<PanelRelease> FromInertia(string json)
    {
        using var doc = JsonDocument.Parse(json);
        if (!doc.RootElement.TryGetProperty("props", out var props) || !props.TryGetProperty("releases", out var list) || list.ValueKind != JsonValueKind.Array)
            return Array.Empty<PanelRelease>();
        var result = new List<PanelRelease>();
        foreach (var r in list.EnumerateArray())
        {
            var version = Str(r, "version");
            if (version == null) continue;
            var description = Str(r, "description");
            // "Release v1.5.7" says nothing the heading doesn't.
            if (description != null && description.Trim().Equals($"Release {version}", StringComparison.OrdinalIgnoreCase)) description = null;
            result.Add(new PanelRelease(version, Date(Str(r, "published_at")), r.TryGetProperty("is_security_release", out var s) && s.ValueKind == JsonValueKind.True,
                description, Items(r, "changelog_added"), Items(r, "changelog_improved"), Items(r, "changelog_fixed"),
                Items(r, "changelog_updated"), Items(r, "changelog_removed"), Str(r, "github_html_url")));
        }
        return Sort(result);
    }

    /// <summary>GitHub's release list: the body is free Markdown, kept as notes.</summary>
    public static IReadOnlyList<PanelRelease> FromGitHub(string json)
    {
        using var doc = JsonDocument.Parse(json);
        if (doc.RootElement.ValueKind != JsonValueKind.Array) return Array.Empty<PanelRelease>();
        var result = new List<PanelRelease>();
        foreach (var r in doc.RootElement.EnumerateArray())
        {
            if (r.TryGetProperty("draft", out var d) && d.ValueKind == JsonValueKind.True) continue;
            if (r.TryGetProperty("prerelease", out var p) && p.ValueKind == JsonValueKind.True) continue;
            var tag = Str(r, "tag_name");
            if (tag == null) continue;
            var body = Str(r, "body");
            result.Add(new PanelRelease(tag, Date(Str(r, "published_at")), body?.Contains("security", StringComparison.OrdinalIgnoreCase) == true, null,
                Array.Empty<string>(), Array.Empty<string>(), Array.Empty<string>(), Array.Empty<string>(), Array.Empty<string>(),
                Str(r, "html_url"), body));
        }
        return Sort(result);
    }

    private static IReadOnlyList<PanelRelease> Sort(List<PanelRelease> list) =>
        list.OrderByDescending(r => Key(r.Version), Comparer<(Version, int)?>.Create(Compare)).ToList();

    /// <summary>
    /// Comparable form of "v1.5.7", "1.0.4.1" or "1.1.0-hotfix". A hotfix suffix sorts after its base; rc/beta/alpha
    /// before. Null for anything that is not a version (a dev build's branch name).
    /// </summary>
    public static (Version Version, int Suffix)? Key(string? text)
    {
        if (string.IsNullOrWhiteSpace(text)) return null;
        var t = text.Trim().TrimStart('v', 'V');
        var cut = t.IndexOfAny(new[] { '-', '+', ' ' });
        var core = cut < 0 ? t : t[..cut];
        var suffix = cut < 0 ? "" : t[(cut + 1)..].ToLowerInvariant();
        if (!core.Contains('.') || !System.Version.TryParse(core, out var v)) return null;
        var rank = suffix.Length == 0 ? 0 : suffix.StartsWith("rc") || suffix.StartsWith("beta") || suffix.StartsWith("alpha") || suffix.StartsWith("pre") ? -1 : 1;
        return (v, rank);
    }

    private static int Compare((Version Version, int Suffix)? a, (Version Version, int Suffix)? b) =>
        a is not { } x ? (b == null ? 0 : -1) : b is not { } y ? 1 : x.Version != y.Version ? x.Version.CompareTo(y.Version) : x.Suffix.CompareTo(y.Suffix);

    /// <summary>"1.4.0" → "v1.4.0", so the panel's own version reads like the release names. Non-versions stay as they are.</summary>
    public static string Display(string version) =>
        Key(version) != null && !version.StartsWith('v') && !version.StartsWith('V') ? "v" + version : version;

    /// <summary>Releases newer than <paramref name="installed"/>, newest first. An unknown version gets the latest few.</summary>
    public static IReadOnlyList<PanelRelease> Newer(IReadOnlyList<PanelRelease> releases, string? installed, int unknownCount = 5)
    {
        var mine = Key(installed);
        if (mine == null) return releases.Take(unknownCount).ToList();
        return releases.Where(r => Compare(Key(r.Version), mine) > 0).ToList();
    }

    public static bool IsLatest(IReadOnlyList<PanelRelease> releases, string? installed) =>
        releases.Count > 0 && Key(installed) is { } mine && Compare(mine, Key(releases[0].Version)) >= 0;

    /// <summary>"3 releases · 12 fixed · 4 added · security fixes".</summary>
    public static string Summary(IReadOnlyList<PanelRelease> releases)
    {
        var parts = new List<string> { releases.Count == 1 ? "1 release" : $"{releases.Count} releases" };
        void Add(int n, string word)
        {
            if (n > 0) parts.Add($"{n} {word}");
        }
        Add(releases.Sum(r => r.Added.Count), "added");
        Add(releases.Sum(r => r.Improved.Count), "improved");
        Add(releases.Sum(r => r.Fixed.Count), "fixed");
        Add(releases.Sum(r => r.Removed.Count), "removed");
        if (releases.Any(r => r.Security)) parts.Add("security fixes");
        return string.Join(" · ", parts);
    }

    /// <summary>All the given releases as one Markdown document for the reader.</summary>
    public static string Markdown(IReadOnlyList<PanelRelease> releases, string? installed)
    {
        var sb = new StringBuilder();
        foreach (var r in releases)
        {
            var mark = Key(installed) is { } mine && Compare(Key(r.Version), mine) == 0 ? " · installed" : "";
            sb.Append("## ").Append(r.Version);
            if (r.Published is { } at) sb.Append(" · ").Append(at.ToString("d MMM yyyy", CultureInfo.InvariantCulture));
            if (r.Security) sb.Append(" · security release");
            sb.Append(mark).Append("\n\n");
            if (r.Description != null) sb.Append(r.Description.Trim()).Append("\n\n");
            Section(sb, "Added", r.Added);
            Section(sb, "Improved", r.Improved);
            Section(sb, "Fixed", r.Fixed);
            Section(sb, "Updated", r.Updated);
            Section(sb, "Removed", r.Removed);
            if (r.Notes != null) sb.Append(r.Notes.Trim()).Append("\n\n");
            if (r.Changes == 0 && r.Notes == null && r.Description == null) sb.Append("No notes for this release.\n\n");
            if (r.Url != null) sb.Append("<").Append(r.Url).Append(">\n\n");
        }
        return sb.ToString().TrimEnd();
    }

    /// <summary>The reader document: what's between <paramref name="installed"/> and the newest release.</summary>
    public static LegalText Document(IReadOnlyList<PanelRelease> releases, string? installed, string title = "What's new")
    {
        var subtitle = installed == null ? Summary(releases) : $"from {Display(installed)} · {Summary(releases)}";
        return new LegalText(title, subtitle, Markdown(releases, installed), Markdown: true, PageUrl);
    }

    /// <summary>The running panel's version from its public settings, or null when it doesn't answer.</summary>
    public static async Task<string?> InstalledAsync(int port)
    {
        try
        {
            using var api = new PanelApi(port);
            using var cts = new CancellationTokenSource(TimeSpan.FromSeconds(4));
            return (await api.PublicSettingsAsync(cts.Token)).GetValueOrDefault("app_version");
        }
        catch (Exception ex) when (ex is HttpRequestException or OperationCanceledException or JsonException)
        {
            return null;
        }
    }

    private static void Section(StringBuilder sb, string name, IReadOnlyList<string> items)
    {
        if (items.Count == 0) return;
        sb.Append("**").Append(name).Append("**\n\n");
        foreach (var i in items) sb.Append("- ").Append(i.Replace("\n", " ").Trim()).Append('\n');
        sb.Append('\n');
    }

    private static string? Str(JsonElement e, string key) =>
        e.TryGetProperty(key, out var v) && v.ValueKind == JsonValueKind.String ? v.GetString() : null;

    private static IReadOnlyList<string> Items(JsonElement e, string key) =>
        e.TryGetProperty(key, out var v) && v.ValueKind == JsonValueKind.Array
            ? v.EnumerateArray().Where(x => x.ValueKind == JsonValueKind.String).Select(x => x.GetString()!).Where(x => x.Trim().Length > 0).ToList()
            : Array.Empty<string>();

    private static DateTime? Date(string? s) =>
        DateTime.TryParse(s, CultureInfo.InvariantCulture, DateTimeStyles.AdjustToUniversal | DateTimeStyles.AssumeUniversal, out var d) ? d : null;
}
