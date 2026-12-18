using FeatherCli.Installer.Tui;

namespace FeatherCli.Tests;

public class FuzzyMatchTests
{
    [Fact]
    public void Matches_characters_in_order_and_reports_positions()
    {
        var m = FuzzyMatch.Score("Check a domain", "chkdom");
        Assert.NotNull(m);
        Assert.Equal(new[] { 0, 1, 4, 8, 9, 10 }, m.Value.Hits);
    }

    [Theory]
    [InlineData("Back up panel", "xyz")]
    [InlineData("Back up panel", "lenap")] // right letters, wrong order
    [InlineData("Renew", "renewal")]
    public void Returns_null_when_a_character_is_missing(string text, string query) =>
        Assert.Null(FuzzyMatch.Score(text, query));

    [Fact]
    public void Ignores_case_and_spaces_in_the_query()
    {
        Assert.NotNull(FuzzyMatch.Score("Let's Encrypt (HTTP)", "LETS ENC"));
        Assert.NotNull(FuzzyMatch.Score("let's encrypt", "LetsEnc"));
    }

    [Fact]
    public void Empty_query_matches_everything_with_no_highlights()
    {
        var m = FuzzyMatch.Score("Anything", "   ");
        Assert.NotNull(m);
        Assert.Empty(m.Value.Hits);
    }

    [Fact]
    public void Prefix_beats_substring_beats_scattered()
    {
        var prefix = FuzzyMatch.Score("Backups", "back")!.Value.Score;
        var substring = FuzzyMatch.Score("Scheduled backups", "back")!.Value.Score;
        var scattered = FuzzyMatch.Score("Blue tracking", "back")!.Value.Score;
        Assert.True(prefix > substring, $"prefix {prefix} <= substring {substring}");
        Assert.True(substring > scattered, $"substring {substring} <= scattered {scattered}");
    }

    [Fact]
    public void Shorter_labels_win_ties()
    {
        var shortOne = FuzzyMatch.Score("Restart", "restart")!.Value.Score;
        var longOne = FuzzyMatch.Score("Restart all the panel containers now", "restart")!.Value.Score;
        Assert.True(shortOne > longOne);
    }
}
