using System.Security.Cryptography;
using FeatherCli.Installer.Core;
using FeatherCli.Installer.Platform;
using FeatherCli.Installer.Ui;

namespace FeatherCli.Installer.Services;

/// <summary>Answers for a source install, collected before anything runs.</summary>
public sealed class SourcePlan
{
    public bool UseDev { get; set; }
    public string Branch { get; set; } = "develop";
    /// <summary>Resolved before install: "tag" or "branch".</summary>
    public string RefType { get; set; } = "branch";
    public string Ref { get; set; } = "develop";
    public bool CloudflareTunnel { get; set; }
    public string? TunnelToken { get; set; }
    public string? Domain { get; set; }
    public bool Ssl { get; set; }
    public string? Email { get; set; }
}

/// <summary>
/// FeatherPanel built from the git checkout on the host: FrankenPHP backend, Next.js standalone frontend, MCP
/// server and the Rust async runner as systemd units behind nginx. Replaces installer/source/*.bash, which stay
/// only for the legacy install.bash.
/// </summary>
public static class SourcePanelService
{
    public const string DefaultRepo = "https://github.com/mythicalltd/featherpanel.git";
    /// <summary>FEATHERPANEL_SOURCE_REPO installs from a fork or mirror.</summary>
    public static string Repo => InstallerOptions.Env("FEATHERPANEL_SOURCE_REPO") ?? DefaultRepo;
    private const string NvmVersion = "v0.40.4";

    public static SourceLayout Layout => new(InstallerPaths.PanelRoot);

    private static readonly string[] PhpExtensions =
    {
        "common", "cli", "gd", "mysql", "mbstring", "bcmath", "xml", "curl", "zip", "intl", "redis", "mongodb",
        "pgsql", "sqlite3", "ldap", "bz2", "gmp", "imagick", "yaml",
    };

    private static readonly string[] FrankenRequired = { "pdo-mysql", "mysqli", "redis", "gd", "intl", "bcmath", "zip" };
    private static readonly string[] FrankenOptional =
        { "ldap", "mongodb", "pgsql", "pdo-pgsql", "sqlite3", "pdo-sqlite", "bz2", "gmp", "imagick", "yaml" };

    /// <summary>Paths an update keeps (installed tools, uploads, config).</summary>
    private static readonly string[] KeepOnClean =
    {
        "backend/public/pma", "backend/public/webmail", "backend/public/attachments", "backend/public/addons",
        "backend/public/components", "backend/storage/addons", "backend/storage/data", "backend/storage/config",
    };

    // ---- install / update / remove step lists ------------------------------------------------

    public static async Task ResolveRefAsync(SourcePlan plan)
    {
        if (plan.UseDev)
        {
            plan.RefType = "branch";
            plan.Ref = plan.Branch;
            return;
        }
        using var http = new HttpClient { Timeout = TimeSpan.FromSeconds(20) };
        http.DefaultRequestHeaders.UserAgent.ParseAdd("FeatherCli-Installer");
        var json = Newtonsoft.Json.Linq.JObject.Parse(
            await http.GetStringAsync("https://api.github.com/repos/MythicalLTD/FeatherPanel/releases/latest"));
        plan.RefType = "tag";
        plan.Ref = json["tag_name"]?.ToString() ?? throw new InstallerException("Could not resolve the latest FeatherPanel release.");
    }

