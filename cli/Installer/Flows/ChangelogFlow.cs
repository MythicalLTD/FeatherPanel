using FeatherCli.Installer.Core;
using FeatherCli.Installer.Services;
using FeatherCli.Installer.Ui;
using Spectre.Console;

namespace FeatherCli.Installer.Flows;

/// <summary>"What's new": the changelog between the installed panel and the newest release, in the terminal reader.</summary>
public static class ChangelogFlow
{
    /// <summary>
    /// Before a stable update: a card with what the update brings and the choice to read it first. Never blocks an
    /// update when the changelog can't be loaded. Throws <see cref="PromptCancelledException"/> when the person cancels.
    /// </summary>
    public static async Task ReviewBeforeUpdateAsync(InstallerConfig config, bool interactive)
    {
        var (installed, releases) = await LoadAsync(config, interactive);
        if (releases.Count == 0)
        {
            if (interactive) AnsiConsole.MarkupLine($"[grey]Could not load the changelog; it is at {Markup.Escape(ChangelogService.PageUrl)}[/]");
            return;
        }
        var newer = ChangelogService.Newer(releases, installed);
        if (ChangelogService.IsLatest(releases, installed))
        {
            var line = $"Already on {ChangelogService.Display(installed!)}, the newest release. The update still refreshes the images and docker-compose.yml.";
            InstallLog.Info(line);
            if (interactive) AnsiConsole.MarkupLine($"[{Theme.Hex(Theme.Good)}]✓[/] [grey]{Markup.Escape(line)}[/]");
            return;
        }
        InstallLog.Info($"Update {installed ?? "(unknown version)"} → {releases[0].Version}: {ChangelogService.Summary(newer)}");
        if (!interactive) return;

        AnsiConsole.Write(Card(installed, releases[0], newer));
        while (true)
        {
            var pick = Ask.Select("Update now?", new List<Choice<int>>
            {
                new(0, $"Update to {releases[0].Version}", null),
                new(1, "Read what's new first", $"({ChangelogService.Summary(newer)})"),
                new(2, "Not now", null),
            });
            if (pick == 0) return;
            if (pick == 2) throw new PromptCancelledException();
            Pager.Show(ChangelogService.Document(newer, installed));
        }
    }

    /// <summary>Panel → What's new: everything since the installed version, or the latest releases when up to date.</summary>
    public static async Task ShowAsync(InstallerConfig config)
    {
        var (installed, releases) = await LoadAsync(config, interactive: true);
        if (releases.Count == 0)
        {
            AnsiConsole.MarkupLine($"[yellow]Could not load the changelog.[/] [grey]It is at {Markup.Escape(ChangelogService.PageUrl)}[/]");
            Ask.Pause();
            return;
        }
        var newer = ChangelogService.Newer(releases, installed);
        var doc = newer.Count > 0 && !ChangelogService.IsLatest(releases, installed)
            ? ChangelogService.Document(newer, installed, installed == null ? "Latest releases" : "What's new")
            : ChangelogService.Document(releases.Take(10).ToList(), installed, "Recent releases") with
            {
                Subtitle = installed == null ? "last 10" : $"{ChangelogService.Display(installed)} is the newest · last 10",
            };
        Pager.Show(doc);
    }

    public static Panel Card(string? installed, PanelRelease latest, IReadOnlyList<PanelRelease> newer)
    {
        var accent = Theme.Hex(Theme.Accent);
        var lines = new List<string>
        {
            installed == null
                ? $"[grey]installed version unknown (the panel did not answer)[/] → [bold {accent}]{Markup.Escape(latest.Version)}[/]"
                : $"[bold]{Markup.Escape(ChangelogService.Display(installed))}[/] [grey]→[/] [bold {accent}]{Markup.Escape(latest.Version)}[/]",
            $"[grey]{Markup.Escape(ChangelogService.Summary(newer))}[/]",
            "",
        };
        var versionWidth = newer.Take(6).Select(r => r.Version.Length).DefaultIfEmpty(6).Max();
        foreach (var r in newer.Take(6))
        {
            var date = (r.Published is { } at ? at.ToString("d MMM", System.Globalization.CultureInfo.InvariantCulture) : "").PadRight(6);
            var what = new List<string>();
            if (r.Added.Count > 0) what.Add($"{r.Added.Count} added");
            if (r.Improved.Count > 0) what.Add($"{r.Improved.Count} improved");
            if (r.Fixed.Count > 0) what.Add($"{r.Fixed.Count} fixed");
            var security = r.Security ? $" [{Theme.Hex(Theme.Bad)}]security[/]" : "";
            lines.Add($"  [{accent}]•[/] [bold]{Markup.Escape(r.Version.PadRight(versionWidth))}[/] [grey]{date}  {Markup.Escape(string.Join(" · ", what))}[/]{security}");
        }
        if (newer.Count > 6) lines.Add($"  [grey]… and {newer.Count - 6} older[/]");
        return new Panel(new Markup(string.Join('\n', lines)))
            .Header($" {Theme.GradientText("✦ What's new", 0, bold: true)} ")
            .Border(BoxBorder.Rounded).BorderStyle(new Style(Theme.Accent)).Padding(1, 0);
    }

    private static async Task<(string? Installed, IReadOnlyList<PanelRelease> Releases)> LoadAsync(InstallerConfig config, bool interactive)
    {
        string? installed = null;
        IReadOnlyList<PanelRelease> releases = Array.Empty<PanelRelease>();
        async Task Load()
        {
            var version = ChangelogService.InstalledAsync(config.PanelPort);
            releases = await ChangelogService.ReleasesAsync();
            installed = await version;
        }
        if (interactive && Theme.Interactive)
            await AnsiConsole.Status().Spinner(Spinner.Known.Dots12).SpinnerStyle(new Style(Theme.Accent)).StartAsync("Checking what's new…", _ => Load());
        else await Load();
        return (installed, releases);
    }
}
