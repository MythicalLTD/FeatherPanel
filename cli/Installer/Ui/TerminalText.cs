using System.Text;
using System.Text.RegularExpressions;

namespace FeatherCli.Installer.Ui;

/// <summary>
/// Makes text from commands and log files safe to draw inside a layout. Tabs, carriage returns, colour codes and
/// other control characters move the terminal's cursor on their own, so the frame around them breaks (borders end
/// up in the middle of the screen). What is left takes exactly one cell per character.
/// </summary>
public static partial class TerminalText
{
    [GeneratedRegex(@"\x1b(\[[0-?]*[ -/]*[@-~]|\][^\x07\x1b]*(\x07|\x1b\\)|[@-Z\\-_])")]
    private static partial Regex Escapes();

    public static string Plain(string text)
    {
        if (string.IsNullOrEmpty(text)) return "";
        text = Escapes().Replace(text, "");
        // A progress line redrawn with \r: only what was on screen last counts.
        var cr = text.TrimEnd('\r').LastIndexOf('\r');
        if (cr >= 0) text = text[(cr + 1)..];
        var sb = new StringBuilder(text.Length);
        foreach (var c in text)
        {
            if (c == '\t') sb.Append(' ', 4 - sb.Length % 4);
            else if (!char.IsControl(c)) sb.Append(c);
        }
        return sb.ToString().TrimEnd();
    }
}