    public static List<InstallStep> InstallSteps(SystemInfo sys, SourcePlan plan)
    {
        var l = Layout;
        var sslIssued = false;
        var steps = new List<InstallStep>
        {
            new("Resolve version", async ctx =>
            {
                await ResolveRefAsync(plan);
                ctx.Note($"{plan.RefType} {plan.Ref}");
            }),
            new("System packages (PHP, MariaDB, Redis, nginx)", ctx => InstallSystemPackagesAsync(sys, ctx.Log)),
            new($"Node.js {SourceLayout.NodeVersion} and pnpm", async ctx => ctx.Note(await EnsureNodeAsync(ctx.Log))),
            new("Rust toolchain", ctx => EnsureRustAsync(ctx.Log)),
            new("Get the source", async ctx => { await SyncRepoAsync(l, plan, ctx.Log); ctx.Note(plan.Ref); }),
            new("Backend dependencies (composer)", async ctx =>
            {
                await FixPermissionsAsync(l);
                await ComposerInstallAsync(l, ctx.Log);
            }),
            new("Database", ctx => ConfigureDatabaseAsync(l, ctx.Log)),
            new("Redis", ctx => ConfigureRedisAsync(l, ctx.Log)),
            new("Panel configuration", async _ =>
            {
                WritePanelEnv(l);
                await FixPermissionsAsync(l);
            }),
            new("Database migrations", ctx => MigrateAsync(l, ctx.Log)),
            new("Backend (FrankenPHP)", async ctx =>
            {
                await SetupFrankenPhpAsync(l, ctx.Log);
                await FixPermissionsAsync(l);
                await StartBackendAsync(ctx.Log);
            }),
            new("Async runner", async ctx =>
            {
                await BuildRunnerAsync(l, ctx.Log);
                await InstallUnitAsync(SourceTemplates.RunnerUnitName, SourceTemplates.RunnerUnit(l), ctx.Log);
            }),
            new("Frontend (Next.js)", async ctx =>
            {
                await BuildFrontendAsync(l, ctx.Log);
                await InstallUnitAsync(SourceTemplates.NextUnitName, SourceTemplates.NextUnit(l), ctx.Log);
            }),
            new("MCP server", async ctx =>
            {
                await BuildMcpAsync(l, ctx.Log);
                Directory.CreateDirectory(SourceLayout.McpDataDir);
                Unix.Chmod(SourceLayout.McpDataDir, UnixFileMode.UserRead | UnixFileMode.UserWrite | UnixFileMode.UserExecute);
                await InstallUnitAsync(SourceTemplates.McpUnitName, SourceTemplates.McpUnit(l), ctx.Log);
            }) { Optional = true },
            new("Cron jobs", async ctx =>
            {
                await File.WriteAllTextAsync(SourceTemplates.CronFile, SourceTemplates.Cron(l));
                Unix.Chmod(SourceTemplates.CronFile, UnixFileMode.UserRead | UnixFileMode.UserWrite | UnixFileMode.GroupRead | UnixFileMode.OtherRead);
            }),
            new("Nginx", ctx => WriteNginxAsync(l, plan.CloudflareTunnel ? SourceSiteKind.CloudflareTunnel : SourceSiteKind.Http, plan.Domain, ctx.Log)),
        };

        if (plan.CloudflareTunnel)
        {
            steps.Add(new("Cloudflare Tunnel", async ctx =>
            {
                await CloudflareService.InstallCloudflaredAsync(ctx.Log);
                await CloudflareService.InstallServiceAsync(plan.TunnelToken!, ctx.Log);
                ctx.Note($"point the tunnel's public hostname at http://127.0.0.1:{SourceLayout.TunnelPort}");
            }));
        }
        else if (plan.Ssl)
        {
            steps.Add(new($"Certificate for {plan.Domain}", async ctx =>
            {
                if ((await CertificateService.ResolveAsync(plan.Domain!)).Count == 0)
                    throw new InstallerException($"{plan.Domain} does not resolve yet.", "Create the A/AAAA record, then add HTTPS from Certificates.");
                await CertificateService.EnsureCertbotAsync(WebServer.Nginx, ctx.Log);
                await CertificateService.IssueHttpAsync(plan.Domain!, plan.Email ?? $"admin@{plan.Domain}", ctx.Log);
                await WriteNginxAsync(l, SourceSiteKind.Https, plan.Domain, ctx.Log);
                sslIssued = true;
            }) { Optional = true });
            steps.Add(new("Automatic renewal", async ctx =>
            {
                if (!sslIssued) StepContext.Skip("no certificate");
                ctx.Note(await CertificateService.EnsureAutoRenewAsync(ctx.Log));
            }) { Optional = true });
        }

        steps.Add(new("Finish", async ctx =>
        {
            await FixPermissionsAsync(l);
            MarkSource();
            try { HostIntegrationService.InstallPanelCommand(ctx.Log); }
            catch (Exception ex) { ctx.Warn($"'featherpanel' shell command not installed: {ex.Message}"); }
        }));
        return steps;
    }

    public static List<InstallStep> UpdateSteps(SourcePlan plan, bool discardLocalChanges)
    {
        var l = Layout;
        return new List<InstallStep>
        {
            new("Resolve version", async ctx =>
            {
                await ResolveRefAsync(plan);
                ctx.Note($"{plan.RefType} {plan.Ref}");
            }),
            new($"Node.js {SourceLayout.NodeVersion} and pnpm", async ctx => ctx.Note(await EnsureNodeAsync(ctx.Log))),
            new("Update the source", ctx => UpdateRepoAsync(l, plan, discardLocalChanges, ctx.Log)),
            new("Backend dependencies and migrations", async ctx =>
            {
                await ComposerInstallAsync(l, ctx.Log);
                await FixPermissionsAsync(l);
                await MigrateAsync(l, ctx.Log);
                await RunAsWwwDataAsync("php app module ensure pma", l.PanelDir, ctx.Log, required: false);
            }),
            new("Redis password", ctx => ConfigureRedisAsync(l, ctx.Log)) { Optional = true },
            new("Backend (FrankenPHP)", async ctx =>
            {
                await SetupFrankenPhpAsync(l, ctx.Log);
                await MigrateNginxFromFpmAsync(ctx.Log);
                await FixPermissionsAsync(l);
                await StartBackendAsync(ctx.Log);
            }),
            new("Frontend (Next.js)", async ctx =>
            {
                await BuildFrontendAsync(l, ctx.Log);
                await InstallUnitAsync(SourceTemplates.NextUnitName, SourceTemplates.NextUnit(l), ctx.Log);
            }),
            new("Async runner", async ctx =>
            {
                await BuildRunnerAsync(l, ctx.Log);
                await InstallUnitAsync(SourceTemplates.RunnerUnitName, SourceTemplates.RunnerUnit(l), ctx.Log);
            }),
            new("MCP server", async ctx =>
            {
                await BuildMcpAsync(l, ctx.Log);
                Directory.CreateDirectory(SourceLayout.McpDataDir);
                await InstallUnitAsync(SourceTemplates.McpUnitName, SourceTemplates.McpUnit(l), ctx.Log);
            }) { Optional = true },
            new("Nginx", async ctx =>
            {
                await PatchNginxAsync(ctx.Log);
                await ReverseProxyService.EnsureNginxProxyBuffersAsync(ctx.Log);
            }) { Optional = true },
            new("Finish", async _ =>
            {
                await FixPermissionsAsync(l);
                MarkSource();
            }),
        };
    }

