using System.Security.Cryptography;
using FeatherCli.Installer.Core;
using FeatherCli.Installer.Platform;

namespace FeatherCli.Installer.Services;

public sealed record FirewallPlan(bool Ufw, bool UfwActive, bool Iptables, IReadOnlyList<int> Allow, int? Deny, string Reason);

/// <summary>Opens 80/443 (or the panel port) and, behind a reverse proxy, blocks direct access to the panel port.</summary>
public static class FirewallService
{
    public static async Task<FirewallPlan> PlanAsync(int panelPort)
    {
        var proxied = File.Exists(InstallerPaths.NginxSite) || File.Exists(InstallerPaths.NginxSiteEnabled)
                      || File.Exists(InstallerPaths.ApacheSite) || File.Exists("/etc/apache2/sites-enabled/featherpanel.conf");
        var ufw = Shell.CommandExists("ufw");
        var active = ufw && (await Shell.RunAsync("ufw", new[] { "status" })).Output.Contains("Status: active");
        var ipt = Shell.CommandExists("iptables");
        return proxied
            ? new FirewallPlan(ufw, active, ipt, new[] { 80, 443 }, panelPort, "reverse proxy found: allow web ports, block direct panel access")
            : new FirewallPlan(ufw, active, ipt, new[] { panelPort }, null, "no reverse proxy: allow the panel port");
    }

    public static async Task ApplyAsync(FirewallPlan plan, Action<string> log)
    {
        if (!plan.UfwActive && !plan.Iptables)
            throw new InstallerException("No active ufw and no iptables found.", "Install ufw or iptables, or manage the firewall at your provider.");
        foreach (var port in plan.Allow)
        {
            if (plan.UfwActive) await Shell.RunAsync("ufw", new[] { "allow", $"{port}/tcp" }, log);
            if (plan.Iptables && !await Shell.SucceedsAsync("iptables", "-C", "INPUT", "-p", "tcp", "--dport", port.ToString(), "-j", "ACCEPT"))
                await Shell.RunAsync("iptables", new[] { "-I", "INPUT", "-p", "tcp", "--dport", port.ToString(), "-j", "ACCEPT" }, log);
            log($"allowed {port}/tcp");
        }
        if (plan.Deny is { } deny)
        {
            if (plan.UfwActive) await Shell.RunAsync("ufw", new[] { "deny", $"{deny}/tcp" }, log);
            if (plan.Iptables)
            {
                while (await Shell.SucceedsAsync("iptables", "-C", "INPUT", "-p", "tcp", "--dport", deny.ToString(), "-j", "ACCEPT"))
                    await Shell.RunAsync("iptables", new[] { "-D", "INPUT", "-p", "tcp", "--dport", deny.ToString(), "-j", "ACCEPT" }, log);
                if (!await Shell.SucceedsAsync("iptables", "-C", "INPUT", "-p", "tcp", "--dport", deny.ToString(), "-j", "DROP"))
                    await Shell.RunAsync("iptables", new[] { "-I", "INPUT", "-p", "tcp", "--dport", deny.ToString(), "-j", "DROP" }, log);
            }
            log($"blocked direct access to {deny}/tcp");
        }
        if (plan.Iptables && !plan.UfwActive)
            log("Note: plain iptables rules are lost on reboot unless you install iptables-persistent.");
    }
}

public sealed record RemoteDbResult(string Host, string User, string Password);

/// <summary>Prepares a MySQL/MariaDB server for FeatherPanel "Database Hosts" (port of setup_remote_mysql_host).</summary>
public static class RemoteDatabaseService
{
    public static async Task<string?> ServiceAsync()
    {
        var units = (await Shell.RunAsync("systemctl", new[] { "list-unit-files", "--no-legend", "mariadb.service", "mysql.service" })).Output;
        if (units.Contains("mariadb.service")) return "mariadb";
        if (units.Contains("mysql.service")) return "mysql";
        return null;
    }

    public static string? ConfigFile() => new[]
    {
        "/etc/mysql/mariadb.conf.d/50-server.cnf", "/etc/mysql/mysql.conf.d/mysqld.cnf", "/etc/mysql/my.cnf",
    }.FirstOrDefault(File.Exists);

    public static async Task<bool> RootSocketWorksAsync() => await Shell.SucceedsAsync("mysql", "-e", "SELECT 1");

