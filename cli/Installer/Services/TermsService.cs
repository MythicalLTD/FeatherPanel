using FeatherCli.Installer.Core;
using FeatherCli.Installer.Ui;
using Spectre.Console;

namespace FeatherCli.Installer.Services;

/// <summary>
/// One-time agreement to the MythicalSystems terms, privacy policy and EULA and the FeatherPanel license,
/// asked before the installer changes anything. Recorded in .featherpanel.conf (TERMS_ACCEPTED_VERSION / _AT);
/// bump <see cref="Version"/> when the documents change so everyone is asked again.
/// Without a terminal, FP_ACCEPT_TERMS=yes (answers file: accept_terms) accepts.
/// </summary>
public static class TermsService
{
    public const int Version = 1;

    public sealed record Document(string Name, string Url, string Summary);

    public static readonly Document[] Documents =
    {
        new("Terms of Service", "https://www.mythicalsystems.org/terms", "rules for using MythicalSystems software and services"),
        new("Privacy Policy", "https://www.mythicalsystems.org/privacy", "what is collected (for example support log uploads) and how it is handled"),
        new("End User License Agreement", "https://www.mythicalsystems.org/eula", "your rights to install and run the software"),
        new("FeatherPanel License (AGPL-3.0)", "https://github.com/MythicalLTD/FeatherPanel/blob/main/LICENSE",
            "if you modify FeatherPanel and offer it to others over a network, you share your changes"),
    };

    public static bool Accepted(InstallerConfig config) =>
        int.TryParse(config.Get("TERMS_ACCEPTED_VERSION"), out var v) && v >= Version;

    /// <summary>True when the terms are (or just got) accepted; false means stop.</summary>
    public static bool Ensure(InstallerConfig config, bool unattended)
    {
        if (Accepted(config)) return true;

        if (InstallerOptions.Env("FP_ACCEPT_TERMS")?.ToLowerInvariant() is "1" or "y" or "yes" or "true")
        {
            Record(config, "FP_ACCEPT_TERMS");
            return true;
        }

        AnsiConsole.Write(Card());
        if (!Theme.Interactive || unattended)
        {
            AnsiConsole.MarkupLine("[red]The terms have not been accepted.[/] Read them, then set [bold]FP_ACCEPT_TERMS=yes[/] (answers file: [bold]accept_terms: yes[/]).");
            return false;
        }

        // No default on "I agree": a stray Enter declines.
        if (!Ask.Confirm("Do you accept these terms and the license?", false, "I agree", "Decline"))
        {
            AnsiConsole.MarkupLine("[yellow]Nothing was installed.[/] [grey]The installer needs the terms accepted to continue.[/]");
            return false;
        }
        Record(config, "interactive");
        return true;
    }

    public static Panel Card()
    {
        var grid = new Grid().AddColumn(new GridColumn().NoWrap().PadRight(2)).AddColumn();
        var n = 1;
        foreach (var d in Documents)
        {
            grid.AddRow($"[{Theme.Hex(Theme.Accent)}]{n++}[/]  [bold]{Markup.Escape(d.Name)}[/]",
                $"[link={d.Url}][underline]{Markup.Escape(d.Url)}[/][/]\n[grey]{Markup.Escape(d.Summary)}[/]");
        }
        return new Panel(new Rows(
                new Markup("Before installing, please read and accept:"),
                new Text(""),
                grid,
                new Text(""),
                new Markup("[grey]Links open in your browser (Ctrl/Cmd+click in most terminals). You are asked once per server.[/]")))
            .Header($" {Theme.GradientText("terms & license", 0, bold: true)} ")
            .Border(BoxBorder.Double)
            .BorderStyle(new Style(Theme.Accent))
            .Padding(2, 1);
    }

    private static void Record(InstallerConfig config, string how)
    {
        var at = DateTimeOffset.UtcNow.ToString("O");
        config.Set("TERMS_ACCEPTED_VERSION", Version.ToString());
        config.Set("TERMS_ACCEPTED_AT", at);
        config.Save();
        InstallLog.Info($"Terms v{Version} accepted ({how}) at {at}: {string.Join(", ", Documents.Select(d => d.Url))}");
        AnsiConsole.MarkupLine($"[{Theme.Hex(Theme.Good)}]✓[/] [grey]Terms accepted, thank you.[/]");
    }
}
