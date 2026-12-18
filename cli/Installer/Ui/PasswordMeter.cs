namespace FeatherCli.Installer.Ui;

/// <summary>A rough password strength score (0–4) and the bar drawn under password fields.</summary>
public static class PasswordMeter
{
    private static readonly string[] Common =
    {
        "password", "123456", "12345678", "qwerty", "letmein", "admin", "welcome", "iloveyou", "monkey", "dragon",
        "featherpanel", "changeme", "passw0rd", "abc123", "111111", "football", "baseball", "master", "root",
    };

    public static int Score(string password)
    {
        if (password.Length == 0) return 0;
        var lower = password.ToLowerInvariant();
        if (Common.Any(c => lower.Contains(c)) && password.Length < 14) return 0;
        var classes = new[] { password.Any(char.IsLower), password.Any(char.IsUpper), password.Any(char.IsDigit), password.Any(c => !char.IsLetterOrDigit(c)) }
            .Count(x => x);
        var distinct = password.Distinct().Count();
        var score = password.Length switch { < 8 => 0, < 10 => 1, < 14 => 2, < 18 => 3, _ => 4 };
        score += classes >= 3 ? 1 : 0;
        if (distinct < 5) score = Math.Min(score, 1);
        return Math.Clamp(score, 0, 4);
    }

    public static string Label(int score) => score switch
    {
        0 => "too weak",
        1 => "weak",
        2 => "okay",
        3 => "strong",
        _ => "very strong",
    };

    public static string Markup(string password)
    {
        var score = Score(password);
        var color = score switch { <= 1 => Theme.Bad, 2 => Theme.Warn, _ => Theme.Good };
        var bar = string.Concat(Enumerable.Range(0, 4).Select(i => i < Math.Max(1, score)
            ? $"[{Theme.Hex(color)}]━━━━[/]"
            : "[grey23]━━━━[/]"));
        return $"{bar} [{Theme.Hex(color)}]{Label(score)}[/] [grey]· {password.Length} chars[/]";
    }
}