    public static List<InstallStep> RemoveSteps(bool removeFiles) => new()
    {
        new("Stop and remove services", async ctx =>
        {
            foreach (var unit in new[] { SourceTemplates.NextUnitName, SourceTemplates.McpUnitName, SourceTemplates.RunnerUnitName, SourceTemplates.BackendUnitName })
            {
                await Shell.RunAsync("systemctl", new[] { "disable", "--now", unit }, ctx.Log);
                DeleteIfExists(SourceTemplates.UnitPath(unit));
            }
            DeleteIfExists(SourceTemplates.BackendEnvFile);
            DeleteIfExists(SourceTemplates.PhpZtsIni);
            await Shell.RunAsync("systemctl", new[] { "daemon-reload" }, ctx.Log);
        }),
        new("Remove the nginx site", async ctx =>
        {
            DeleteIfExists(SourceTemplates.NginxSiteEnabled);
            DeleteIfExists(SourceTemplates.NginxSiteAvailable);
            if (Shell.CommandExists("nginx") && (await Shell.RunAsync("nginx", new[] { "-t" }, ctx.Log)).Ok)
                await Shell.RunAsync("systemctl", new[] { "reload", "nginx" }, ctx.Log);
        }),
        new("Remove cron jobs", _ =>
        {
            DeleteIfExists(SourceTemplates.CronFile);
            return Task.CompletedTask;
        }),
        new(removeFiles ? "Delete panel files" : "Keep panel files", ctx =>
        {
            if (removeFiles)
            {
                Directory.Delete(InstallerPaths.PanelRoot, recursive: true);
                if (Directory.Exists(SourceLayout.McpDataDir)) Directory.Delete(SourceLayout.McpDataDir, recursive: true);
            }
            else
            {
                DeleteIfExists(InstallerPaths.InstallModeFile);
                DeleteIfExists(InstallerPaths.InstalledMarker);
                ctx.Note($"files kept in {InstallerPaths.PanelRoot}; the database was not touched");
            }
            return Task.CompletedTask;
        }),
    };

    // ---- prerequisites ------------------------------------------------------------------------

    private static string Codename(Action<string> log)
    {
        var line = File.ReadLines("/etc/os-release").FirstOrDefault(l => l.StartsWith("VERSION_CODENAME="));
        var codename = line?.Split('=', 2)[1].Trim('"');
        if (string.IsNullOrEmpty(codename)) throw new InstallerException("Could not read VERSION_CODENAME from /etc/os-release.");
        log($"Distribution codename: {codename}");
        return codename;
    }

    private static async Task AddKeyedRepoAsync(string keyUrl, string keyring, string listFile, string line, Action<string> log)
    {
        if (!File.Exists(keyring))
        {
            var key = await Shell.BashAsync($"curl -fsSL '{keyUrl}' | gpg --batch --yes --dearmor -o '{keyring}'", log);
            if (!key.Ok) throw new InstallerException($"Could not import the APT key from {keyUrl}.");
        }
        if (!File.Exists(listFile) || !(await File.ReadAllTextAsync(listFile)).Contains(line))
            await File.WriteAllTextAsync(listFile, line + "\n");
    }

    public static async Task InstallSystemPackagesAsync(SystemInfo sys, Action<string> log)
    {
        if (!Apt.Available) throw new InstallerException("Source installs need apt (Debian or Ubuntu).");
        if (sys.OsId is not ("debian" or "ubuntu" or "ubuntu-server"))
            throw new InstallerException($"Source installs support Debian and Ubuntu, not {sys.OsPrettyName}.", "Use the Docker install instead.");

        await Apt.UpdateAsync(log);
        await Apt.EnsureAsync(new[] { "curl", "ca-certificates", "gnupg", "lsb-release", "apt-transport-https" }, log);
        var codename = Codename(log);

        if (sys.OsId == "debian")
        {
            await AddKeyedRepoAsync("https://packages.sury.org/php/apt.gpg", "/usr/share/keyrings/sury-php.gpg",
                "/etc/apt/sources.list.d/sury-php.list",
                $"deb [signed-by=/usr/share/keyrings/sury-php.gpg] https://packages.sury.org/php/ {codename} main", log);
        }
        else if (!(await Shell.BashAsync("grep -rqs 'ondrej/php' /etc/apt/sources.list /etc/apt/sources.list.d")).Ok)
        {
            await Apt.EnsureAsync(new[] { "software-properties-common" }, log);
            var ppa = await Shell.RunAsync("add-apt-repository", new[] { "-y", "ppa:ondrej/php" }, log,
                new Dictionary<string, string> { ["LC_ALL"] = "C.UTF-8" });
            if (!ppa.Ok) throw new InstallerException("Could not add the ondrej/php PPA.");
        }

        await AddKeyedRepoAsync("https://packages.redis.io/gpg", "/usr/share/keyrings/redis-archive-keyring.gpg",
            "/etc/apt/sources.list.d/redis.list",
            $"deb [signed-by=/usr/share/keyrings/redis-archive-keyring.gpg] https://packages.redis.io/deb {codename} main", log);

        if (!File.Exists("/etc/apt/sources.list.d/mariadb.list") && !File.Exists("/etc/apt/sources.list.d/mariadb.sources"))
        {
            var r = await Shell.BashAsync("curl -LsS https://r.mariadb.com/downloads/mariadb_repo_setup | bash", log);
            if (!r.Ok) throw new InstallerException("Could not add the MariaDB repository.");
        }

        await Apt.UpdateAsync(log);
        await Apt.EnsureAsync(PhpExtensions.Select(e => $"php{SourceLayout.PhpVersion}-{e}")
            .Concat(new[]
            {
                "mariadb-server", "redis-server", "nginx", "git", "tar", "unzip", "zip", "make", "openssl",
                "build-essential", "pkg-config", "libssl-dev",
            }), log);

        if (!Shell.CommandExists("composer"))
        {
            var r = await Shell.BashAsync("curl -sS https://getcomposer.org/installer | php -- --install-dir=/usr/local/bin --filename=composer", log);
            if (!r.Ok) throw new InstallerException("Could not install Composer.");
        }
        await Shell.RunAsync("systemctl", new[] { "enable", "--now", "mariadb", "redis-server" }, log);
    }

