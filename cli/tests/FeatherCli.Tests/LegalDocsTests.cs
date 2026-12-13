using FeatherCli.Installer.Services;
using FeatherCli.Installer.Ui;
using System.Net;
using System.Text;
using Spectre.Console;

namespace FeatherCli.Tests;

public class LegalDocsTests
{
    private static readonly TermsService.Document Doc = new("Terms of Service", "https://example.test/terms", "what you agree to");

    [Fact]
    public void GithubBlobBecomesRaw()
    {
        Assert.Equal("https://raw.githubusercontent.com/MythicalLTD/FeatherPanel/main/LICENSE",
            LegalDocs.RawUrl("https://github.com/MythicalLTD/FeatherPanel/blob/main/LICENSE"));
        Assert.Equal("https://www.mythicalsystems.org/terms", LegalDocs.RawUrl("https://www.mythicalsystems.org/terms"));
    }

    [Fact]
    public void ReadsTheInertiaScriptTag()
    {
        const string html = """
            <html><body><div id="app"></div>
            <script data-page="app" type="application/json">{"component":"Legal","props":{"page":{"title":"Terms","subtitle":"Read me","body":"## 1. Scope\n\nHello **world**."}}}</script>
            </body></html>
            """;
        var text = LegalDocs.FromInertiaPage(html, Doc);
        Assert.NotNull(text);
        Assert.Equal("Terms", text!.Title);
        Assert.Equal("Read me", text.Subtitle);
        Assert.True(text.Markdown);
        Assert.StartsWith("## 1. Scope", text.Body);
    }

    [Fact]
    public void ReadsTheOlderDataPageAttribute()
    {
        const string html = "<div id=\"app\" data-page=\"{&quot;props&quot;:{&quot;page&quot;:{&quot;body&quot;:&quot;Body text&quot;}}}\"></div>";
        var text = LegalDocs.FromInertiaPage(html, Doc);
        Assert.Equal("Body text", text?.Body);
        Assert.Equal("Terms of Service", text?.Title);
    }

    [Theory]
    [InlineData("<html><body>no data</body></html>")]
    [InlineData("<script data-page=\"app\">{not json</script>")]
    [InlineData("<script data-page=\"app\">{\"props\":{\"page\":{\"body\":\"\"}}}</script>")]
    public void NoBodyMeansNull(string html) => Assert.Null(LegalDocs.FromInertiaPage(html, Doc));

    private sealed class InertiaServer : HttpMessageHandler
    {
        public readonly List<HttpRequestMessage> Seen = new();
        protected override Task<HttpResponseMessage> SendAsync(HttpRequestMessage request, CancellationToken ct)
        {
            Seen.Add(request);
            var version = request.Headers.TryGetValues("X-Inertia-Version", out var v) ? v.First() : "";
            if (version != "abc123")
            {
                var conflict = new HttpResponseMessage(HttpStatusCode.Conflict);
                conflict.Headers.Add("X-Inertia-Version", "abc123");
                return Task.FromResult(conflict);
            }
            const string json = "{\"component\":\"legal/show\",\"props\":{\"errors\":{},\"page\":{\"title\":\"Terms of Service\",\"subtitle\":\"Sub\",\"body\":\"## 1. Hi\"}}}";
            return Task.FromResult(new HttpResponseMessage(HttpStatusCode.OK) { Content = new StringContent(json, Encoding.UTF8, "application/json") });
        }
    }

    [Fact]
    public async Task LearnsTheInertiaVersionFromThe409()
    {
        var server = new InertiaServer();
        using var http = new HttpClient(server);
        var json = await Inertia.FetchAsync(http, "https://example.test/terms", "legal/show", "page", CancellationToken.None);
        Assert.NotNull(json);
        var text = LegalDocs.FromInertiaJson(json!, Doc);
        Assert.Equal("Terms of Service", text?.Title);
        Assert.Equal("## 1. Hi", text?.Body);
        Assert.True(server.Seen.Count is 1 or 2);
        var last = server.Seen[^1];
        Assert.Equal("true", last.Headers.GetValues("X-Inertia").Single());
        Assert.Equal("page", last.Headers.GetValues("X-Inertia-Partial-Data").Single());
        Assert.Equal("abc123", last.Headers.GetValues("X-Inertia-Version").Single());
    }

