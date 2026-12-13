namespace FeatherCli.Installer.Core;

/// <summary>Command-line switches, mirroring install.bash flag names where they exist.</summary>
public sealed class InstallerOptions
{
    public bool SkipOsCheck { get; init; }
    public bool SkipVirtCheck { get; init; }
    public bool SkipSystemUpdate { get; init; }
    public bool NoAnimation { get; init; }
    public bool Yes { get; init; }
    public bool Classic { get; init; }
    public bool SkipInstallCheck { get; init; }
    /// <summary>Opt-in apt purge + autoremove after base packages (install.bash --system-cleanup).</summary>
    public bool SystemCleanup { get; init; }
    /// <summary>Install only; skip the follow-up configure wizard (--wings-install-only and friends).</summary>
    public bool Only { get; init; }
    /// <summary>Run from a timer: no prompts, no banner animation, defaults from .featherpanel.conf.</summary>
    public bool Unattended { get; init; }
    /// <summary>Update to the stable channel even if the panel runs dev images.</summary>
    public bool ForceStable { get; init; }
    /// <summary>Back up before updating: true/false overrides BACKUP_BEFORE_UPDATE, null uses it.</summary>
    public bool? Backup { get; init; }
    public bool UseDev { get; set; }
    public string? DevBranch { get; set; }
    public string? DevSha { get; set; }

    /// <summary>Use the env var when set, so panel quick-setup commands (FP_*) keep working.</summary>
    public static string? Env(string name)
    {
        var v = Environment.GetEnvironmentVariable(name);
        return string.IsNullOrWhiteSpace(v) ? null : v.Trim();
    }
}