    private static Dictionary<string, string> RootEnv(IReadOnlyDictionary<string, string>? extra = null)
    {
        var env = new Dictionary<string, string>
        {
            ["HOME"] = "/root",
            ["NVM_DIR"] = SourceLayout.NvmDir,
            ["PATH"] = "/root/.cargo/bin:/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin",
            ["CI"] = "true",
        };
        if (extra != null) foreach (var (k, v) in extra) env[k] = v;
        return env;
    }

    private static string Quote(string s) => "'" + s.Replace("'", "'\\''") + "'";

    /// <summary>Runs a command with nvm's Node 24 on PATH.</summary>
    private static async Task NodeAsync(string command, string cwd, Action<string> log, string what)
    {
        var script = $". \"$NVM_DIR/nvm.sh\" && nvm use --silent {SourceLayout.NodeVersion} >/dev/null && cd {Quote(cwd)} && {command}";
        var r = await Shell.RunAsync("bash", new[] { "-c", script }, log, RootEnv());
        if (!r.Ok) throw new InstallerException($"{what} failed.", $"See {InstallLog.Path}");
    }

    public static async Task<string> EnsureNodeAsync(Action<string> log)
    {
        if (!File.Exists($"{SourceLayout.NvmDir}/nvm.sh"))
        {
            var r = await Shell.BashAsync($"curl -fsSL https://raw.githubusercontent.com/nvm-sh/nvm/{NvmVersion}/install.sh | PROFILE=/dev/null bash", log, RootEnv());
            if (!r.Ok) throw new InstallerException("Could not install nvm.");
        }
        var v = SourceLayout.NodeVersion;
        var script = $". \"$NVM_DIR/nvm.sh\" && nvm install {v} && nvm alias default {v} && nvm use --silent {v} && " +
                     $"{{ pnpm -v 2>/dev/null | grep -q '^{SourceLayout.PnpmVersion}\\.' || npm install -g pnpm@{SourceLayout.PnpmVersion}; }} && echo \"node $(node -v), pnpm $(pnpm -v)\"";
        var res = await Shell.RunAsync("bash", new[] { "-c", script }, log, RootEnv());
        if (!res.Ok) throw new InstallerException($"Could not install Node.js {v} and pnpm.");
        return res.Output.Split('\n', StringSplitOptions.RemoveEmptyEntries).LastOrDefault()?.Trim() ?? "";
    }

    private static string? CargoPath() =>
        File.Exists("/root/.cargo/bin/cargo") ? "/root/.cargo/bin/cargo" : Shell.CommandExists("cargo") ? "cargo" : null;

    public static async Task EnsureRustAsync(Action<string> log)
    {
        if (CargoPath() == null)
        {
            var r = await Shell.BashAsync("curl --proto '=https' --tlsv1.2 -sSf https://sh.rustup.rs | sh -s -- -y --profile minimal", log, RootEnv());
            if (!r.Ok) throw new InstallerException("Could not install the Rust toolchain.");
        }
        var check = await Shell.RunAsync(CargoPath()!, new[] { "--version" }, log, RootEnv());
        if (!check.Ok && File.Exists("/root/.cargo/bin/rustup"))
        {
            log("Rust toolchain looks broken; reinstalling stable");
            await Shell.RunAsync("/root/.cargo/bin/rustup", new[] { "toolchain", "install", "stable" }, log, RootEnv());
            await Shell.RunAsync("/root/.cargo/bin/rustup", new[] { "default", "stable" }, log, RootEnv());
        }
    }

    // ---- source tree --------------------------------------------------------------------------

    private static async Task GitAsync(string dir, Action<string> log, params string[] args)
    {
        var r = await Shell.RunAsync("git", new[] { "-c", $"safe.directory={dir}", "-C", dir }.Concat(args), log);
        if (!r.Ok) throw new InstallerException($"git {string.Join(' ', args)} failed.", $"See {InstallLog.Path}");
    }

    /// <summary>
    /// Clones the panel, or checks it out in place when the folder already holds files (install.log,
    /// .install_mode, backups): never deletes the folder.
    /// </summary>
    public static async Task SyncRepoAsync(SourceLayout l, SourcePlan plan, Action<string> log)
    {
        var dir = l.PanelDir;
        if (!Directory.Exists(Path.Combine(dir, ".git")))
        {
            Directory.CreateDirectory(dir);
            await GitAsync(dir, log, "init", "-q");
            await GitAsync(dir, log, "remote", "add", "origin", Repo);
        }
        if (plan.RefType == "tag")
        {
            await GitAsync(dir, log, "fetch", "--tags", "--force", "origin");
            await GitAsync(dir, log, "checkout", "-f", $"tags/{plan.Ref}");
        }
        else
        {
            await GitAsync(dir, log, "fetch", "origin", plan.Ref);
            await GitAsync(dir, log, "checkout", "-f", "-B", plan.Ref, $"origin/{plan.Ref}");
            await GitAsync(dir, log, "branch", $"--set-upstream-to=origin/{plan.Ref}", plan.Ref);
        }
        if (!File.Exists(Path.Combine(l.BackendDir, "composer.json")))
            throw new InstallerException($"{l.BackendDir}/composer.json is missing after checkout.");
    }

