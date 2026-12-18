using System.Reflection;
using FeatherCli.Installer.Core;
using FeatherCli.Installer.Platform;

namespace FeatherCli.Installer.Services;

/// <summary>
/// Host pieces the panel relies on outside its containers: the Docker updater the panel calls on
/// 127.0.0.1:9418 (setup_host_docker_updater) and the global `featherpanel` command
/// (install_featherpanel_command). The scripts are embedded byte-for-byte from install.bash.
/// </summary>
public static class HostIntegrationService
{
    public const string UpdaterDir = "/etc/featherpanel";
    public const string RunnerScript = UpdaterDir + "/docker-updater-run.sh";
    public const string HandlerScript = UpdaterDir + "/docker-updater-handler.sh";
    public const string UpdaterUnit = "featherpanel-docker-updater";
    public const string UpdaterServiceFile = "/etc/systemd/system/" + UpdaterUnit + ".service";
    public const int UpdaterPort = 9418;
    public const string PanelCommand = "/usr/local/bin/featherpanel";

    private const UnixFileMode Owner = UnixFileMode.UserRead | UnixFileMode.UserWrite | UnixFileMode.UserExecute;
    private const UnixFileMode Everyone = Owner | UnixFileMode.GroupRead | UnixFileMode.GroupExecute | UnixFileMode.OtherRead | UnixFileMode.OtherExecute;

    public static string Asset(string name)
    {
        using var stream = Assembly.GetExecutingAssembly().GetManifestResourceStream($"FeatherCli.Installer.Assets.{name}")
                           ?? throw new InvalidOperationException($"Embedded asset {name} is missing from this build.");
        using var reader = new StreamReader(stream);
        return reader.ReadToEnd();
    }

    public static bool UpdaterInstalled => File.Exists(UpdaterServiceFile);

    /// <summary>True when the unit runs feathercli's updater rather than install.bash's socat handler.</summary>
    public static bool UpdaterIsNative => File.Exists(UpdaterServiceFile) && File.ReadAllText(UpdaterServiceFile).Contains("install updater serve");

    /// <summary>Path systemd units should call; `dotnet FeatherCli.dll` during development falls back to the installed binary.</summary>
    public static string FeatherCliPath() =>
        Environment.ProcessPath is { } p && !Path.GetFileNameWithoutExtension(p).Equals("dotnet", StringComparison.OrdinalIgnoreCase)
            ? p : "/usr/local/bin/feathercli";

    /// <summary>
    /// Installs the updater as `feathercli install updater serve`: bound to Docker's host gateway,
    /// panel networks only, async jobs with progress. Same unit name and port as install.bash's
    /// version, so panels keep working without a config change.
    /// </summary>
    public static async Task InstallUpdaterAsync(Action<string> log)
    {
        DockerPanelService.EnsureUpdaterToken(log);
        if (string.IsNullOrEmpty(EnvFile.Get("DOCKER_UPDATER_TOKEN")))
            throw new InstallerException("DOCKER_UPDATER_TOKEN is missing from .env.");

        // The socat handler scripts are no longer used.
        foreach (var f in new[] { RunnerScript, HandlerScript })
            if (File.Exists(f)) File.Delete(f);
        Directory.CreateDirectory(UpdateJobs.Dir);

        await File.WriteAllTextAsync(UpdaterServiceFile, $"""
            [Unit]
            Description=FeatherPanel host updater (feathercli)
            After=network-online.target docker.service
            Requires=docker.service

            [Service]
            Type=simple
            ExecStart={FeatherCliPath()} install updater serve
            Environment=FEATHERCLI_NO_ANIMATION=1
            Restart=always
            RestartSec=3
            # Updates run in their own transient units (systemd-run); stopping this service never interrupts them.
            KillMode=mixed

            [Install]
            WantedBy=multi-user.target

            """);

        await Shell.RunAsync("systemctl", new[] { "daemon-reload" }, log);
        await Shell.RunAsync("systemctl", new[] { "enable", UpdaterUnit }, log);
        var r = await Shell.RunAsync("systemctl", new[] { "restart", UpdaterUnit }, log);
        if (!r.Ok)
            throw new InstallerException("The host updater service did not start.", $"journalctl -u {UpdaterUnit} -e");
        var gw = await UpdaterServer.HostGatewayAsync();
        log($"Host updater listening on {gw?.ToString() ?? "docker0"}:{UpdaterPort} (panel containers only)");
    }

    public static async Task RemoveUpdaterAsync(Action<string> log)
    {
        await Shell.RunAsync("systemctl", new[] { "disable", "--now", UpdaterUnit }, log);
        foreach (var f in new[] { UpdaterServiceFile, RunnerScript, HandlerScript })
            if (File.Exists(f)) File.Delete(f);
        await Shell.RunAsync("systemctl", new[] { "daemon-reload" }, log);
    }

    public static void InstallPanelCommand(Action<string> log)
    {
        File.WriteAllText(PanelCommand, Asset("featherpanel.sh"));
        Unix.Chmod(PanelCommand, Everyone);
        log($"Installed {PanelCommand} (try: featherpanel help)");
    }
}