    [Fact]
    public async Task NonInertiaSiteGivesNull()
    {
        using var http = new HttpClient(new HtmlOnly());
        Assert.Null(await Inertia.FetchAsync(http, "https://example.test/x", "legal/show", "page", CancellationToken.None));
    }

    private sealed class HtmlOnly : HttpMessageHandler
    {
        protected override Task<HttpResponseMessage> SendAsync(HttpRequestMessage request, CancellationToken ct) =>
            Task.FromResult(new HttpResponseMessage(HttpStatusCode.OK) { Content = new StringContent("<html></html>", Encoding.UTF8, "text/html") });
    }

    [Fact]
    public void StripsHtmlToText()
    {
        var text = LegalDocs.StripHtml("<head><title>x</title></head><h1>Title</h1><p>One &amp; two</p><script>evil()</script><p>Three</p>");
        Assert.Equal("Title\nOne & two\nThree", text);
    }
}

public class MarkdownTextTests
{
    private static List<string> Plain(string md, int width = 60) => MarkdownText.Render(md, width).Select(Markup.Remove).ToList();

    [Fact]
    public void EveryLineIsValidMarkupAndFits()
    {
        const string md = "# Title [x]\n\nSome **bold** and *italic* and `code` with [a link](https://example.test/a) and a very-long-unbreakable-word-that-goes-on-and-on-and-on-forever.\n\n- one\n- two\n\n1. first\n\n> quoted\n\n| A | B |\n|---|---|\n| 1 | 2 |\nafter\n\n---";
        foreach (var line in MarkdownText.Render(md, 40))
        {
            var plain = Markup.Remove(line); // throws on broken markup
            Assert.True(plain.Length <= 40, $"too wide: '{plain}'");
        }
    }

    [Fact]
    public void PunctuationStaysOnTheLinkWord()
    {
        var lines = Plain("See the [Merchant Agreement](/legal/merchant), **merchant of record**. Done");
        Assert.Contains("See the Merchant Agreement, merchant of record. Done", lines);
    }

    [Fact]
    public void AbsoluteLinksShowTheirTarget()
    {
        var lines = Plain("Mail [us](https://example.test/contact) today");
        Assert.Contains("Mail us (https://example.test/contact) today", lines);
    }

    [Fact]
    public void HeadingsListsAndTables()
    {
        var lines = Plain("## 2. Operator\n\n- item\n\n| Detail | Value |\n| --- | --- |\n| Name | Feather |\nNext paragraph");
        Assert.Contains("▍ 2. Operator", lines);
        Assert.Contains("  • item", lines);
        Assert.Contains("  Detail · Value", lines);
        Assert.Contains("  Name · Feather", lines);
        var after = lines.IndexOf("  Name · Feather");
        Assert.Equal("", lines[after + 1]);
        Assert.Equal("Next paragraph", lines[after + 2]);
    }

    [Fact]
    public void WrapsOnWords()
    {
        var lines = Plain("alpha beta gamma delta epsilon zeta", 20);
        Assert.Equal(new[] { "alpha beta gamma", "delta epsilon zeta" }, lines);
    }

    [Fact]
    public void PlainTextKeepsLayoutAndEscapes()
    {
        var lines = MarkdownText.Render("  indented [not markup]\n\nnext", 80, markdown: false);
        Assert.Equal("  indented [not markup]", Markup.Remove(lines[0]));
        Assert.Equal("", lines[1]);
        Assert.Equal("next", lines[2]);
    }
}
