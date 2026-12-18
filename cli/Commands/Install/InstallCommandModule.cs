using System.CommandLine;
using System.CommandLine.Invocation;
using FeatherCli.Core.Commands;
using FeatherCli.Installer;
using FeatherCli.Installer.Core;

namespace FeatherCli.Commands.Install;

/// <summary>`feathercli install`: experimental C# port of installer/install.bash.</summary>
public class InstallCommandModule : ICommandModule
{
    public string Name => "install";
    public string Description => "Install and manage FeatherPanel, Wings and certificates on this server (experimental)";

    private readonly Option<bool> _skipOs = new("--skip-os-check", "Skip the OS version check");
    private readonly Option<bool> _skipVirt = new("--skip-virt-check", "Skip the virtualization check");
    private readonly Option<bool> _skipUpdate = new("--skip-system-update", "Don't run apt update/upgrade first");
    // ARM64 is native and armv6/armv7 get QEMU automatically; kept hidden so old commands still parse.
    private readonly Option<bool> _forceArm = new("--force-arm", "No longer needed (ignored)") { IsHidden = true };
    private readonly Option<bool> _noAnim = new("--no-animation", "Disable the animated banner");
    private readonly Option<bool> _yes = new(new[] { "--yes", "-y" }, "Don't ask for the final confirmation");
    private readonly Option<bool> _classic = new("--classic", "Use the simple prompt menu instead of the full-screen dashboard");
    private readonly Option<bool> _dev = new("--dev", "Use development images");
    private readonly Option<string?> _devBranch = new("--dev-branch", "Development branch to install from (implies --dev)");
    private readonly Option<string?> _devSha = new("--dev-sha", "Development commit to install (implies --dev)");
    private readonly Option<bool> _skipInstallCheck = new("--skip-install-check", "Install even if FeatherPanel already looks installed");
    private readonly Option<bool> _systemCleanup = new("--system-cleanup", "After base packages, run apt purge + autoremove (risky on shared hosts)");
    private readonly Option<bool> _only = new("--only", "Install only; skip the configure wizard (wings, quilld)");
    private readonly Option<bool> _stable = new("--stable", "Update to the stable release even if the panel runs dev images");
    private readonly Option<bool> _backup = new("--backup", "Back up before updating (overrides BACKUP_BEFORE_UPDATE)");
    private readonly Option<bool> _noBackup = new("--no-backup", "Don't back up before updating");
    private readonly Option<FileInfo?> _answers = new("--answers", "JSON or KEY=VALUE file answering every question (see README)");
    private readonly Option<bool> _unattended = new("--unattended", "No prompts; used by the auto-update and backup timers");

    public Command CreateCommand(IServiceProvider serviceProvider)
    {
        var command = new Command(Name, Description);
        foreach (var alias in Aliases) command.AddAlias(alias);
        foreach (var opt in new Option[] { _skipOs, _skipVirt, _skipUpdate, _forceArm, _noAnim, _yes, _classic, _dev, _devBranch, _devSha,
                     _skipInstallCheck, _systemCleanup, _only, _unattended, _stable, _backup, _noBackup, _answers })
            command.AddGlobalOption(opt);

        command.SetHandler(ctx => Run(ctx, InstallTarget.Menu));
        command.AddCommand(Sub("panel", "Install FeatherPanel (Docker)", InstallTarget.Panel, "fp"));
        command.AddCommand(Sub("wings", "Install FeatherWings", InstallTarget.Wings, "wing", "node"));
        command.AddCommand(Sub("certs", "Manage TLS certificates (Let's Encrypt and self-signed)", InstallTarget.Certificates, "cert", "ssl"));
        command.AddCommand(Sub("doctor", "Check whether this server is ready for FeatherPanel", InstallTarget.Doctor, "check"));
        command.AddCommand(Sub("setup", "First-run setup: admin account, panel name, features", InstallTarget.Setup, "oobe", "wizard"));
        command.AddCommand(Sub("dbhost", "Run a database host for game servers (MariaDB, MySQL, PostgreSQL, MongoDB, ClickHouse, Redis)", InstallTarget.DatabaseHost, "db", "database"));
        command.AddCommand(Sub("update", "Update the panel (backup, pull, recreate; rolls back if it fails)", InstallTarget.Update, "upgrade"));
        command.AddCommand(Sub("quilld", "Install FeatherQuilld (web hosting daemon)", InstallTarget.Quilld, "quill"));
        command.AddCommand(Sub("tail", "Install FeatherTail on this Proxmox VE node", InstallTarget.Tail));
        command.AddCommand(Sub("nest", "Install FeatherNest (isolated database instances per server)", InstallTarget.Nest));
        command.AddCommand(Sub("proxy", "Install FeatherProxy (private network between Wings nodes)", InstallTarget.Proxy));
        command.AddCommand(Sub("backup", "Create a panel backup (and apply the retention policy)", InstallTarget.Backup, "backups"));
        command.AddCommand(UpdaterCommand());
        command.AddCommand(Sub("support", "Upload the install log (secrets removed) and show support options", InstallTarget.Support));
        return command;
    }