    public static async Task<IReadOnlyList<string>> LocalChangesAsync()
    {
        var dir = InstallerPaths.PanelRoot;
        var r = await Shell.RunAsync("git", new[] { "-c", $"safe.directory={dir}", "-C", dir, "status", "--porcelain" });
        return r.Output.Split('\n', StringSplitOptions.RemoveEmptyEntries);
    }

    public static async Task UpdateRepoAsync(SourceLayout l, SourcePlan plan, bool discardLocalChanges, Action<string> log)
    {
        if (!Directory.Exists(Path.Combine(l.PanelDir, ".git")))
            throw new InstallerException($"{l.PanelDir} is not a git checkout.");
        var changes = await LocalChangesAsync();
        if (changes.Count > 0 && !discardLocalChanges)
            throw new InstallerException("The panel folder has local changes.", "Commit or stash them, or allow the update to discard them.");

        // Installed tools can be tracked paths; keep a copy across reset/clean.
        var keep = new[] { "backend/public/pma", "backend/public/webmail" }
            .Select(p => Path.Combine(l.PanelDir, p))
            .Where(p => File.Exists(Path.Combine(p, "index.php")))
            .ToDictionary(p => p, p => Path.Combine(Path.GetTempPath(), $"featherpanel-keep-{Guid.NewGuid():N}"));
        foreach (var (src, tmp) in keep)
        {
            Directory.CreateDirectory(tmp);
            await Shell.RunAsync("cp", new[] { "-a", src + "/.", tmp + "/" }, log);
        }

        var clean = new List<string> { "clean", "-fd" };
        foreach (var k in KeepOnClean) clean.AddRange(new[] { "-e", k });

        await GitAsync(l.PanelDir, log, "fetch", "--all", "--prune");
        if (plan.RefType == "tag")
        {
            await GitAsync(l.PanelDir, log, "fetch", "--tags", "--force", "origin");
            await GitAsync(l.PanelDir, log, "checkout", "-f", $"tags/{plan.Ref}");
        }
        else
        {
            await GitAsync(l.PanelDir, log, "checkout", "-f", "-B", plan.Ref, $"origin/{plan.Ref}");
            await GitAsync(l.PanelDir, log, "reset", "--hard", $"origin/{plan.Ref}");
        }
        await GitAsync(l.PanelDir, log, clean.ToArray());

        foreach (var (src, tmp) in keep)
        {
            if (!File.Exists(Path.Combine(src, "index.php")))
            {
                Directory.CreateDirectory(src);
                await Shell.RunAsync("cp", new[] { "-a", tmp + "/.", src + "/" }, log);
            }
            if (Directory.Exists(tmp)) Directory.Delete(tmp, true);
        }
    }

    /// <summary>www-data owns what the panel writes; the rest stays readable.</summary>
    public static async Task FixPermissionsAsync(SourceLayout l)
    {
        foreach (var d in new[] { "storage/logs", "storage/caches", "storage/config", "public/attachments", "public/addons", "public/components" })
            Directory.CreateDirectory(Path.Combine(l.BackendDir, d));
        // .install_mode, install.log and .git stay root-owned; everything else in the checkout is www-data's.
        var script =
            $"chown -R www-data:www-data {Quote(l.PanelDir)}/* && " +
            $"chmod -R u+rwX,g+rwX,o-rwx {Quote(l.BackendDir + "/storage")}";
        var r = await Shell.BashAsync(script);
        if (!r.Ok) throw new InstallerException("Could not set file permissions on the panel folder.");
    }

    private static async Task RunAsWwwDataAsync(string command, string cwd, Action<string> log, bool required = true)
    {
        var r = await Shell.RunAsync("runuser", new[] { "-u", "www-data", "--", "bash", "-c", $"cd {Quote(cwd)} && {command}" }, log);
        if (!r.Ok && required) throw new InstallerException($"{command} failed.", $"See {InstallLog.Path}");
    }

    public static async Task ComposerInstallAsync(SourceLayout l, Action<string> log)
    {
        var r = await Shell.RunAsync("composer", new[] { "install", "--no-interaction", "--prefer-dist", "--optimize-autoloader", "--working-dir", l.BackendDir },
            log, RootEnv(new Dictionary<string, string> { ["COMPOSER_ALLOW_SUPERUSER"] = "1" }));
        if (!r.Ok) throw new InstallerException("composer install failed.", $"See {InstallLog.Path}");
    }

    public static Task MigrateAsync(SourceLayout l, Action<string> log) => RunAsWwwDataAsync("php app migrate", l.PanelDir, log);

    // ---- database, redis, .env ----------------------------------------------------------------

    private static string RandomHex(int bytes) => Convert.ToHexString(RandomNumberGenerator.GetBytes(bytes)).ToLowerInvariant();

    private static string? PanelEnv(SourceLayout l, string key) => EnvFile.Get(key, l.EnvFile);

