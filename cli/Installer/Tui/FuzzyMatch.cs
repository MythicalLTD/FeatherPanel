namespace FeatherCli.Installer.Tui;

/// <summary>The command palette's matcher.</summary>
public static class FuzzyMatch
{
    /// <summary>
    /// Subsequence match: every query character must appear in order. Runs of adjacent characters, word starts and
    /// plain substrings score higher. Returns the matched positions for highlighting.
    /// </summary>
    public static (int Score, List<int> Hits)? Score(string text, string query)
    {
        var t = text.ToLowerInvariant();
        var q = query.ToLowerInvariant().Replace(" ", "");
        if (q.Length == 0) return (0, new List<int>());
        var hits = new List<int>();
        int from = 0, score = 0, last = -2;
        foreach (var c in q)
        {
            var found = t.IndexOf(c, from);
            if (found < 0) return null;
            score += 10;
            if (found == last + 1) score += 15;
            if (found == 0 || !char.IsLetterOrDigit(t[found - 1])) score += 20;
            score -= Math.Min(found - from, 10);
            hits.Add(found);
            last = found;
            from = found + 1;
        }
        var plain = query.ToLowerInvariant().Trim();
        if (t.Contains(plain)) score += 40;
        if (t.StartsWith(plain)) score += 30;
        return (score - t.Length / 8, hits);
    }
}