    public static async Task<RemoteDbResult> SetupAsync(bool installIfMissing, bool openFirewall, string? rootPassword, Action<string> log)
    {
        var service = await ServiceAsync();
        if (service == null)
        {
            if (!installIfMissing) throw new InstallerException("No MySQL/MariaDB server found.");
            await Apt.EnsureAsync(new[] { "mariadb-server" }, log);
            service = "mariadb";
        }

        var conf = ConfigFile() ?? throw new InstallerException("Could not find the MySQL/MariaDB server config file.");
        if (!File.Exists(conf + ".featherpanel.bak")) File.Copy(conf, conf + ".featherpanel.bak");
        var lines = File.ReadAllLines(conf).ToList();
        var bind = lines.FindIndex(l => System.Text.RegularExpressions.Regex.IsMatch(l, @"^\s*#?\s*bind-address"));
        if (bind >= 0) lines[bind] = "bind-address = 0.0.0.0";
        else
        {
            var section = lines.FindIndex(l => l.Trim() == "[mysqld]");
            if (section >= 0) lines.Insert(section + 1, "bind-address = 0.0.0.0");
            else lines.AddRange(new[] { "", "[mysqld]", "bind-address = 0.0.0.0" });
        }
        File.WriteAllLines(conf, lines);
        log($"bind-address = 0.0.0.0 in {conf}");
        if (!(await Shell.RunAsync("systemctl", new[] { "restart", service }, log)).Ok)
            throw new InstallerException($"{service} did not restart.", $"Your previous config is at {conf}.featherpanel.bak");

        if (openFirewall)
        {
            if (Shell.CommandExists("ufw") && (await Shell.RunAsync("ufw", new[] { "status" })).Output.Contains("Status: active"))
                await Shell.RunAsync("ufw", new[] { "allow", "3306/tcp" }, log);
            else if (Shell.CommandExists("firewall-cmd"))
            {
                await Shell.RunAsync("firewall-cmd", new[] { "--add-port=3306/tcp", "--permanent" }, log);
                await Shell.RunAsync("firewall-cmd", new[] { "--reload" }, log);
            }
            else log("No ufw/firewalld; open 3306/tcp at your provider if needed.");
        }

        const string alphabet = "ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789";
        var password = new string(Enumerable.Range(0, 32).Select(_ => alphabet[RandomNumberGenerator.GetInt32(alphabet.Length)]).ToArray());
        // ALTER as well as CREATE so re-running the helper actually rotates the password.
        var sql = $"""
            CREATE USER IF NOT EXISTS 'featherworker'@'%' IDENTIFIED BY '{password}';
            ALTER USER 'featherworker'@'%' IDENTIFIED BY '{password}';
            GRANT ALL PRIVILEGES ON *.* TO 'featherworker'@'%' WITH GRANT OPTION;
            FLUSH PRIVILEGES;
            """;
        var args = rootPassword == null ? Array.Empty<string>() : new[] { "-u", "root", $"-p{rootPassword}" };
        var r = await Shell.RunAsync("mysql", args, stdin: sql);
        if (!r.Ok) throw new InstallerException("Could not create the featherworker user.", "Check the root password.");

        var (v4, _) = await SystemInfo.DetectPublicIpsAsync();
        return new RemoteDbResult(v4 ?? "YOUR_DATABASE_SERVER_IP", "featherworker", password);
    }
}

/// <summary>
/// Source (non-Docker) installs. The heavy lifting lives in installer/source/*.bash; like install.bash we
/// download the scripts for the chosen branch and run them, pre-answering their questions through env vars.
/// </summary>
public static class SourceInstallService
{
    public static string Branch(InstallerOptions o) => o.UseDev ? o.DevBranch ?? "develop" : "main";

    public static async Task<Dictionary<string, string>> RefEnvAsync(InstallerOptions o)
    {
        if (o.UseDev)
            return new() { ["PANEL_GIT_REF_TYPE"] = "branch", ["PANEL_GIT_REF"] = o.DevBranch ?? "develop" };
        using var http = new HttpClient { Timeout = TimeSpan.FromSeconds(20) };
        http.DefaultRequestHeaders.UserAgent.ParseAdd("FeatherCli-Installer");
        var json = Newtonsoft.Json.Linq.JObject.Parse(await http.GetStringAsync("https://api.github.com/repos/MythicalLTD/FeatherPanel/releases/latest"));
        var tag = json["tag_name"]?.ToString() ?? throw new InstallerException("Could not resolve the latest FeatherPanel release.");
        return new() { ["PANEL_GIT_REF_TYPE"] = "tag", ["PANEL_GIT_REF"] = tag };
    }

    public static async Task<string> DownloadAsync(InstallerOptions o, string relative, Action<string> log)
    {
        var url = $"{InstallerPaths.RawGitHub}/{Branch(o)}/installer/source/{relative}.bash";
        var local = Path.Combine(InstallerPaths.PanelRoot, "installer", "source", relative + ".bash");
        var target = Path.Combine(Path.GetTempPath(), $"featherpanel-source-{relative.Replace('/', '-')}.bash");
        if (File.Exists(local) && !o.UseDev)
        {
            File.Copy(local, target, true);
            log($"Using local {local}");
        }
        else
        {
            log($"Downloading {url}");
            using var http = new HttpClient { Timeout = TimeSpan.FromSeconds(30) };
            await File.WriteAllTextAsync(target, await http.GetStringAsync(url));
        }
        Unix.Chmod(target, UnixFileMode.UserRead | UnixFileMode.UserWrite | UnixFileMode.UserExecute);
        return target;
    }

    public static string PrereqScript(SystemInfo s) => s.OsId switch
    {
        "debian" => "debian",
        "ubuntu" or "ubuntu-server" => "ubuntu",
        _ => "universal",
    };

    public static async Task RunAsync(string script, Dictionary<string, string> env, Action<string> log)
    {
        foreach (var (k, v) in Shell.AptEnv) env.TryAdd(k, v);
        var r = await Shell.RunAsync("bash", new[] { script }, log, env);
        if (!r.Ok) throw new InstallerException($"{Path.GetFileName(script)} failed.", $"See {InstallLog.Path}");
    }

    public static void MarkSource() => File.WriteAllText(InstallerPaths.InstallModeFile, "source\n");

    public static string Mode()
    {
        if (File.Exists(InstallerPaths.InstallModeFile)) return File.ReadAllText(InstallerPaths.InstallModeFile).Trim().ToLowerInvariant();
        return File.Exists(InstallerPaths.ComposeFile) ? "docker" : "unknown";
    }
}