    public static async Task ConfigureDatabaseAsync(SourceLayout l, Action<string> log)
    {
        var password = PanelEnv(l, "DATABASE_PASSWORD");
        if (string.IsNullOrEmpty(password) || password == "change-me") password = RandomHex(24);
        const string db = "featherpanel", user = "featherpanel", host = "127.0.0.1";
        var sql = $"""
            CREATE DATABASE IF NOT EXISTS `{db}`;
            CREATE USER IF NOT EXISTS '{user}'@'{host}' IDENTIFIED BY '{password.Replace("'", "''")}';
            ALTER USER '{user}'@'{host}' IDENTIFIED BY '{password.Replace("'", "''")}';
            GRANT ALL PRIVILEGES ON `{db}`.* TO '{user}'@'{host}';
            FLUSH PRIVILEGES;
            """;
        var r = await Shell.RunAsync("mariadb", new[] { "-uroot" }, log, stdin: sql);
        if (!r.Ok) throw new InstallerException("Could not create the panel database.", "Root must be able to log in to MariaDB through its unix socket.");
        var check = await Shell.RunAsync("mariadb", new[] { $"-h{host}", "-P3306", $"-u{user}", db, "-e", "SELECT 1;" }, log,
            new Dictionary<string, string> { ["MYSQL_PWD"] = password });
        if (!check.Ok) throw new InstallerException("The new database user cannot log in.");
        EnvFile.Set(new Dictionary<string, string?>
        {
            ["DATABASE_HOST"] = host, ["DATABASE_PORT"] = "3306", ["DATABASE_USER"] = user,
            ["DATABASE_PASSWORD"] = password, ["DATABASE_DATABASE"] = db,
        }, l.EnvFile);
    }

    /// <summary>
    /// The panel and the runner authenticate with REDIS_PASSWORD, so the local redis-server must require it.
    /// (The bash installer wrote a fixed password to .env but never configured Redis with it.)
    /// </summary>
    public static async Task ConfigureRedisAsync(SourceLayout l, Action<string> log)
    {
        const string conf = "/etc/redis/redis.conf";
        var host = PanelEnv(l, "REDIS_HOST") ?? "127.0.0.1";
        if (host is not ("127.0.0.1" or "localhost"))
        {
            log($"REDIS_HOST={host} is not local; leaving redis-server alone");
            return;
        }
        if (!File.Exists(conf)) throw new InstallerException($"{conf} not found; is redis-server installed?");
        var text = await File.ReadAllTextAsync(conf);
        var password = PanelEnv(l, "REDIS_PASSWORD") ?? SourceTemplates.ReadRequirePass(text) ?? RandomHex(24);
        if (SourceTemplates.ReadRequirePass(text) != password)
        {
            File.Copy(conf, conf + ".bak.featherpanel", overwrite: true);
            await File.WriteAllTextAsync(conf, SourceTemplates.SetRequirePass(text, password));
            await Shell.RunAsync("systemctl", new[] { "restart", "redis-server" }, log);
        }
        EnvFile.Set(new Dictionary<string, string?> { ["REDIS_HOST"] = host, ["REDIS_PASSWORD"] = password }, l.EnvFile);
        for (var i = 0; i < 10; i++)
        {
            var ping = await Shell.RunAsync("redis-cli", new[] { "-h", "127.0.0.1", "ping" }, null,
                new Dictionary<string, string> { ["REDISCLI_AUTH"] = password });
            if (ping.Output.Trim() == "PONG") return;
            await Task.Delay(1000);
        }
        throw new InstallerException("redis-server does not accept the panel's password.", $"Check requirepass in {conf}.");
    }

    /// <summary>Keys the panel needs; existing values (encryption key above all) are never replaced.</summary>
    public static void WritePanelEnv(SourceLayout l)
    {
        string Keep(string key, Func<string> make) => PanelEnv(l, key) ?? make();
        EnvFile.Set(new Dictionary<string, string?>
        {
            ["DATABASE_ENCRYPTION"] = "xchacha20",
            // sodium_crypto_secretbox_keygen() is 32 random bytes.
            ["DATABASE_ENCRYPTION_KEY"] = Keep("DATABASE_ENCRYPTION_KEY", () => Convert.ToBase64String(RandomNumberGenerator.GetBytes(32))),
            ["MERCURE_SUBSCRIBER_JWT_KEY"] = Keep("MERCURE_SUBSCRIBER_JWT_KEY", () => Convert.ToBase64String(RandomNumberGenerator.GetBytes(32))),
            ["MERCURE_PUBLISHER_JWT_KEY"] = Keep("MERCURE_PUBLISHER_JWT_KEY", () => Convert.ToBase64String(RandomNumberGenerator.GetBytes(32))),
        }, l.EnvFile);
    }

    // ---- FrankenPHP backend ------------------------------------------------------------------

