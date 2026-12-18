namespace FeatherCli.Installer.Core;

/// <summary>Filesystem locations shared with install.bash. Both installers must agree on these.</summary>
public static class InstallerPaths
{
    /// <summary>
    /// /var/www/featherpanel on Linux (shared with install.bash). On macOS and Windows (Docker Desktop) the
    /// panel lives in the user's home: ~/FeatherPanel. FEATHERPANEL_HOME overrides both.
    /// </summary>
    public static readonly string PanelRoot = ResolveRoot();
    public static readonly string LogFile = PanelRoot + "/install.log";
    public static readonly string ConfigFile = PanelRoot + "/.featherpanel.conf";
    public static readonly string ComposeFile = PanelRoot + "/docker-compose.yml";
    public static readonly string EnvFile = PanelRoot + "/.env";
    public static readonly string InstallModeFile = PanelRoot + "/.install_mode";
    public static readonly string InstalledMarker = PanelRoot + "/.installed";
    public static readonly string BackupDir = PanelRoot + "/backups";

    /// <summary>
    /// macOS or Windows: panel only, through Docker Desktop. FEATHERCLI_DESKTOP_MODE=1 forces it on Linux
    /// (testing the desktop flow in CI; pair it with FEATHERPANEL_HOME).
    /// </summary>
    public static bool Desktop => OperatingSystem.IsMacOS() || OperatingSystem.IsWindows()
                                  || Environment.GetEnvironmentVariable("FEATHERCLI_DESKTOP_MODE") == "1";

    private static string ResolveRoot()
    {
        var custom = Environment.GetEnvironmentVariable("FEATHERPANEL_HOME");
        if (!string.IsNullOrWhiteSpace(custom)) return Path.GetFullPath(custom).TrimEnd('/', '\\').Replace('\\', '/');
        if (OperatingSystem.IsLinux()) return "/var/www/featherpanel";
        return Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.UserProfile), "FeatherPanel").Replace('\\', '/');
    }

    public const string WingsConfigDir = "/etc/featherpanel";
    public const string LetsEncryptLive = "/etc/letsencrypt/live";
    public const string SelfSignedDir = "/etc/featherpanel/certs";

    public const string NginxSite = "/etc/nginx/sites-available/featherpanel";
    public const string NginxSiteEnabled = "/etc/nginx/sites-enabled/featherpanel";
    public const string ApacheSite = "/etc/apache2/sites-available/featherpanel.conf";

    public const string RawGitHub = "https://raw.githubusercontent.com/MythicalLTD/FeatherPanel/refs/heads";
    public const string BashInstallerUrl = "https://get.featherpanel.com/stable.sh";

    public const int DefaultPanelPort = 4831;
}

public static class Unix
{
    /// <summary>chmod that is a no-op on Windows.</summary>
    public static void Chmod(string path, UnixFileMode mode)
    {
        if (!OperatingSystem.IsWindows()) File.SetUnixFileMode(path, mode);
    }
}
