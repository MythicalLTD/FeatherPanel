using System.Text;
using System.Text.RegularExpressions;
using Spectre.Console;

namespace FeatherCli.Installer.Ui;

/// <summary>
/// Turns Markdown (or plain text) into Spectre markup lines wrapped to a width: headings, bold and italic, inline
/// code, links, lists, quotes and rules. Wrapping happens on words before styling, so a style never breaks a line.
/// </summary>
public static class MarkdownText
{
    /// <summary>A word with its style; Glued words follow the previous one without a space ("link,").</summary>
    private readonly record struct Word(string Text, string? Style, bool Glued = false);

    public static List<string> Render(string text, int width, bool markdown = true)
    {
        width = Math.Max(20, width);
        var lines = new List<string>();
        if (!markdown)
        {
            foreach (var raw in text.Replace("\r", "").Split('\n'))
                foreach (var piece in HardWrap(raw.TrimEnd(), width))
                    lines.Add(Markup.Escape(piece));
            return lines;
        }

        var accent = Theme.Hex(Theme.Accent);
        var paragraph = new List<string>();
        void Flush()
        {
            if (paragraph.Count == 0) return;
            lines.AddRange(Wrap(Inline(string.Join(' ', paragraph)), width, "", ""));
            lines.Add("");
            paragraph.Clear();
        }

        var tableRow = 0;
        foreach (var raw in text.Replace("\r", "").Split('\n'))
        {
            var line = raw.TrimEnd();
            Match m;
            if (tableRow > 0 && !line.TrimStart().StartsWith('|'))
            {
                lines.Add("");
                tableRow = 0;
            }
            if (line.Trim().Length == 0)
            {
                Flush();
                continue;
            }
            if ((m = Regex.Match(line, @"^(#{1,6})\s+(.*)$")).Success)
            {
                Flush();
                var level = m.Groups[1].Length;
                var title = Markup.Escape(Regex.Replace(m.Groups[2].Value, @"\*\*|__|`", ""));
                if (lines.Count > 0 && lines[^1] != "") lines.Add("");
                lines.Add(level <= 2 ? $"[bold {accent}]▍ {title}[/]" : $"[bold]{title}[/]");
                if (level == 1) lines.Add($"[{Theme.Hex(Theme.Dim(Theme.Accent, 0.4))}]{new string('─', Math.Min(width, Markup.Remove(title).Length + 2))}[/]");
                lines.Add("");
                continue;
            }
            if (Regex.IsMatch(line, @"^\s*([-*_])\s*(\1\s*){2,}$"))
            {
                Flush();
                lines.Add($"[grey35]{new string('─', width)}[/]");
                lines.Add("");
                continue;
            }
            if ((m = Regex.Match(line, @"^(\s*)([-*+])\s+(.*)$")).Success)
            {
                Flush();
                var indent = new string(' ', Math.Min(8, m.Groups[1].Value.Length));
                lines.AddRange(Wrap(Inline(m.Groups[3].Value), width, indent + $"  [{accent}]•[/] ", indent + "    "));
                continue;
            }
            if ((m = Regex.Match(line, @"^(\s*)(\d+)[.)]\s+(.*)$")).Success)
            {
                Flush();
                var indent = new string(' ', Math.Min(8, m.Groups[1].Value.Length));
                var number = $"{m.Groups[2].Value}.";
                lines.AddRange(Wrap(Inline(m.Groups[3].Value), width, indent + $"  [{accent}]{number}[/] ", indent + new string(' ', number.Length + 3)));
                continue;
            }
            if ((m = Regex.Match(line, @"^>\s?(.*)$")).Success)
            {
                Flush();
                lines.AddRange(Wrap(Inline(m.Groups[1].Value), width, "[grey]│[/] ", "[grey]│[/] ", "grey"));
                continue;
            }
            if (line.TrimStart().StartsWith('|'))
            {
                Flush();
                if (Regex.IsMatch(line, @"^\s*\|[\s:\-|]+\|\s*$")) continue; // table divider
                var cells = line.Trim().Trim('|').Split('|').Select(c => c.Trim());
                lines.AddRange(Wrap(Inline(string.Join("  ·  ", cells)), width, "  ", "  ", tableRow++ == 0 ? $"bold {accent}" : null));
                continue;
            }
            paragraph.Add(line.Trim());
        }
        Flush();
        while (lines.Count > 0 && lines[^1] == "") lines.RemoveAt(lines.Count - 1);
        return lines;
    }

