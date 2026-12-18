using FeatherCli.Installer.Core;

namespace FeatherCli.Tests;

public class InstallerConfigTests
{
    [Fact]
    public void Missing_file_gives_defaults()
    {
        using var dir = new TempDir();
        var config = InstallerConfig.Load(dir.File(".featherpanel.conf"));
        Assert.Equal("fallback", config.Get("NOPE", "fallback"));
        Assert.Equal(InstallerPaths.DefaultPanelPort, config.PanelPort);
        Assert.False(config.GetBool("AUTO_UPDATE"));
    }

    [Fact]
    public void Reads_quoted_values_and_skips_comments()
    {
        using var dir = new TempDir();
        var path = dir.File(".featherpanel.conf", "# comment\nAUTO_UPDATE=\"yes\"\nDEV_BRANCH='develop'\n\nbroken line\nPANEL_PORT=8080\n");
        var config = InstallerConfig.Load(path);
        Assert.True(config.GetBool("AUTO_UPDATE"));
        Assert.Equal("develop", config.Get("DEV_BRANCH"));
        Assert.Equal(8080, config.PanelPort);
    }

    [Theory]
    [InlineData("0")]
    [InlineData("70000")]
    [InlineData("abc")]
    public void Invalid_port_falls_back_to_default(string port)
    {
        using var dir = new TempDir();
        var config = InstallerConfig.Load(dir.File(".featherpanel.conf", $"PANEL_PORT={port}\n"));
        Assert.Equal(InstallerPaths.DefaultPanelPort, config.PanelPort);
    }

    [Fact]
    public void Legacy_frontend_port_is_migrated()
    {
        using var dir = new TempDir();
        var config = InstallerConfig.Load(dir.File(".featherpanel.conf", "FRONTEND_PORT=9000\n"));
        Assert.Equal(9000, config.PanelPort);
    }

    [Fact]
    public void Save_keeps_comments_and_order_and_appends_new_keys()
    {
        using var dir = new TempDir();
        var path = dir.File(".featherpanel.conf", "# keep me\nAUTO_UPDATE=no\nCUSTOM=1\n");
        var config = InstallerConfig.Load(path);
        config.Set("AUTO_UPDATE", "yes");
        config.Set("TUI_THEME", "sunset");
        config.Save();

        var lines = File.ReadAllLines(path);
        Assert.Equal("# keep me", lines[0]);
        Assert.StartsWith("AUTO_UPDATE=", lines[1]);
        Assert.Contains("yes", lines[1]);
        Assert.StartsWith("CUSTOM=", lines[2]);
        Assert.Contains(lines, l => l.StartsWith("TUI_THEME=") && l.Contains("sunset"));

        var again = InstallerConfig.Load(path);
        Assert.Equal("yes", again.Get("AUTO_UPDATE"));
        Assert.Equal("sunset", again.Get("TUI_THEME"));
        Assert.Equal("1", again.Get("CUSTOM"));
    }
}

public class EnvFileTests
{
    [Fact]
    public void Reads_export_prefix_and_quotes()
    {
        using var dir = new TempDir();
        var path = dir.File(".env", "export A=\"one\"\nB='two'\n# C=three\nD=\n");
        var values = EnvFile.Read(path);
        Assert.Equal("one", values["A"]);
        Assert.Equal("two", values["B"]);
        Assert.False(values.ContainsKey("C"));
        Assert.Null(EnvFile.Get("D", path));
    }

    [Fact]
    public void Set_updates_in_place_removes_nulls_and_keeps_other_keys()
    {
        using var dir = new TempDir();
        var path = dir.File(".env", "DOCKER_UPDATER_TOKEN=\"secret\"\nCF_HOSTNAME=\"old.example.com\"\nGONE=\"x\"\n");
        EnvFile.Set(new Dictionary<string, string?>
        {
            ["CF_HOSTNAME"] = "panel.example.com",
            ["GONE"] = null,
            ["NEW"] = "say \"hi\"",
        }, path);

        var lines = File.ReadAllLines(path);
        Assert.Equal("DOCKER_UPDATER_TOKEN=\"secret\"", lines[0]);
        Assert.Equal("CF_HOSTNAME=\"panel.example.com\"", lines[1]);
        Assert.DoesNotContain(lines, l => l.StartsWith("GONE="));
        Assert.Contains("NEW=\"say \\\"hi\\\"\"", lines);
    }
}
