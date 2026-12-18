using FeatherCli.Core.Update;
using Spectre.Console;
using Spectre.Console.Rendering;

namespace FeatherCli.Installer.Ui;

public static class Banner
{
    private static readonly string[] Feather =
    {
        "⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⢀⡀⠀⠀⣀⣀⡀",
        "⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⢀⣠⣤⣶⣿⣽⣶⣾⣿⣿⣿⣿⠀",
        "⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⢀⣠⠂⣰⣿⣿⡿⠟⠋⣿⣿⣿⣿⣿⣿⠏⠀",
        "⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⢠⣶⣿⣣⣾⡿⠛⢉⣤⣶⣿⣿⣿⣿⣿⡿⠃⠀⠀",
        "⠀⠀⠀⠀⠀⠀⠀⠀⠀⣠⡄⣿⣿⣿⠟⢁⣤⣾⣿⣿⣿⣿⣿⣭⠥⠀⠀⠀⠀⠀",
        "⠀⠀⠀⠀⠀⠀⠀⣠⣾⣿⣷⡿⠋⣀⣴⣿⣿⣿⣿⣿⣷⠌⠉⠁⠀⠀⠀⠀⠀⠀",
        "⠀⠀⠀⠀⠀⢀⣼⣿⣿⣿⠟⢀⣼⣿⣿⣿⣿⣿⡿⠋⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀",
        "⠀⠀⠀⠀⢀⣾⣿⣿⡿⠃⣰⣿⣿⣿⣿⣿⡿⠋⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀",
        "⠀⠀⠰⣄⣾⣿⣿⡿⠁⣼⣿⣿⣿⣿⣿⡟⠁⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀",
        "⠀⠀⣀⢻⣿⣿⡟⢀⣾⣿⢻⣿⠻⡿⠋⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀",
        "⠀⠀⠙⢿⣿⡿⠀⣾⣿⣿⠈⠟⠃⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀",
        "⠀⠀⠀⠀⣿⠃⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀",
        "⠀⠀⠀⢰⡏⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀",
        "⠀⠀⠀⣼⠁⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀",
    };

    private const string Title = "FeatherPanel Installer";

    /// <summary>
    /// Draws the feather "growing" from the quill tip upwards while the gradient sweeps across it,
    /// then types out the title. Falls back to a static banner when the terminal can't animate.
    /// </summary>
    public static async Task ShowAsync(bool animate)
    {
        if (!animate || !Theme.Interactive)
        {
            AnsiConsole.Write(Frame(Feather.Length, 0.15, Title.Length));
            return;
        }

        const int frames = 34;
        await AnsiConsole.Live(Frame(0, 0, 0))
            .AutoClear(false)
            .Overflow(VerticalOverflow.Visible)
            .StartAsync(async ctx =>
            {
                for (var f = 0; f <= frames; f++)
                {
                    var progress = (double)f / frames;
                    var rows = (int)Math.Ceiling(Ease(Math.Min(progress * 1.6, 1)) * Feather.Length);
                    var chars = (int)(Math.Clamp((progress - 0.45) / 0.45, 0, 1) * Title.Length);
                    ctx.UpdateTarget(Frame(rows, progress * 0.9, chars));
                    await Task.Delay(35);
                }
            });
    }

    private static double Ease(double t) => 1 - Math.Pow(1 - t, 3);

    private static IRenderable Frame(int visibleRows, double phase, int titleChars)
    {
        var lines = new List<IRenderable>();
        var hidden = Feather.Length - visibleRows;
        for (var i = 0; i < Feather.Length; i++)
        {
            if (i < hidden)
            {
                lines.Add(new Text(" "));
                continue;
            }
            var line = Feather[i];
            var markup = new System.Text.StringBuilder("  ");
            for (var x = 0; x < line.Length; x++)
            {
                var c = Theme.At(phase + (x + i * 1.5) / 70.0);
                markup.Append($"[{Theme.Hex(c)}]{Markup.Escape(line[x].ToString())}[/]");
            }
            lines.Add(new Markup(markup.ToString()));
        }

        var shown = Title[..Math.Min(titleChars, Title.Length)];
        var cursor = titleChars < Title.Length && titleChars > 0 ? "[grey]▌[/]" : "";
        lines.Add(new Text(""));
        lines.Add(new Markup("  " + Theme.GradientText(shown, phase, bold: true) + cursor));
        lines.Add(new Markup(
            $"  [grey]v{Markup.Escape(UpdateService.CurrentVersion)} · experimental C# installer · " +
            "[link=https://docs.mythical.systems]docs.mythical.systems[/] · " +
            "[link=https://discord.mythical.systems]discord.mythical.systems[/][/]"));
        lines.Add(new Text(""));
        return new Rows(lines);
    }

    public static void Section(string title)
    {
        AnsiConsole.WriteLine();
        var width = Math.Max(20, AnsiConsole.Profile.Width);
        AnsiConsole.MarkupLine($" {Theme.GradientText("◆ " + title, 0.1, bold: true)}");
        AnsiConsole.MarkupLine(Theme.GradientLine(width, 0.1, '─'));
    }
}
