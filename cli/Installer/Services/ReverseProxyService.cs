using System.Text.RegularExpressions;
using FeatherCli.Installer.Core;
using FeatherCli.Installer.Platform;

namespace FeatherCli.Installer.Services;

/// <summary>Writes the nginx / apache site for the panel from the templates in .github/docker.</summary>
public static class ReverseProxyService
{
    private static readonly string[] NginxSiteCandidates =
    {
        "/etc/nginx/sites-available/featherpanel", "/etc/nginx/sites-available/featherpanel.conf",
        "/etc/nginx/sites-available/FeatherPanel.conf", "/etc/nginx/sites-enabled/featherpanel",
        "/etc/nginx/sites-enabled/featherpanel.conf", "/etc/nginx/sites-enabled/FeatherPanel.conf",
    };

    /// <param name="certDir">Directory holding fullchain.pem/privkey.pem. Null means /etc/letsencrypt/live/&lt;domain&gt;.</param>
    public static async Task<string> RenderAsync(WebServer server, bool ssl, string domain, int panelPort, string? certDir, Action<string> log)
    {
        var relative = $".github/docker/{(ssl ? "ssl" : "plaintext")}/{(server == WebServer.Nginx ? "nginx.conf" : "apache2.conf")}";
        var local = Path.Combine(InstallerPaths.PanelRoot, relative);
        string template;
        if (File.Exists(local))
        {
            log($"Using local template {local}");
            template = await File.ReadAllTextAsync(local);
        }
        else
        {
            var url = $"{InstallerPaths.RawGitHub}/main/{relative}";
            log($"Downloading template {url}");
            using var http = new HttpClient { Timeout = TimeSpan.FromSeconds(30) };
            template = await http.GetStringAsync(url);
        }

        var rendered = template.Replace("your-domain.com", domain);
        if (certDir != null)
            rendered = rendered.Replace($"/etc/letsencrypt/live/{domain}", certDir.TrimEnd('/'));
        // Templates hardcode the default port; honour PANEL_PORT.
        rendered = Regex.Replace(rendered, @"(127\.0\.0\.1|localhost):4831\b", $"$1:{panelPort}");

        if (!File.Exists("/proc/net/if_inet6"))
        {
            rendered = string.Join('\n', rendered.Split('\n').Where(l => !Regex.IsMatch(l, @"listen\s*\[::\]")));
            log("No IPv6 on this host: removed [::] listen lines");
        }

        if (Regex.IsMatch(rendered, @"server_name\s*;|/etc/letsencrypt/live//"))
            throw new InstallerException("Rendered proxy config still has an empty domain.");
        return rendered;
    }

    public static async Task SetupNginxAsync(string domain, bool ssl, int panelPort, string? certDir, Action<string> log)
    {
        await Apt.EnsureAsync(new[] { "nginx" }, log);
        await Shell.RunAsync("systemctl", new[] { "enable", "nginx" }, log);

        Directory.CreateDirectory("/etc/nginx/sites-available");
        Directory.CreateDirectory("/etc/nginx/sites-enabled");

        var config = await RenderAsync(WebServer.Nginx, ssl, domain, panelPort, certDir, log);
        var previous = File.Exists(InstallerPaths.NginxSite) ? await File.ReadAllTextAsync(InstallerPaths.NginxSite) : null;
        await File.WriteAllTextAsync(InstallerPaths.NginxSite, config);

        if (File.Exists(InstallerPaths.NginxSiteEnabled) || new FileInfo(InstallerPaths.NginxSiteEnabled).LinkTarget != null)
            File.Delete(InstallerPaths.NginxSiteEnabled);
        File.CreateSymbolicLink(InstallerPaths.NginxSiteEnabled, InstallerPaths.NginxSite);

        const string legacy = "/etc/nginx/sites-enabled/featherpanel.conf";
        var legacyInfo = new FileInfo(legacy);
        if (legacyInfo.Exists || legacyInfo.LinkTarget != null)
        {
            if (legacyInfo.LinkTarget != null) File.Delete(legacy);
            else File.Move(legacy, $"{legacy}.bak.{DateTime.Now:yyyyMMddHHmmss}");
            log("Disabled legacy featherpanel.conf site to avoid duplicate server blocks");
        }

        await EnsureNginxProxyBuffersAsync(log);

        var test = await Shell.RunAsync("nginx", new[] { "-t" }, log);
        if (!test.Ok)
        {
            if (previous != null) await File.WriteAllTextAsync(InstallerPaths.NginxSite, previous);
            throw new InstallerException("nginx rejected the new configuration; the previous site was restored.",
                "Run 'nginx -t' to see which file is wrong.");
        }

        var verb = await Shell.ServiceActiveAsync("nginx") ? "reload" : "start";
        var r = await Shell.RunAsync("systemctl", new[] { verb, "nginx" }, log);
        if (!r.Ok) throw new InstallerException($"systemctl {verb} nginx failed.");
    }