    /// <summary>`install updater serve|setup|status`: the host service the panel calls to update itself.</summary>
    private static Command UpdaterCommand()
    {
        var updater = new Command("updater", "Host updater the panel uses for in-panel updates");
        var serve = new Command("serve", "Run the updater (systemd runs this; listens for the panel containers only)");
        serve.SetHandler(async ctx =>
        {
            if (LinuxOnly(ctx)) return;
            using var cts = new CancellationTokenSource();
            Console.CancelKeyPress += (_, e) => { e.Cancel = true; cts.Cancel(); };
            AppDomain.CurrentDomain.ProcessExit += (_, _) => cts.Cancel();
            ctx.ExitCode = await Installer.Services.UpdaterServer.ServeAsync(cts.Token);
        });
        var setup = new Command("setup", "Install or repair the updater service (replaces install.bash's socat updater)");
        setup.SetHandler(async ctx =>
        {
            if (LinuxOnly(ctx)) return;
            try
            {
                await Installer.Services.HostIntegrationService.InstallUpdaterAsync(Console.WriteLine);
                ctx.ExitCode = 0;
            }
            catch (InstallerException ex)
            {
                Console.Error.WriteLine($"{ex.Message}{(ex.Hint != null ? $" ({ex.Hint})" : "")}");
                ctx.ExitCode = 1;
            }
        });
        updater.AddCommand(serve);
        updater.AddCommand(setup);
        return updater;
    }

    /// <summary>The host updater is a systemd service; Docker Desktop installs update with `feathercli install update`.</summary>
    private static bool LinuxOnly(System.CommandLine.Invocation.InvocationContext ctx)
    {
        if (OperatingSystem.IsLinux()) return false;
        Console.Error.WriteLine("The host updater runs on Linux servers only. On macOS and Windows run: feathercli install update");
        ctx.ExitCode = 1;
        return true;
    }

    /// <summary>Other names for `install` itself: `feathercli installer`, `feathercli i`, `feathercli tui` …</summary>
    public static readonly string[] Aliases = { "installer", "i", "tui" };

    private Command Sub(string name, string description, InstallTarget target, params string[] aliases)
    {
        var sub = new Command(name, description);
        foreach (var alias in aliases) sub.AddAlias(alias);
        sub.SetHandler(ctx => Run(ctx, target));
        return sub;
    }

    private async Task Run(InvocationContext ctx, InstallTarget target)
    {
        var p = ctx.ParseResult;
        if (p.GetValueForOption(_answers) is { } answers)
        {
            try
            {
                var n = AnswersFile.Apply(answers.FullName);
                Console.WriteLine($"Loaded {n} answers from {answers.Name}");
            }
            catch (InstallerException ex)
            {
                Console.Error.WriteLine($"✗ {ex.Message}{(ex.Hint != null ? $"\n  {ex.Hint}" : "")}");
                ctx.ExitCode = 1;
                return;
            }
        }
        var branch = p.GetValueForOption(_devBranch);
        var sha = p.GetValueForOption(_devSha);
        var options = new InstallerOptions
        {
            SkipOsCheck = p.GetValueForOption(_skipOs),
            SkipVirtCheck = p.GetValueForOption(_skipVirt),
            SkipSystemUpdate = p.GetValueForOption(_skipUpdate),
            NoAnimation = p.GetValueForOption(_noAnim),
            Yes = p.GetValueForOption(_yes),
            Classic = p.GetValueForOption(_classic),
            UseDev = p.GetValueForOption(_dev) || branch != null || sha != null,
            DevBranch = branch,
            DevSha = sha,
            SkipInstallCheck = p.GetValueForOption(_skipInstallCheck),
            SystemCleanup = p.GetValueForOption(_systemCleanup),
            Only = p.GetValueForOption(_only),
            Unattended = p.GetValueForOption(_unattended),
            ForceStable = p.GetValueForOption(_stable),
            Backup = p.GetValueForOption(_noBackup) ? false : p.GetValueForOption(_backup) ? true : null,
        };
        ctx.ExitCode = await InstallerApp.RunAsync(target, options);
    }
}
