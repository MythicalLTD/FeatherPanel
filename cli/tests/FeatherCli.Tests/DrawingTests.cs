using FeatherCli.Installer.Tui;
using FeatherCli.Installer.Ui;
using Spectre.Console;

namespace FeatherCli.Tests;

public class DrawingTests
{
    [Theory]
    [InlineData(1)]
    [InlineData(8)]
    [InlineData(40)]
    public void Chart_rows_are_exactly_the_requested_width(int width)
    {
        var values = Enumerable.Range(0, 100).Select(i => (double)(i % 17)).ToList();
        foreach (var row in Draw.Chart(values, width, 3, 16))
            Assert.Equal(width, Markup.Remove(row).Length);
    }

    [Fact]
    public void Chart_pads_short_history_on_the_left()
    {
        var row = Markup.Remove(Draw.Spark(new double[] { 100 }, 5, 100));
        Assert.Equal("▁▁▁▁█", row);
    }

    [Fact]
    public void Chart_splits_tall_bars_across_rows()
    {
        var rows = Draw.Chart(new double[] { 100, 50 }, 2, 2, 100).Select(Markup.Remove).ToArray();
        Assert.Equal("█ ", rows[0]); // full bar reaches the top row, half bar does not
        Assert.Equal("██", rows[1]);
    }


    private sealed class GrowingList : IReadOnlyList<double>
    {
        private int _reportedCount;
        public GrowingList(int firstReportedCount) => _reportedCount = firstReportedCount;
        public double this[int index] => 50;
        public int Count
        {
            get { var c = _reportedCount; _reportedCount = 40; return c; }
        }
        public IEnumerator<double> GetEnumerator()
        {
            for (var i = 0; i < 40; i++) yield return 50;
        }
        System.Collections.IEnumerator System.Collections.IEnumerable.GetEnumerator() => GetEnumerator();
    }

    [Fact]
    public void Chart_survives_a_history_that_grows_while_drawing()
    {
        // Regression: Count meldete 2, die Enumerierung lieferte 40 Werte - pad wurde -3 und
        // new string('▁', pad) warf ArgumentOutOfRangeException (count '-1').
        var rows = Draw.Chart(new GrowingList(2), 5, 3, 100);
        Assert.Equal(3, rows.Length);
        foreach (var row in rows)
            Assert.Equal(5, Markup.Remove(row).Length);
    }

    [Fact]
    public void Gauge_and_markup_helpers_produce_valid_markup()
    {
        // Spectre throws on malformed markup; rendering proves the tags are balanced.
        foreach (var s in new[] { Draw.Gauge(0.5, 10, "50%"), Draw.Cap("F2"), Draw.Pill("✓ done", Theme.Good), Theme.GradientLine(30, 0.3), Theme.GradientText("FeatherPanel") })
            Assert.NotEmpty(Markup.Remove(s));
    }

    [Fact]
    public void History_keeps_the_newest_samples()
    {
        var h = new History(3);
        foreach (var v in new[] { 1.0, 2, 3, 4, double.NaN }) h.Add(v);
        Assert.Equal(new[] { 3.0, 4, 0 }, h.Values);
        Assert.Equal(4, h.Max);
        Assert.Equal(0, h.Last);
    }

    [Fact]
    public void Clip_cuts_with_an_ellipsis()
    {
        Assert.Equal("short", Draw.Clip("short", 10));
        Assert.Equal("longe…", Draw.Clip("longer text", 6));
    }
}

[Collection("Theme")]
public class ThemeTests
{
    [Fact]
    public void Apply_switches_by_name_and_ignores_unknown_names()
    {
        var before = Theme.Current;
        try
        {
            Assert.True(Theme.Apply("SUNSET"));
            Assert.Equal("sunset", Theme.Current.Name);
            Assert.False(Theme.Apply("no-such-theme"));
            Assert.Equal("sunset", Theme.Current.Name);
            Assert.False(Theme.Apply(null));
        }
        finally
        {
            Theme.Apply(before.Name);
        }
    }

    [Fact]
    public void Next_cycles_through_every_palette()
    {
        var before = Theme.Current;
        try
        {
            Theme.Apply(Theme.Palettes[0].Name);
            var seen = new HashSet<string>();
            for (var i = 0; i < Theme.Palettes.Length; i++)
            {
                seen.Add(Theme.Current.Name);
                Theme.Apply(Theme.Next().Name);
            }
            Assert.Equal(Theme.Palettes.Length, seen.Count);
            Assert.Equal(Theme.Palettes[0].Name, Theme.Current.Name);
        }
        finally
        {
            Theme.Apply(before.Name);
        }
    }
}

public class InkTests
{
    [Theory]
    [InlineData(239, 68, 68, "#ffffff")]   // danger red
    [InlineData(139, 92, 246, "#ffffff")]  // purple accent
    [InlineData(59, 130, 246, "#ffffff")]  // blue accent
    [InlineData(34, 197, 94, "#000000")]   // green
    [InlineData(234, 179, 8, "#000000")]   // yellow
    [InlineData(103, 232, 249, "#000000")] // cyan
    public void PicksReadableText(byte r, byte g, byte b, string ink) =>
        Assert.Equal(ink, FeatherCli.Installer.Ui.Theme.Ink(new Spectre.Console.Color(r, g, b)));

    [Fact]
    public void EveryPaletteAccentGetsHexInk()
    {
        foreach (var p in FeatherCli.Installer.Ui.Theme.Palettes)
            Assert.StartsWith("#", FeatherCli.Installer.Ui.Theme.Ink(p.Accent));
    }
}