    public static async Task SetupFrankenPhpAsync(SourceLayout l, Action<string> log)
    {
        if (!File.Exists(Path.Combine(l.BackendDir, "Caddyfile")) || !File.Exists(Path.Combine(l.BackendDir, "caddy/frankenphp-env.sh")))
            throw new InstallerException("backend/Caddyfile or backend/caddy/frankenphp-env.sh is missing: this panel version predates FrankenPHP.");

        var series = SourceLayout.PhpZtsSeries;
        var keyring = $"/etc/apt/keyrings/static-php{series}.asc";
        Directory.CreateDirectory("/etc/apt/keyrings");
        if (!File.Exists(keyring) || new FileInfo(keyring).Length == 0)
        {
            var r = await Shell.RunAsync("curl", new[] { "-fsSL", "-o", keyring, $"https://pkg.henderkes.com/api/packages/{series}/debian/repository.key" }, log);
            if (!r.Ok) throw new InstallerException("Could not download the FrankenPHP repository key (pkg.henderkes.com unreachable?).");
        }
        var list = $"/etc/apt/sources.list.d/static-php{series}.list";
        var line = $"deb [signed-by={keyring}] https://pkg.henderkes.com/api/packages/{series}/debian php-zts main";
        if (!File.Exists(list) || !(await File.ReadAllTextAsync(list)).Contains(line)) await File.WriteAllTextAsync(list, line + "\n");
        await Apt.UpdateAsync(log);
        await Apt.EnsureAsync(new[] { "frankenphp", "php-zts-cli" }.Concat(FrankenRequired.Select(e => $"php-zts-{e}")), log);
        var missing = new List<string>();
        foreach (var ext in FrankenOptional)
        {
            try { await Apt.EnsureAsync(new[] { $"php-zts-{ext}" }, log); }
            catch (InstallerException) { missing.Add(ext); }
        }
        if (missing.Count > 0) log($"Optional PHP extensions not installed: {string.Join(", ", missing)}");

        // The package's own service wants :80/:443, which nginx owns here.
        await Shell.RunAsync("systemctl", new[] { "disable", "--now", "frankenphp.service" }, log);
        await Shell.RunAsync("systemctl", new[] { "mask", "frankenphp.service" }, log);

        Directory.CreateDirectory(Path.GetDirectoryName(SourceTemplates.PhpZtsIni)!);
        await File.WriteAllTextAsync(SourceTemplates.PhpZtsIni, SourceTemplates.PhpIni);
        Directory.CreateDirectory(Path.GetDirectoryName(SourceTemplates.BackendEnvFile)!);
        if (!File.Exists(SourceTemplates.BackendEnvFile))
        {
            await File.WriteAllTextAsync(SourceTemplates.BackendEnvFile, SourceTemplates.BackendEnv(l));
            Unix.Chmod(SourceTemplates.BackendEnvFile, UnixFileMode.UserRead | UnixFileMode.UserWrite | UnixFileMode.GroupRead);
        }
        foreach (var d in new[] { "storage/caches/caddy", "storage/caches/runtime", "storage/caches/routes", "storage/logs" })
            Directory.CreateDirectory(Path.Combine(l.BackendDir, d));
        await WriteUnitAsync(SourceTemplates.BackendUnitName, SourceTemplates.BackendUnit(l), log);
    }

    public static async Task StartBackendAsync(Action<string> log)
    {
        await Shell.RunAsync("systemctl", new[] { "enable", SourceTemplates.BackendUnitName }, log);
        await Shell.RunAsync("systemctl", new[] { "restart", SourceTemplates.BackendUnitName }, log);
        using var http = new HttpClient { Timeout = TimeSpan.FromSeconds(3) };
        for (var i = 0; i < 30; i++)
        {
            try
            {
                if ((await http.GetAsync($"http://127.0.0.1:{SourceLayout.BackendPort}/api/system/health")).IsSuccessStatusCode) return;
            }
            catch (HttpRequestException) { }
            catch (TaskCanceledException) { }
            await Task.Delay(1000);
        }
        await Shell.RunAsync("journalctl", new[] { "-u", SourceTemplates.BackendUnitName, "-n", "40", "--no-pager" }, log);
        throw new InstallerException($"The backend did not answer on 127.0.0.1:{SourceLayout.BackendPort}.", $"journalctl -u {SourceTemplates.BackendUnitName}");
    }

    // ---- runner, frontend, mcp ---------------------------------------------------------------

    public static async Task BuildRunnerAsync(SourceLayout l, Action<string> log)
    {
        var cargo = CargoPath() ?? throw new InstallerException("cargo not found; install the Rust toolchain first.");
        var r = await Shell.RunAsync(cargo, new[] { "build", "--release" }, log, RootEnv(), l.RunnerDir);
        if (!r.Ok || !File.Exists(Path.Combine(l.RunnerDir, "target/release/async-runner")))
            throw new InstallerException("Building the async runner failed.", $"See {InstallLog.Path}");
    }

    /// <summary>pnpm build runs the translation and error-code scans and lint, then next build + the swc helper fix.</summary>
    public static async Task BuildFrontendAsync(SourceLayout l, Action<string> log)
    {
        await NodeAsync("pnpm install --frozen-lockfile=false", l.FrontendDir, log, "pnpm install (frontend)");
        var heap = int.TryParse(InstallerOptions.Env("FEATHERPANEL_BUILD_HEAP_MB"), out var h) && h >= 1024 ? h : SourceLayout.DefaultBuildHeapMb;
        var meminfo = File.Exists("/proc/meminfo") ? await File.ReadAllTextAsync("/proc/meminfo") : "";
        if (SourceTemplates.LowMemoryWarning(SourceTemplates.MemoryPlusSwapMb(meminfo), heap) is { } warning)
        {
            log("WARNING: " + warning);
            InstallLog.Warn(warning);
        }
        await NodeAsync($"NODE_OPTIONS=--max-old-space-size={heap} pnpm build", l.FrontendDir, log, "pnpm build (frontend)");
        if (!File.Exists(Path.Combine(l.StandaloneDir, "server.js")))
            throw new InstallerException($"{l.StandaloneDir}/server.js is missing after the build.");
        // The standalone server only serves .next/static and public from next to itself (as in the Dockerfile).
        var script = $"rm -rf {Quote(l.StandaloneDir + "/.next/static")} {Quote(l.StandaloneDir + "/public")} && " +
                     $"mkdir -p {Quote(l.StandaloneDir + "/.next")} && " +
                     $"cp -a {Quote(l.FrontendDir + "/.next/static")} {Quote(l.StandaloneDir + "/.next/static")} && " +
                     $"cp -a {Quote(l.FrontendDir + "/public")} {Quote(l.StandaloneDir + "/public")}";
        if (!(await Shell.BashAsync(script, log)).Ok) throw new InstallerException("Copying the frontend assets into the standalone build failed.");
    }

