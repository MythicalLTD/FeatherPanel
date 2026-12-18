using FeatherCli.Installer.Core;
using FeatherCli.Installer.Ui;
using Spectre.Console;

namespace FeatherCli.Installer.Services;

/// <summary>
/// One-time agreement to the MythicalSystems terms, privacy policy and EULA and the FeatherPanel license,
/// asked before the installer changes anything. The documents can be read right here (fetched and shown in a
/// scrolling reader). Recorded in .featherpanel.conf (TERMS_ACCEPTED_VERSION / _AT) and in <see cref="StateFile"/>,
/// which an uninstall leaves alone, so the question comes once per machine.
/// Bump <see cref="Version"/> when the documents change so everyone is asked again.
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

    /// <summary>Outside the panel folder (~/.config/feathercli for root on Linux), so uninstalling keeps the answer.</summary>
    public static string StateFile => Path.Combine(
        Environment.GetFolderPath(Environment.SpecialFolder.ApplicationData, Environment.SpecialFolderOption.Create) is { Length: > 0 } dir
            ? dir : Path.GetTempPath(),
        "feathercli", "terms-accepted");

    public static bool Accepted(InstallerConfig config)
    {
        if (int.TryParse(config.Get("TERMS_ACCEPTED_VERSION"), out var v) && v >= Version) return true;
        if (StoredVersion() is not { } stored || stored < Version) return false;
        // Accepted on this machine before (the panel folder was removed since): copy it back into the config.
        config.Set("TERMS_ACCEPTED_VERSION", stored.ToString());
        config.Set("TERMS_ACCEPTED_AT", StoredValue("accepted_at") ?? DateTimeOffset.UtcNow.ToString("O"));
        try { config.Save(); } catch (Exception ex) when (ex is IOException or UnauthorizedAccessException) { /* read-only is fine */ }
        return true;
    }

    private static int? StoredVersion() => int.TryParse(StoredValue("version"), out var v) ? v : null;

    private static string? StoredValue(string key)
    {
        try
        {
            if (!File.Exists(StateFile)) return null;
            return File.ReadAllLines(StateFile).Select(l => l.Split('=', 2)).Where(p => p.Length == 2 && p[0].Trim() == key)
                .Select(p => p[1].Trim()).LastOrDefault();
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
        {
            return null;
        }
    }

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

        var read = new HashSet<int>();
        while (true)
        {
            // "Read" first so a stray Enter opens the documents instead of agreeing.
            var choices = new List<Choice<int>> { new(ReadAll, "Read them here", read.Count == Documents.Length ? "(all read ✓)" : "(scroll with ↑↓, ←→ switches document)") };
            // Agree/Decline before the per-document rows so typing "agree" lands on the answer, not on the EULA.
            choices.Add(new(Agree, "I agree to all four", "(remembered on this machine)"));
            choices.Add(new(Decline, "Decline", "(nothing gets installed)"));
            for (var i = 0; i < Documents.Length; i++)
                choices.Add(new(i, $"Read: {Documents[i].Name}", read.Contains(i) ? "✓ read" : null));
            var pick = Ask.Select("Do you accept these terms and the license?", choices,
                read.Count == Documents.Length ? Agree : Documents.Select((_, i) => i).FirstOrDefault(i => !read.Contains(i), ReadAll));
            if (pick == Agree) break;
            if (pick == Decline)
            {
                AnsiConsole.MarkupLine("[yellow]Nothing was installed.[/] [grey]The installer needs the terms accepted to continue.[/]");
                return false;
            }
            Read(pick == ReadAll ? 0 : pick, read);
        }
        Record(config, read.Count == Documents.Length ? "interactive, read all four" : $"interactive, read {read.Count}/{Documents.Length}");
        return true;
    }

    private const int ReadAll = -3, Agree = -2, Decline = -1;

    /// <summary>Fetches every document (in parallel, once) and opens the reader at <paramref name="start"/>.</summary>
    public static void Read(int start, ISet<int> read)
    {
        List<LegalText> docs = new();
        AnsiConsole.Status().Spinner(Spinner.Known.Dots12).SpinnerStyle(new Style(Theme.Accent))
            .Start("Fetching the documents…", _ => docs = Task.WhenAll(Documents.Select(d => LegalDocs.FetchAsync(d))).GetAwaiter().GetResult().ToList());
        Pager.Show(docs, start, read);
        var failed = docs.Where(d => d.Error != null).ToList();
        if (failed.Count > 0)
            AnsiConsole.MarkupLine($"[{Theme.Hex(Theme.Warn)}]![/] [grey]Could not load {string.Join(", ", failed.Select(f => f.Title))}; the links above open them in a browser.[/]");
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
                new Markup("[grey]Read them right here (pick “Read them here” below), or Ctrl/Cmd+click a link for the browser. You are asked once per machine.[/]")))
            .Header($" {Theme.GradientText("terms & license", 0, bold: true)} ")
            .Border(BoxBorder.Rounded)
            .BorderStyle(new Style(Theme.Accent))
            .Padding(2, 1);
    }

    private static void Record(InstallerConfig config, string how)
    {
        var at = DateTimeOffset.UtcNow.ToString("O");
        config.Set("TERMS_ACCEPTED_VERSION", Version.ToString());
        config.Set("TERMS_ACCEPTED_AT", at);
        config.Save();
        try
        {
            Directory.CreateDirectory(Path.GetDirectoryName(StateFile)!);
            File.WriteAllText(StateFile, $"version={Version}\naccepted_at={at}\nhow={how}\n" +
                                         string.Concat(Documents.Select(d => $"document={d.Url}\n")));
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
        {
            InstallLog.Warn($"Could not write {StateFile}: {ex.Message}");
        }
        InstallLog.Info($"Terms v{Version} accepted ({how}) at {at}: {string.Join(", ", Documents.Select(d => d.Url))}");
        AnsiConsole.MarkupLine($"[{Theme.Hex(Theme.Good)}]✓[/] [grey]Terms accepted, thank you.[/]");
    }
}
