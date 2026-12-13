using FeatherCli.Installer.Core;

namespace FeatherCli.Tests;

public class AnswersFileTests
{
    [Fact]
    public void Json_with_aliases_booleans_and_access_names()
    {
        using var dir = new TempDir();
        var path = dir.File("answers.json", """
            { "access": "nginx", "domain": "panel.example.com", "ssl": true, "accept_terms": false,
              "FP_EMAIL": "admin@example.com", "nested": { "ignored": 1 }, "nothing": null }
            """);
        var a = AnswersFile.Parse(path);
        Assert.Equal("2", a["FP_ACCESS_METHOD"]);
        Assert.Equal("panel.example.com", a["FP_DOMAIN"]);
        Assert.Equal("yes", a["FP_SSL"]);
        Assert.Equal("no", a["FP_ACCEPT_TERMS"]);
        Assert.Equal("admin@example.com", a["FP_EMAIL"]);
        Assert.Equal(5, a.Count); // nested objects and nulls are dropped
    }

    [Theory]
    [InlineData("cloudflare", "1")]
    [InlineData("tunnel", "1")]
    [InlineData("apache2", "3")]
    [InlineData("direct", "4")]
    [InlineData("ip", "4")]
    [InlineData("2", "2")]
    public void Access_names_map_to_menu_numbers(string value, string expected)
    {
        using var dir = new TempDir();
        var a = AnswersFile.Parse(dir.File("answers.env", $"access={value}\n"));
        Assert.Equal(expected, a["FP_ACCESS_METHOD"]);
    }

    [Fact]
    public void Key_value_lines_with_comments_and_quotes()
    {
        using var dir = new TempDir();
        var path = dir.File("answers.env", "# install answers\n\nproxy_channel=nightly\nFP_DOMAIN=\"panel.example.com\"\nnest_public_host='db.example.com'\nFEATHERCLI_NO_ANIMATION=1\n");
        var a = AnswersFile.Parse(path);
        Assert.Equal("nightly", a["FP_PROXY_CHANNEL"]);
        Assert.Equal("panel.example.com", a["FP_DOMAIN"]);
        Assert.Equal("db.example.com", a["FP_NEST_PUBLIC_HOST"]);
        Assert.Equal("1", a["FEATHERCLI_NO_ANIMATION"]);
    }

    [Fact]
    public void Unknown_key_is_an_error_with_a_hint()
    {
        using var dir = new TempDir();
        var ex = Assert.Throws<InstallerException>(() => AnswersFile.Parse(dir.File("answers.env", "colour=blue\n")));
        Assert.Contains("colour", ex.Message);
        Assert.NotNull(ex.Hint);
    }

    [Fact]
    public void Line_without_equals_is_an_error()
    {
        using var dir = new TempDir();
        Assert.Throws<InstallerException>(() => AnswersFile.Parse(dir.File("answers.env", "just words\n")));
    }

    [Fact]
    public void Broken_json_and_missing_file_are_errors()
    {
        using var dir = new TempDir();
        Assert.Throws<InstallerException>(() => AnswersFile.Parse(dir.File("answers.json", "{ \"access\": ")));
        Assert.Throws<InstallerException>(() => AnswersFile.Parse(dir.File("missing.json")));
    }
}
