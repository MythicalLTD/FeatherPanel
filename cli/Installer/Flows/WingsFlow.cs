using FeatherCli.Installer.Core;
using FeatherCli.Installer.Platform;
using FeatherCli.Installer.Services;
using FeatherCli.Installer.Ui;
using Spectre.Console;

namespace FeatherCli.Installer.Flows;

public static class WingsFlow
{
    private enum Action { Install, Configure, Certificate, Update, MigrateToApt, Uninstall, More, Back }

    public static async Task MenuAsync(SystemInfo sys, InstallerOptions o)
    {
        while (true)
        {
            Banner.Section("FeatherWings");
            var installed = WingsService.IsInstalled;
            var choices = new List<Choice<Action>>();
            if (!installed) choices.Add(new(Action.Install, "Install FeatherWings"));
            else
            {
                choices.Add(new(Action.Configure, "Run the setup wizard", "(connect to your panel)"));
                choices.Add(new(Action.Certificate, "Get a certificate for this node"));
                choices.Add(new(Action.Update, "Update FeatherWings"));
                if (WingsService.CanMigrateToApt && await WingsService.AptPackageAsync() == null)
                    choices.Add(new(Action.MigrateToApt, "Switch FeatherWings to APT"));
                choices.Add(new(Action.Install, "Reinstall"));
                choices.Add(new(Action.Uninstall, "Uninstall"));
            }
            choices.Add(new(Action.More, "Backups and node migration…", "(bash installer)"));
            choices.Add(new(Action.Back, "Back"));

            switch (Ask.Select("Wings", choices))
            {
                case Action.Back: return;
                case Action.Install: await InstallAsync(sys, o, configure: true); break;
                case Action.Configure: await ConfigureAsync(null); break;
                case Action.Certificate:
                    await CertificateFlow.IssueAsync(dns: Ask.Select("Challenge", new List<Choice<bool>>
                    {
                        new(false, "HTTP", "(port 80 must reach this server)"),
                        new(true, "DNS", "(manual TXT record)"),
                    }));
                    break;
                case Action.Update:
                    await new StepRunner("Updating FeatherWings", new[]
                    {
                        new InstallStep("Update and restart", ctx => WingsService.UpdateAsync(sys, ctx.Log, ctx.Note)),
                    }).RunAsync();
                    break;
                case Action.MigrateToApt: await MigrateToAptAsync(); break;
                case Action.Uninstall:
                    if (Ask.TypeToConfirm("Uninstall FeatherWings? Running servers on this node will stop.", "yes"))
                        await new StepRunner("Uninstalling FeatherWings", new[]
                        {
                            new InstallStep("Remove daemon", ctx => WingsService.UninstallAsync(ctx.Log)),
                        }).RunAsync();
                    break;
                case Action.More: await BashBridge.RunInteractiveAsync("wings", null); break;
            }
            Ask.Pause();
        }
    }

    public static async Task MigrateToAptAsync()
    {
        var nightly = Ask.Select("FeatherWings APT channel", new List<Choice<bool>>
        {
            new(false, "Stable", "(latest production release)"),
            new(true, "Nightly", "(latest development build)"),
        });
        var package = nightly ? "featherwings-dev" : "featherwings";
        if (!Ask.Confirm($"Switch to {package} and restart Wings? Node config and server data stay in place.", false)) return;
        await RunAptMigrationAsync(nightly);
    }

    private static Task<bool> RunAptMigrationAsync(bool nightly) => new StepRunner("Switching FeatherWings to APT", new[]
    {
        new InstallStep("Migrate and restart Wings", ctx => WingsService.MigrateToAptAsync(nightly, ctx.Log)),
    }).RunAsync();