    public static async Task BuildMcpAsync(SourceLayout l, Action<string> log)
    {
        if (!File.Exists(Path.Combine(l.McpDir, "package.json"))) StepContext.Skip("no mcp/ in this version");
        await NodeAsync("pnpm install --frozen-lockfile=false && pnpm build", l.McpDir, log, "Building the MCP server");
    }

    // ---- systemd, nginx -----------------------------------------------------------------------

    private static async Task WriteUnitAsync(string name, string content, Action<string> log)
    {
        await File.WriteAllTextAsync(SourceTemplates.UnitPath(name), content);
        await Shell.RunAsync("systemctl", new[] { "daemon-reload" }, log);
    }

    public static async Task InstallUnitAsync(string name, string content, Action<string> log)
    {
        await WriteUnitAsync(name, content, log);
        await Shell.RunAsync("systemctl", new[] { "enable", name }, log);
        var r = await Shell.RunAsync("systemctl", new[] { "restart", name }, log);
        if (!r.Ok) throw new InstallerException($"{name} did not start.", $"journalctl -u {name}");
    }

    private static async Task ApplyNginxAsync(string content, Action<string> log)
    {
        var previous = File.Exists(SourceTemplates.NginxSiteAvailable) ? await File.ReadAllTextAsync(SourceTemplates.NginxSiteAvailable) : null;
        Directory.CreateDirectory("/etc/nginx/sites-available");
        Directory.CreateDirectory("/etc/nginx/sites-enabled");
        await File.WriteAllTextAsync(SourceTemplates.NginxSiteAvailable, content);
        if (!File.Exists(SourceTemplates.NginxSiteEnabled) && new FileInfo(SourceTemplates.NginxSiteEnabled).LinkTarget == null)
            File.CreateSymbolicLink(SourceTemplates.NginxSiteEnabled, SourceTemplates.NginxSiteAvailable);
        if (!(await Shell.RunAsync("nginx", new[] { "-t" }, log)).Ok)
        {
            if (previous != null) await File.WriteAllTextAsync(SourceTemplates.NginxSiteAvailable, previous);
            else DeleteIfExists(SourceTemplates.NginxSiteEnabled);
            throw new InstallerException("nginx rejected the panel site; the previous one was restored.", "Run 'nginx -t' to see why.");
        }
        var verb = await Shell.ServiceActiveAsync("nginx") ? "reload" : "restart";
        await Shell.RunAsync("systemctl", new[] { "enable", "nginx" }, log);
        var r = await Shell.RunAsync("systemctl", new[] { verb, "nginx" }, log);
        if (!r.Ok) throw new InstallerException($"systemctl {verb} nginx failed.");
    }

    public static async Task WriteNginxAsync(SourceLayout l, SourceSiteKind kind, string? domain, Action<string> log)
    {
        DeleteIfExists("/etc/nginx/sites-enabled/default");
        await ApplyNginxAsync(SourceTemplates.NginxSite(l, kind, domain), log);
    }

    /// <summary>Adds what older sites lack (Mercure, webmail, VNC console, MCP) without touching the rest.</summary>
    public static async Task PatchNginxAsync(Action<string> log)
    {
        if (!File.Exists(SourceTemplates.NginxSiteAvailable))
        {
            log($"{SourceTemplates.NginxSiteAvailable} not found; skipping");
            return;
        }
        var text = await File.ReadAllTextAsync(SourceTemplates.NginxSiteAvailable);
        var patched = SourceTemplates.EnsureLocations(text);
        if (patched == text) return;
        File.Copy(SourceTemplates.NginxSiteAvailable, SourceTemplates.NginxSiteAvailable + ".bak.feathercli", overwrite: true);
        await ApplyNginxAsync(patched, log);
        log("Added the missing panel locations to the nginx site");
    }

    /// <summary>Old source installs served PHP through an nginx php-fpm block on :8721, which FrankenPHP now owns.</summary>
    private static async Task MigrateNginxFromFpmAsync(Action<string> log)
    {
        if (!File.Exists(SourceTemplates.NginxSiteAvailable)) return;
        var text = await File.ReadAllTextAsync(SourceTemplates.NginxSiteAvailable);
        if (!SourceTemplates.HasFpmBackend(text)) return;
        File.Copy(SourceTemplates.NginxSiteAvailable, SourceTemplates.NginxSiteAvailable + ".pre-frankenphp.bak", overwrite: true);
        await ApplyNginxAsync(SourceTemplates.StripFpmBackend(text), log);
        // nginx must release the port before FrankenPHP binds it.
        await Shell.RunAsync("systemctl", new[] { "restart", "nginx" }, log);
        log("Moved the backend from php-fpm to FrankenPHP; disable php-fpm if nothing else needs it");
    }

    /// <summary>File.Delete throws when the folder is missing; uninstall must work on partial installs.</summary>
    private static void DeleteIfExists(string path)
    {
        var info = new FileInfo(path);
        if (info.Exists || info.LinkTarget != null) info.Delete();
    }

    // ---- mode marker --------------------------------------------------------------------------

    public static void MarkSource()
    {
        Directory.CreateDirectory(InstallerPaths.PanelRoot);
        File.WriteAllText(InstallerPaths.InstallModeFile, "source\n");
    }

    public static string Mode()
    {
        if (File.Exists(InstallerPaths.InstallModeFile)) return File.ReadAllText(InstallerPaths.InstallModeFile).Trim().ToLowerInvariant();
        return File.Exists(InstallerPaths.ComposeFile) ? "docker" : "unknown";
    }
}
