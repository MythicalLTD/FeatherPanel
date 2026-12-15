using FeatherCli.Installer.Core;
using Spectre.Console;

namespace FeatherCli.Installer.Services;

/// <summary>
/// Hands work the C# installer has not ported yet (backups, migrations, firewall...) to install.bash, the legacy
/// installer kept until everything lives here. Source installs are native (<see cref="SourcePanelService"/>).
/// </summary>
public static class BashBridge
{
    private static readonly string[] LocalCandidates =
    {
        Path.Combine(InstallerPaths.PanelRoot, "installer", "install.bash"),
        "/usr/local/share/featherpanel/install.bash",
    };

    public static async Task<string> ResolveScriptAsync(Action<string>? log = null)
    {
        var overridePath = InstallerOptions.Env("FEATHERCLI_INSTALL_BASH");
        if (overridePath != null && File.Exists(overridePath)) return overridePath;
        foreach (var c in LocalCandidates)
            if (File.Exists(c)) return c;

        var tmp = Path.Combine(Path.GetTempPath(), $"featherpanel-install-{Guid.NewGuid():N}.bash");
        log?.Invoke($"Downloading {InstallerPaths.BashInstallerUrl}");
        using var http = new HttpClient { Timeout = TimeSpan.FromSeconds(60) };
        var script = await http.GetStringAsync(InstallerPaths.BashInstallerUrl);
        if (!script.StartsWith("#!"))
            throw new InstallerException("The downloaded bash installer looks wrong.", InstallerPaths.BashInstallerUrl);
        await File.WriteAllTextAsync(tmp, script);
        Unix.Chmod(tmp, UnixFileMode.UserRead | UnixFileMode.UserWrite | UnixFileMode.UserExecute);
        return tmp;
    }

    /// <summary>Runs install.bash on the terminal with FP_COMPONENT / FP_ACTION preselected.</summary>
    public static async Task<int> RunInteractiveAsync(string? component, string? action, IEnumerable<string>? args = null,
        IDictionary<string, string>? extraEnv = null)
    {
        var script = await ResolveScriptAsync(m => AnsiConsole.MarkupLine($"[grey]{Markup.Escape(m)}[/]"));
        var env = new Dictionary<string, string>();
        if (component != null) env["FP_COMPONENT"] = component;
        if (action != null) env["FP_ACTION"] = action;
        if (extraEnv != null)
            foreach (var (k, v) in extraEnv) env[k] = v;

        AnsiConsole.MarkupLine($"[grey]Handing over to the bash installer ({Markup.Escape(script)})…[/]");
        AnsiConsole.WriteLine();
        return await Shell.RunInteractiveAsync("bash", new[] { script }.Concat(args ?? Array.Empty<string>()), env);
    }

    /// <summary>Runs one of install.bash's single-purpose flags without a terminal (no menus involved).</summary>
    public static async Task RunFlagAsync(string flag, Action<string> log)
    {
        var script = await ResolveScriptAsync(log);
        var r = await Shell.RunAsync("bash", new[] { script, flag }, log, Shell.AptEnv);
        if (!r.Ok) throw new InstallerException($"install.bash {flag} failed.");
    }
}