    public static async Task<bool> InstallAsync(SystemInfo sys, InstallerOptions o, bool configure)
    {
        if (!SystemFlow.VirtualizationOk(sys, o, "Wings")) return false;

        var methodEnv = (InstallerOptions.Env("FP_WINGS_METHOD") ?? InstallerOptions.Env("FP_DAEMON_METHOD"))?.ToLowerInvariant();
        var method = methodEnv switch
        {
            "apt" or "repo" or "package" => InstallMethod.Apt,
            "direct" or "binary" or "github" or "manual" => InstallMethod.Direct,
            _ when !Apt.Available => InstallMethod.Direct,
            _ => Ask.Select("Install method", new List<Choice<InstallMethod>>
            {
                new(InstallMethod.Apt, "APT repository", "(recommended: package-managed updates)"),
                new(InstallMethod.Direct, "Direct binary", "(GitHub download, manual updates)"),
            }),
        };
        if (method == InstallMethod.Apt && !Apt.Available) method = InstallMethod.Direct;

        var channelEnv = (InstallerOptions.Env("FP_WINGS_CHANNEL") ?? InstallerOptions.Env("FP_DAEMON_CHANNEL"))?.ToLowerInvariant();
        var nightly = method == InstallMethod.Apt && (channelEnv switch
        {
            "nightly" or "dev" or "development" => true,
            "stable" or "release" => false,
            _ => Ask.Select("Channel", new List<Choice<bool>>
            {
                new(false, "Stable", "(published releases)"),
                new(true, "Nightly", "(latest main builds)"),
            }),
        });

        if (method == InstallMethod.Apt && WingsService.CanMigrateToApt && await WingsService.AptPackageAsync() == null)
        {
            if (!o.Unattended && Theme.Interactive &&
                !Ask.Confirm("Switch the existing Wings service to APT without reconfiguring this node?", false)) return false;
            return await RunAptMigrationAsync(nightly);
        }

        var ok = await new StepRunner("Installing FeatherWings", new[]
        {
            new InstallStep("Install Docker engine", ctx => DockerPanelService.InstallDockerEngineAsync(ctx.Log)),
            new InstallStep("Check kernel swap support", ctx =>
            {
                var advice = WingsService.KernelSwapAdvice(sys.Kernel);
                if (advice.Length > 0) ctx.Warn(advice); else ctx.Note($"kernel {sys.Kernel}");
                return Task.CompletedTask;
            }),
            new InstallStep("Create directories", _ =>
            {
                WingsService.CreateDirectories();
                return Task.CompletedTask;
            }),
            method == InstallMethod.Apt
                ? new InstallStep($"Install {(nightly ? "featherwings-dev" : "featherwings")} from APT", ctx => WingsService.InstallAptAsync(nightly, ctx.Log))
                : new InstallStep("Download FeatherWings binary", ctx => WingsService.InstallDirectAsync(sys, ctx.Log, ctx.Note)),
        }).RunAsync();
        if (!ok) return false;

        var skipConfigure = InstallerOptions.Env("FP_WINGS_SKIP_CONFIGURE") is "true" or "1" or "yes";
        if (configure && !skipConfigure) await ConfigureAsync(InstallerOptions.Env("FP_PANEL_URL"));
        return true;
    }

    public static async Task ConfigureAsync(string? panelUrl)
    {
        if (!Theme.Interactive)
        {
            AnsiConsole.MarkupLine($"Run [bold]featherwings configure{(panelUrl != null ? " --panel-url " + Markup.Escape(panelUrl) : "")}[/] on this server to finish setup.");
            return;
        }
        AnsiConsole.MarkupLine("[grey]The wizard connects this machine to your panel, creates or joins the node, handles SSL and starts the service.[/]");
        var args = panelUrl != null ? new[] { "configure", "--panel-url", panelUrl } : new[] { "configure" };
        var code = await Shell.RunInteractiveAsync("featherwings", args);
        AnsiConsole.MarkupLine(code == 0 ? "[green]✓ FeatherWings configured.[/]" : $"[red]✗ featherwings configure exited with {code}.[/]");
    }
}
