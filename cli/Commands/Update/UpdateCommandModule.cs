using System.CommandLine;
using Microsoft.Extensions.DependencyInjection;
using FeatherCli.Core.Commands;
using FeatherCli.Core.Configuration;
using FeatherCli.Core.Update;
using Spectre.Console;

namespace FeatherCli.Commands.Update;

public class UpdateCommandModule : ICommandModule
{
    public string Name => "update";
    public string Description => "Update FeatherCLI to the newest build of its channel";

    public Command CreateCommand(IServiceProvider serviceProvider)
    {
        var command = new Command(Name, Description);
        var checkOption = new Option<bool>("--check", "Only report whether an update is available");
        var forceOption = new Option<bool>("--force", "Reinstall even when already up to date");
        var channelOption = new Option<string?>("--channel", "Switch channel: stable or dev (nightly)")
            .FromAmong("stable", "dev");
        command.AddOption(checkOption);
        command.AddOption(forceOption);
        command.AddOption(channelOption);

        command.SetHandler(async (bool check, bool force, string? channelArg) =>
        {
            var http = serviceProvider.GetRequiredService<IHttpClientFactory>().CreateClient();
            http.Timeout = TimeSpan.FromMinutes(5);
            var config = serviceProvider.GetRequiredService<ConfigManager>();
            var updater = new UpdateService(http, config.ConfigDirectory);
            var channel = channelArg ?? UpdateService.CurrentChannel;

            AnsiConsole.MarkupLine($"Installed: [bold]{Markup.Escape(UpdateService.CurrentVersion)}[/] ({UpdateService.CurrentChannel})");

            UpdateCheckResult result;
            try
            {
                result = await updater.CheckAsync(channel);
            }
            catch (Exception ex)
            {
                AnsiConsole.MarkupLine($"[red]✗ Could not check for updates: {Markup.Escape(ex.Message)}[/]");
                Environment.ExitCode = 1;
                return;
            }

            AnsiConsole.MarkupLine($"Latest {channel}: [bold]{Markup.Escape(result.Manifest.Version)}[/]");
            if (!result.UpdateAvailable && !force)
            {
                AnsiConsole.MarkupLine("[green]✓ FeatherCLI is up to date.[/]");
                return;
            }
            if (check)
            {
                AnsiConsole.MarkupLine("[yellow]An update is available. Run without --check to install it.[/]");
                return;
            }

            var aptPackage = UpdateService.AptPackage();
            if (aptPackage != null)
            {
                AnsiConsole.MarkupLine($"[yellow]This copy was installed with apt. Update it with:[/]");
                AnsiConsole.MarkupLine($"  sudo apt update && sudo apt install --only-upgrade {aptPackage}");
                return;
            }

            try
            {
                var path = await AnsiConsole.Status().StartAsync("Downloading update...",
                    _ => updater.InstallAsync(result.Manifest, channel));
                AnsiConsole.MarkupLine($"[green]✓ Updated to {Markup.Escape(result.Manifest.Version)}[/] [dim]({Markup.Escape(path)})[/]");
            }
            catch (UnauthorizedAccessException)
            {
                AnsiConsole.MarkupLine($"[red]✗ No permission to replace {Markup.Escape(Environment.ProcessPath ?? "the executable")}. Run the update with sudo or as administrator.[/]");
                Environment.ExitCode = 1;
            }
            catch (Exception ex)
            {
                AnsiConsole.MarkupLine($"[red]✗ Update failed: {Markup.Escape(ex.Message)}[/]");
                Environment.ExitCode = 1;
            }
        }, checkOption, forceOption, channelOption);

        return command;
    }
}