    public static async Task SetupApacheAsync(string domain, bool ssl, int panelPort, string? certDir, Action<string> log)
    {
        await Apt.EnsureAsync(new[] { "apache2" }, log);
        await Shell.RunAsync("systemctl", new[] { "enable", "apache2" }, log);
        await Shell.RunAsync("a2enmod", new[] { "ssl", "proxy", "proxy_http", "proxy_wstunnel", "rewrite", "headers" }, log);

        Directory.CreateDirectory("/etc/apache2/sites-available");
        var config = await RenderAsync(WebServer.Apache, ssl, domain, panelPort, certDir, log);
        var previous = File.Exists(InstallerPaths.ApacheSite) ? await File.ReadAllTextAsync(InstallerPaths.ApacheSite) : null;
        await File.WriteAllTextAsync(InstallerPaths.ApacheSite, config);
        await Shell.RunAsync("a2ensite", new[] { "featherpanel" }, log);

        var test = await Shell.RunAsync("apache2ctl", new[] { "configtest" }, log);
        if (!test.Ok)
        {
            if (previous != null) await File.WriteAllTextAsync(InstallerPaths.ApacheSite, previous);
            throw new InstallerException("Apache rejected the new configuration; the previous site was restored.",
                "Run 'apache2ctl configtest' to see the error.");
        }

        var verb = await Shell.ServiceActiveAsync("apache2") ? "reload" : "start";
        var r = await Shell.RunAsync("systemctl", new[] { verb, "apache2" }, log);
        if (!r.Ok) throw new InstallerException($"systemctl {verb} apache2 failed.");
    }

    /// <summary>
    /// Next.js sends large Link preload headers; nginx's default buffers turn those into 502s.
    /// Older site files predate the fix, so patch them in place (port of ensure_nginx_proxy_buffers).
    /// </summary>
    public static async Task EnsureNginxProxyBuffersAsync(Action<string> log)
    {
        var site = NginxSiteCandidates.Select(c => new FileInfo(c))
            .Where(f => f.Exists)
            .Select(f => f.ResolveLinkTarget(true)?.FullName ?? f.FullName)
            .FirstOrDefault();
        if (site == null || !File.Exists(site)) return;

        var text = await File.ReadAllTextAsync(site);
        if (Regex.IsMatch(text, @"\sproxy_buffer_size\s+")) return;

        var lines = text.Split('\n').ToList();
        var anchor = lines.FindIndex(l => Regex.IsMatch(l, @"proxy_pass\s+http://(127\.0\.0\.1|localhost)(:\d+)?/?")
                                          || Regex.IsMatch(l, @"proxy_buffering\s+off;"));
        if (anchor < 0) return;

        var indent = Regex.Match(lines[anchor], @"^\s*").Value;
        if (indent.Length == 0) indent = "        ";
        lines.InsertRange(anchor, new[]
        {
            $"{indent}# Next.js Link preload headers exceed default upstream header buffer",
            $"{indent}proxy_buffer_size 128k;",
            $"{indent}proxy_buffers 4 256k;",
            $"{indent}proxy_busy_buffers_size 256k;",
        });

        File.Copy(site, site + ".bak.pre-proxy-buffers", overwrite: true);
        await File.WriteAllTextAsync(site, string.Join('\n', lines));
        if ((await Shell.RunAsync("nginx", new[] { "-t" })).Ok)
        {
            log($"Added proxy buffer settings to {site}");
        }
        else
        {
            File.Move(site + ".bak.pre-proxy-buffers", site, overwrite: true);
            log("Proxy buffer patch failed validation; restored the previous site");
        }
    }

    /// <summary>Starts nginx after standalone certbot; disables a broken FeatherPanel site rather than leave nginx down.</summary>
    public static async Task RestartNginxSafelyAsync(Action<string> log)
    {
        if (!(await Shell.RunAsync("nginx", new[] { "-t" }, log)).Ok)
        {
            foreach (var site in new[] { "/etc/nginx/sites-enabled/featherpanel", "/etc/nginx/sites-enabled/featherpanel.conf", "/etc/nginx/sites-enabled/FeatherPanel.conf" })
            {
                if (!File.Exists(site) && new FileInfo(site).LinkTarget == null) continue;
                File.Move(site, $"{site}.bak.invalid.{DateTime.Now:yyyyMMddHHmmss}");
                log($"nginx config invalid: disabled {site} so nginx can start");
            }
        }
        await Shell.RunAsync("systemctl", new[] { "start", "nginx" }, log);
    }

    public static string? FindConfiguredDomain()
    {
        foreach (var file in NginxSiteCandidates.Append(InstallerPaths.ApacheSite))
        {
            if (!File.Exists(file)) continue;
            var m = Regex.Match(File.ReadAllText(file), @"(?:server_name|ServerName)\s+([^\s;]+)");
            if (m.Success && m.Groups[1].Value != "_") return m.Groups[1].Value;
        }
        return null;
    }
}