    /// <summary>Splits inline Markdown into words that each remember their style.</summary>
    private static List<Word> Inline(string text)
    {
        var words = new List<Word>();
        var pattern = new Regex(@"\*\*(.+?)\*\*|__(.+?)__|`([^`]+)`|\[([^\]]+)\]\(([^)\s]+)\)|<(https?://[^>]+)>|(?<![\w*])\*(?!\s)(.+?)(?<!\s)\*(?!\w)|(?<!\w)_(?!\s)(.+?)(?<!\s)_(?!\w)");
        var pos = 0;
        var spaced = true;
        void Add(string s, string? style)
        {
            var parts = s.Split(' ', StringSplitOptions.RemoveEmptyEntries);
            for (var i = 0; i < parts.Length; i++)
                words.Add(new Word(parts[i], style, i == 0 && !spaced && !s.StartsWith(' ') && words.Count > 0));
            if (s.Length > 0) spaced = s.EndsWith(' ');
        }
        foreach (Match m in pattern.Matches(text))
        {
            Add(text[pos..m.Index], null);
            if (m.Groups[1].Success) Add(m.Groups[1].Value, "bold");
            else if (m.Groups[2].Success) Add(m.Groups[2].Value, "bold");
            else if (m.Groups[3].Success) Add(m.Groups[3].Value, $"{Theme.Hex(Theme.Accent)} on grey15");
            else if (m.Groups[4].Success)
            {
                Add(m.Groups[4].Value, "underline");
                if (m.Groups[5].Value != m.Groups[4].Value && m.Groups[5].Value.StartsWith("http")) Add($" ({m.Groups[5].Value})", "grey");
            }
            else if (m.Groups[6].Success) Add(m.Groups[6].Value, "underline");
            else if (m.Groups[7].Success) Add(m.Groups[7].Value, "italic");
            else if (m.Groups[8].Success) Add(m.Groups[8].Value, "italic");
            pos = m.Index + m.Length;
        }
        Add(text[pos..], null);
        return words;
    }

    private static IEnumerable<string> Wrap(List<Word> words, int width, string first, string rest, string? baseStyle = null)
    {
        var lines = new List<string>();
        var prefix = first;
        var line = new StringBuilder(prefix);
        var used = Markup.Remove(prefix).Length;
        var start = used;
        var clusters = new List<List<Word>>();
        foreach (var w in words)
        {
            if (w.Glued && clusters.Count > 0) clusters[^1].Add(w);
            else clusters.Add(new List<Word> { w });
        }
        foreach (var cluster in clusters)
        {
            var length = cluster.Sum(w => w.Text.Length);
            if (cluster.Count > 1 && length <= width - start)
            {
                if (used > start && used + 1 + length > width)
                {
                    lines.Add(line.ToString());
                    prefix = rest;
                    line = new StringBuilder(prefix);
                    used = start = Markup.Remove(prefix).Length;
                }
                if (used > start)
                {
                    line.Append(' ');
                    used++;
                }
                foreach (var g in cluster)
                {
                    var gs = g.Style ?? baseStyle;
                    line.Append(gs == null ? Markup.Escape(g.Text) : $"[{gs}]{Markup.Escape(g.Text)}[/]");
                }
                used += length;
                continue;
            }
            foreach (var w in cluster)
            {
            var pieces = w.Text.Length > width - start ? HardWrap(w.Text, Math.Max(8, width - start)).ToList() : new List<string> { w.Text };
            foreach (var piece in pieces)
            {
                if (used > start && used + 1 + piece.Length > width)
                {
                    lines.Add(line.ToString());
                    prefix = rest;
                    line = new StringBuilder(prefix);
                    used = start = Markup.Remove(prefix).Length;
                }
                if (used > start && !w.Glued)
                {
                    line.Append(' ');
                    used++;
                }
                var style = w.Style ?? baseStyle;
                line.Append(style == null ? Markup.Escape(piece) : $"[{style}]{Markup.Escape(piece)}[/]");
                used += piece.Length;
            }
            }
        }
        if (used > start || lines.Count == 0) lines.Add(line.ToString());
        return lines;
    }

    private static IEnumerable<string> HardWrap(string text, int width)
    {
        if (text.Length == 0)
        {
            yield return "";
            yield break;
        }
        for (var i = 0; i < text.Length; i += width) yield return text.Substring(i, Math.Min(width, text.Length - i));
    }
}
