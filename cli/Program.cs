using System.CommandLine;
using System.Reflection;
using Microsoft.Extensions.DependencyInjection;
using Microsoft.Extensions.Logging;
using FeatherCli.Core.Commands;
using FeatherCli.Core.Configuration;
using FeatherCli.Core.Api;
using FeatherCli.Core.Api.Services;
using FeatherCli.Core.Update;
using Spectre.Console;

// Check for version flag before parsing
if (args.Contains("--version") || args.Contains("-v"))
{
    Console.WriteLine($"FeatherCli v{UpdateService.CurrentVersion}");
    Console.WriteLine($"Channel: {UpdateService.CurrentChannel} (commit {UpdateService.CurrentCommit})");
    Console.WriteLine("Built with .NET 10.0");
    Console.WriteLine("https://github.com/MythicalLTD/FeatherPanel");
    return 0;
}

try
{
    // Setup dependency injection
    var services = new ServiceCollection();

    // Configure logging based on verbose flag
    var isVerbose = args.Contains("--verbose");

    services.AddLogging(builder =>
    {
        builder.AddConsole();

        if (isVerbose)
        {
            builder.SetMinimumLevel(LogLevel.Information);
            // Keep HTTP logging for verbose mode
        }
        else
        {
            builder.SetMinimumLevel(LogLevel.Warning); // Only show warnings and errors by default

            // Suppress HTTP client logging
            builder.AddFilter("System.Net.Http.HttpClient", LogLevel.None);
            builder.AddFilter("Microsoft.Extensions.Http", LogLevel.None);
        }
    });

    // Add HTTP client
    services.AddHttpClient<FeatherPanelApiClient>(client =>
    {
        client.Timeout = TimeSpan.FromSeconds(30);
    });

    // Add HTTP client for services
    services.AddHttpClient();

    // Add core services
    services.AddSingleton<ConfigManager>();
    services.AddSingleton<CommandRegistry>();

    // Add API services
    services.AddSingleton<ServerService>();
    services.AddSingleton<PowerService>();
    services.AddSingleton<LogService>();
    services.AddSingleton<BackupService>();
    services.AddSingleton<FileService>();
    services.AddSingleton<DatabaseService>();
    services.AddSingleton<ScheduleService>();
    services.AddSingleton<AccountService>();
    services.AddSingleton<OAuth2Service>();

    // Build service provider
    var serviceProvider = services.BuildServiceProvider();

    // Create command registry and root command
    var commandRegistry = serviceProvider.GetRequiredService<CommandRegistry>();
    var rootCommand = commandRegistry.CreateRootCommand();

    // Add global options
    var verboseOption = new Option<bool>("--verbose", "Enable verbose output");
    rootCommand.AddGlobalOption(verboseOption);

    // Add version command
    var versionCommand = new Command("version", "Show version information");
    versionCommand.SetHandler(() =>
    {
        AnsiConsole.MarkupLine($"[bold blue]FeatherCli v{Markup.Escape(UpdateService.CurrentVersion)}[/]");
        AnsiConsole.MarkupLine($"[dim]Channel: {UpdateService.CurrentChannel} (commit {UpdateService.CurrentCommit})[/]");
        AnsiConsole.MarkupLine("[dim]Built with .NET 10.0[/]");
        AnsiConsole.MarkupLine("[dim]https://github.com/MythicalLTD/FeatherPanel[/]");
    });
    rootCommand.AddCommand(versionCommand);
    rootCommand.AddCommand(FeatherCli.Commands.Completion.CompletionCommandModule.Create());

    UpdateService.CleanupPreviousUpdate();

    // Check for a newer build in the background (at most once a day) and mention it after the command.
    using var noticeCts = new CancellationTokenSource(TimeSpan.FromSeconds(5));
    Task<string?>? notice = null;
    var skipNotice = args.Length == 0
        || args[0] is "update" or "version" or "completion" or "--help" or "-h" or "-?"
        || args[0].StartsWith("[suggest", StringComparison.Ordinal) // tab completion: no network, no extra output
        || Console.IsErrorRedirected
        || !string.IsNullOrEmpty(Environment.GetEnvironmentVariable("CI"))
        || !string.IsNullOrEmpty(Environment.GetEnvironmentVariable("FEATHERCLI_NO_UPDATE_CHECK"));
    if (!skipNotice)
    {
        var noticeHttp = serviceProvider.GetRequiredService<IHttpClientFactory>().CreateClient();
        var updater = new UpdateService(noticeHttp, serviceProvider.GetRequiredService<ConfigManager>().ConfigDirectory);
        notice = updater.GetNoticeAsync(noticeCts.Token);
    }

    // Run the command
    var exitCode = await rootCommand.InvokeAsync(args);
    if (exitCode == 0)
    {
        exitCode = Environment.ExitCode;
    }

    if (notice != null && await Task.WhenAny(notice, Task.Delay(1500)) == notice && notice.Result is { } message)
    {
        Console.Error.WriteLine();
        Console.Error.WriteLine(message);
    }

    return exitCode;
}
catch (Exception ex)
{
    AnsiConsole.MarkupLine($"[red]✗ Unexpected error: {ex.Message}[/]");
    if (args.Contains("--verbose"))
    {
        AnsiConsole.MarkupLine($"[red]Stack trace: {ex.StackTrace}[/]");
    }
    return 1;
}
