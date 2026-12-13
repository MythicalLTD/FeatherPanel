using FeatherCli.Installer.Ui;

namespace FeatherCli.Tests;

public class TerminalTextTests
{
    [Theory]
    [InlineData("0\t0\tNULL\t11239424", "0   0   NULL    11239424")]
    [InlineData("\u001b[32mgreen\u001b[0m text", "green text")]
    [InlineData("Pulling  10%\rPulling  55%\rPulling 100%", "Pulling 100%")]
    [InlineData("line with CR\r", "line with CR")]
    [InlineData("bell\u0007 and \u0001control", "bell and control")]
    [InlineData("\u001b]0;window title\u0007after", "after")]
    [InlineData("", "")]
    public void MakesTextSafeToDraw(string raw, string expected) => Assert.Equal(expected, TerminalText.Plain(raw));

    [Fact]
    public void EveryCharacterIsPrintable() =>
        Assert.DoesNotContain(TerminalText.Plain("a\tb\u001b[1;31mc\u0008d\u007fe\u009bf"), c => char.IsControl(c));
}
