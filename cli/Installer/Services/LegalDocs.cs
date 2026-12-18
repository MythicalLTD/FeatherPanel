using System.Net;
using System.Text.Json;
using System.Text.RegularExpressions;
using FeatherCli.Installer.Core;

namespace FeatherCli.Installer.Services;

/// <summary>A legal document fetched for reading in the terminal.</summary>
public sealed record LegalText(string Title, string? Subtitle, string Body, bool Markdown, string Url, string? Error = null);

/// <summary>
/// Fetches the terms, privacy policy, EULA and license so they can be read in the terminal. mythicalsystems.org is a
/// Laravel + Inertia app, so the documents come from <see cref="Inertia"/> as JSON (the <c>page</c> prop: title,
/// subtitle, Markdown body). If that ever stops working, the full HTML page is read instead (the same data sits in
/// its embedded page JSON). The license comes as plain text from GitHub. Results are kept for
/// the rest of the run.
/// </summary>
public static class LegalDocs
{
    private static readonly Dictionary<string, LegalText> Cache = new();

    public static async Task<LegalText> FetchAsync(TermsService.Document doc, CancellationToken ct = default)
    {
        if (Cache.TryGetValue(doc.Url, out var cached)) return cached;
        try
        {
            using var http = new HttpClient { Timeout = TimeSpan.FromSeconds(15) };
            http.DefaultRequestHeaders.UserAgent.ParseAdd("feathercli");
            var url = RawUrl(doc.Url);
            LegalText? result = null;
            if (url == doc.Url)
            {
                var json = await Inertia.FetchAsync(http, url, "legal/show", "page", ct);
                if (json != null) result = FromInertiaJson(json, doc);
            }
            if (result == null)
            {
                var text = await http.GetStringAsync(url, ct);
                result = url != doc.Url || !text.TrimStart().StartsWith('<')
                    ? new LegalText(doc.Name, null, text, Markdown: false, doc.Url)
                    : FromInertiaPage(text, doc) ?? new LegalText(doc.Name, null, StripHtml(text), Markdown: false, doc.Url);
            }
            Cache[doc.Url] = result;
            return result;
        }
        catch (Exception ex) when (ex is HttpRequestException or TaskCanceledException)
        {
            InstallLog.Warn($"Could not load {doc.Url}: {ex.Message}");
            return new LegalText(doc.Name, null, "", false, doc.Url, ex is TaskCanceledException ? "timed out" : ex.Message);
        }
    }

    /// <summary>GitHub "blob" pages are HTML; their raw form is the file itself.</summary>
    public static string RawUrl(string url)
    {
        var m = Regex.Match(url, @"^https://github\.com/([^/]+)/([^/]+)/blob/(.+)$");
        return m.Success ? $"https://raw.githubusercontent.com/{m.Groups[1].Value}/{m.Groups[2].Value}/{m.Groups[3].Value}" : url;
    }

    /// <summary>Reads title, subtitle and Markdown body from an Inertia page's embedded JSON, or null.</summary>
    public static LegalText? FromInertiaPage(string html, TermsService.Document doc)
    {
        var m = Regex.Match(html, @"<script[^>]*data-page[^>]*>(.*?)</script>", RegexOptions.Singleline);
        string? json = m.Success ? m.Groups[1].Value : null;
        if (json == null)
        {
            // Older Inertia puts it in a data-page attribute instead.
            var attr = Regex.Match(html, "data-page=\"(\\{[^\"]+)\"");
            if (attr.Success) json = WebUtility.HtmlDecode(attr.Groups[1].Value);
        }
        return json == null ? null : FromInertiaJson(json, doc);
    }

    /// <summary>Reads title, subtitle and Markdown body from an Inertia page object (<c>props.page</c>), or null.</summary>
    public static LegalText? FromInertiaJson(string json, TermsService.Document doc)
    {
        try
        {
            using var parsed = JsonDocument.Parse(json);
            if (!parsed.RootElement.TryGetProperty("props", out var props) || !props.TryGetProperty("page", out var page)) return null;
            string? S(string key) => page.TryGetProperty(key, out var v) && v.ValueKind == JsonValueKind.String ? v.GetString() : null;
            var body = S("body");
            if (string.IsNullOrWhiteSpace(body)) return null;
            return new LegalText(S("title") ?? doc.Name, S("subtitle"), body, Markdown: true, doc.Url);
        }
        catch (JsonException)
        {
            return null;
        }
    }

    public static string StripHtml(string html)
    {
        var t = Regex.Replace(html, @"(?is)<(script|style|head)[^>]*>.*?</\1>", "");
        t = Regex.Replace(t, @"(?i)<\s*(br|/p|/h\d|/li|/div)\s*/?>", "\n");
        t = WebUtility.HtmlDecode(Regex.Replace(t, "<[^>]+>", ""));
        return Regex.Replace(t, @"\n\s*\n\s*\n+", "\n\n").Trim();
    }
}
