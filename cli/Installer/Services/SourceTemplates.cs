using System.Text.RegularExpressions;

namespace FeatherCli.Installer.Services;

/// <summary>Where a source install lives and which local ports its services use.</summary>
public sealed record SourceLayout(string PanelDir)
{
    public string BackendDir => PanelDir + "/backend";
    public string FrontendDir => PanelDir + "/frontendv2";
    public string RunnerDir => PanelDir + "/runner";
    public string McpDir => PanelDir + "/mcp";
    public string EnvFile => BackendDir + "/storage/config/.env";
    public string StandaloneDir => FrontendDir + "/.next/standalone";

    public const int BackendPort = 8721;
    public const int NextPort = 3000;
    public const int McpPort = 3001;
    public const int VncProxyPort = 9100;
    public const int TunnelPort = 8080;

    public const string NodeVersion = "24";
    /// <summary>
    /// V8 heap for "next build". Node sizes its default limit from the machine's RAM, which is too small for
    /// this frontend on common VPS sizes (the build dies with "JavaScript heap out of memory").
    /// FEATHERPANEL_BUILD_HEAP_MB overrides it.
    /// </summary>
    public const int DefaultBuildHeapMb = 4096;
    public const string PnpmVersion = "12";
    public const string PhpVersion = "8.5";
    public const string PhpZtsSeries = "85";
    public const string NvmDir = "/root/.nvm";
    public const string McpDataDir = "/var/lib/featherpanel/mcp";
}

public enum SourceSiteKind { Http, Https, CloudflareTunnel }

/// <summary>
/// Files a source install writes (systemd units, nginx site, cron, php.ini). Pure string builders so they can be
/// tested; <see cref="SourcePanelService"/> writes them. Ported from installer/source/*.bash (now legacy).
/// </summary>
public static class SourceTemplates
{
    public const string ManagedBy = "Managed by FeatherCli (source install)";

    public const string NginxSiteAvailable = "/etc/nginx/sites-available/FeatherPanel.conf";
    public const string NginxSiteEnabled = "/etc/nginx/sites-enabled/FeatherPanel.conf";
    public const string CronFile = "/etc/cron.d/featherpanel";
    public const string BackendUnitName = "featherpanel-backend";
    public const string NextUnitName = "featherpanel-next";
    public const string RunnerUnitName = "featherpanel-async-runner";
    public const string McpUnitName = "featherpanel-mcp";
    public const string BackendEnvFile = "/etc/featherpanel/backend.env";
    public const string PhpZtsIni = "/etc/php-zts/conf.d/99-featherpanel.ini";

    public static string UnitPath(string name) => $"/etc/systemd/system/{name}.service";

    private static string NodeExec(string script) =>
        $"/bin/bash -c 'export NVM_DIR={SourceLayout.NvmDir} && . \"$NVM_DIR/nvm.sh\" && nvm use --silent {SourceLayout.NodeVersion} && exec node {script}'";

    /// <summary>Next.js standalone server (output: 'standalone'); "next start" does not serve that build.</summary>
    public static string NextUnit(SourceLayout l) => $"""
        # {ManagedBy}
        [Unit]
        Description=FeatherPanel Next.js Frontend
        After=network.target {BackendUnitName}.service

        [Service]
        Type=simple
        User=root
        Group=root
        WorkingDirectory={l.StandaloneDir}
        Environment=NODE_ENV=production
        Environment=PORT={SourceLayout.NextPort}
        Environment=HOSTNAME=127.0.0.1
        Environment=INTERNAL_API_URL=http://127.0.0.1:{SourceLayout.BackendPort}
        Environment=TRANSLATIONS_DIR={l.BackendDir}/public/translations
        ExecStart={NodeExec("server.js")}
        Restart=always
        RestartSec=5
        KillSignal=SIGINT
        TimeoutStopSec=30

        [Install]
        WantedBy=multi-user.target

        """;

    public static string McpUnit(SourceLayout l) => $"""
        # {ManagedBy}
        [Unit]
        Description=FeatherPanel MCP server
        After=network.target {BackendUnitName}.service

        [Service]
        Type=simple
        User=root
        Group=root
        WorkingDirectory={l.McpDir}
        Environment=NODE_ENV=production
        Environment=FEATHERPANEL_URL=http://127.0.0.1:{SourceLayout.BackendPort}
        Environment=MCP_HOST=127.0.0.1
        Environment=MCP_PORT={SourceLayout.McpPort}
        Environment=MCP_OAUTH_STORE_PATH={SourceLayout.McpDataDir}/oauth-store.json
        ExecStart={NodeExec("dist/index.js")}
        Restart=always
        RestartSec=5

        [Install]
        WantedBy=multi-user.target

        """;

    public static string RunnerUnit(SourceLayout l) => $"""
        # {ManagedBy}
        [Unit]
        Description=FeatherPanel Async Runner
        After=network.target mariadb.service redis-server.service

        [Service]
        Type=simple
        User=www-data
        Group=www-data
        WorkingDirectory={l.RunnerDir}
        Environment="RUST_LOG=info"
        Environment="LOG_DIR={l.BackendDir}/storage/logs"
        Environment="VNC_PROXY_LISTEN=127.0.0.1:{SourceLayout.VncProxyPort}"
        EnvironmentFile={l.EnvFile}
        ExecStart={l.RunnerDir}/target/release/async-runner
        Restart=always
        RestartSec=5

        [Install]
        WantedBy=multi-user.target

        """;

    /// <summary>FrankenPHP running backend/Caddyfile in worker mode with the Mercure hub.</summary>
    public static string BackendUnit(SourceLayout l) => $"""
        [Unit]
        Description=FeatherPanel backend (FrankenPHP worker mode + Mercure)
        Documentation=https://frankenphp.dev/docs/
        After=network-online.target mariadb.service redis-server.service
        Wants=network-online.target

        [Service]
        Type=notify
        User=www-data
        Group=www-data
        WorkingDirectory={l.BackendDir}
        EnvironmentFile={BackendEnvFile}
        Environment=XDG_DATA_HOME={l.BackendDir}/storage/caches/caddy
        Environment=XDG_CONFIG_HOME={l.BackendDir}/storage/caches/caddy
        # frankenphp-env.sh sizes the worker pools from the CPU count and enables Mercure.
        ExecStart=/bin/sh -c '. {l.BackendDir}/caddy/frankenphp-env.sh && exec /usr/bin/frankenphp run --config {l.BackendDir}/Caddyfile'
        # Caddy ignores SIGUSR1: reload through the admin API (re-reads the Caddyfile).
        ExecReload=/bin/sh -c '. {l.BackendDir}/caddy/frankenphp-env.sh && exec /usr/bin/frankenphp reload --config {l.BackendDir}/Caddyfile --force'
        Restart=on-failure
        RestartSec=3s
        TimeoutStopSec=30s
        LimitNOFILE=1048576

        [Install]
        WantedBy=multi-user.target

        """;

    /// <summary>Backend service settings. Written once; later runs keep the admin's edits.</summary>
    public static string BackendEnv(SourceLayout l) => $"""
        # FeatherPanel backend (FrankenPHP). Restart after editing:
        #   systemctl restart {BackendUnitName}
        # Every variable is documented at the top of {l.BackendDir}/Caddyfile and
        # {l.BackendDir}/caddy/php-worker.caddyfile.
        FEATHERPANEL_ROOT={l.BackendDir}
        SERVER_NAME=:{SourceLayout.BackendPort}
        # nginx on this host is the public entry point: only listen locally.
        FEATHERPANEL_BIND=127.0.0.1
        CADDY_ADMIN_ADDRESS=localhost:2019
        # Worker mode (app stays booted). false = classic mode (boot per request).
        FRANKENPHP_WORKER=true
        # Live updates through the built-in Mercure hub (auto | off).
        FEATHERPANEL_MERCURE=auto
        PHP_MEMORY_LIMIT=512M
        # Pool sizes default to the CPU count (2x workers, up to 4x under load):
        #FEATHERPANEL_WORKERS=
        #FEATHERPANEL_WORKER_MAX_THREADS=
        #FEATHERPANEL_SLOW_WORKERS=2
        #FEATHERPANEL_SLOW_MAX_THREADS=16
        #FRANKENPHP_MAX_THREADS=auto
        #FEATHERPANEL_ROUTE_CACHE=true

        """;

    public const string PhpIni = """
        ; Managed by the FeatherPanel installer.
        ; memory_limit for web requests is set in backend/Caddyfile (PHP_MEMORY_LIMIT).
        expose_php = Off
        session.upload_progress.enabled = Off
        upload_max_filesize = 250M
        post_max_size = 250M
        max_execution_time = 300
        ; Production: assertions compiled out (measurable on the hot path).
        zend.assertions = -1
        realpath_cache_size = 4096K
        realpath_cache_ttl = 600
        opcache.enable = 1
        opcache.enable_cli = 0
        opcache.memory_consumption = 256
        opcache.interned_strings_buffer = 32
        opcache.max_accelerated_files = 20000
        ; Source installs update in place: keep revalidating (workers restart on update anyway).
        opcache.validate_timestamps = 1
        opcache.revalidate_freq = 2

        """;

    public static string Cron(SourceLayout l) => $"""
        SHELL=/bin/bash
        PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin
        * * * * * www-data bash {l.BackendDir}/storage/cron/runner.bash >/dev/null 2>&1
        * * * * * www-data php {l.BackendDir}/storage/cron/runner.php >/dev/null 2>&1

        """;

    // ---- nginx -------------------------------------------------------------------------------

    private const string ProxyHeaders = """
                proxy_set_header Host $host;
                proxy_set_header X-Real-IP $remote_addr;
                proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
                proxy_set_header X-Forwarded-Proto $scheme;
        """;

    public static string MercureLocation => $$"""
            # Live updates (Mercure, served by FrankenPHP): an unbuffered event stream.
            location /api/mercure {
                proxy_pass http://127.0.0.1:{{SourceLayout.BackendPort}};
                proxy_http_version 1.1;
                proxy_set_header Connection "";
        {{ProxyHeaders}}
                proxy_buffering off;
                proxy_cache off;
                proxy_read_timeout 1h;
            }
        """;

    private static string BackendLocation(string path) => $$"""
            location {{path}} {
                proxy_pass http://127.0.0.1:{{SourceLayout.BackendPort}};
        {{ProxyHeaders}}
            }
        """;

    public static string WebmailLocation => BackendLocation("/webmail");

    public static string VncProxyLocation => $$"""
            # Proxmox VNC console websocket, served by the async runner (VNC_PROXY_LISTEN).
            location ^~ /vnc-proxy/ {
                proxy_pass http://127.0.0.1:{{SourceLayout.VncProxyPort}};
                proxy_http_version 1.1;
                proxy_set_header Upgrade $http_upgrade;
                proxy_set_header Connection "upgrade";
        {{ProxyHeaders}}
                proxy_read_timeout 1h;
            }
        """;

    public static string McpLocation => $$"""
            # FeatherPanel MCP server (Streamable HTTP + its OAuth endpoints), as in the Docker Caddyfile.
            location ~ ^/(mcp|\.well-known/oauth-protected-resource|\.well-known/oauth-authorization-server|authorize|token|register|revoke|oauth)(/|$) {
                proxy_pass http://127.0.0.1:{{SourceLayout.McpPort}};
                proxy_http_version 1.1;
                proxy_set_header Connection "";
        {{ProxyHeaders}}
                proxy_buffering off;
                proxy_read_timeout 24h;
            }
        """;

    /// <summary>Locations every panel server block needs, keyed by a string that shows the block is present.</summary>
    public static IReadOnlyList<(string Marker, string Block)> RequiredLocations => new[]
    {
        ("location /api/mercure", MercureLocation),
        ("location /webmail", WebmailLocation),
        ("location ^~ /vnc-proxy/", VncProxyLocation),
        ("oauth-authorization-server", McpLocation),
    };

    private static string Locations(SourceLayout l) => $$"""
            client_max_body_size 100m;
            client_body_timeout 120s;
            sendfile off;

            add_header X-Content-Type-Options nosniff;
            add_header X-XSS-Protection "1; mode=block";
            add_header Referrer-Policy same-origin;
            proxy_hide_header X-Powered-By;
            proxy_hide_header Server;

        {{MercureLocation}}

        {{BackendLocation("/api")}}

        {{BackendLocation("/pma")}}

        {{WebmailLocation}}

            location ^~ /attachments/ {
                root {{l.BackendDir}}/public;
                # Uploaded files: raster images display inline, everything else is a download.
                add_header X-Content-Type-Options "nosniff" always;
                add_header Content-Security-Policy "default-src 'none'; img-src 'self' data:; style-src 'unsafe-inline'; sandbox" always;
                add_header Content-Disposition "attachment" always;
                location ~* (\.php$|\.secret$|/\.ht) {
                    deny all;
                    return 403;
                }
                location ~* \.(png|jpe?g|gif|webp|bmp|ico)$ {
                    add_header X-Content-Type-Options "nosniff" always;
                    add_header Content-Security-Policy "default-src 'none'; img-src 'self' data:; style-src 'unsafe-inline'; sandbox" always;
                }
            }

            location ^~ /addons/ {
                alias {{l.BackendDir}}/public/addons/;
            }

            location ^~ /components/ {
                alias {{l.BackendDir}}/public/components/;
            }

        {{VncProxyLocation}}

        {{McpLocation}}

            location / {
                proxy_http_version 1.1;
                proxy_set_header Upgrade $http_upgrade;
                proxy_set_header Connection "upgrade";
        {{ProxyHeaders}}
                # Next.js Link preload headers (fonts/CSS) exceed default 4k/8k upstream header buffer
                proxy_buffer_size 128k;
                proxy_buffers 8 128k;
                proxy_busy_buffers_size 256k;
                proxy_pass http://127.0.0.1:{{SourceLayout.NextPort}};
            }
        """;

    public static string NginxSite(SourceLayout l, SourceSiteKind kind, string? domain)
    {
        if (kind != SourceSiteKind.CloudflareTunnel && string.IsNullOrWhiteSpace(domain))
            throw new ArgumentException("A domain is required for the HTTP/HTTPS site.", nameof(domain));
        var head = kind switch
        {
            SourceSiteKind.CloudflareTunnel => $"""
                    listen 127.0.0.1:{SourceLayout.TunnelPort};
                    server_name localhost;
                """,
            SourceSiteKind.Https => $"""
                    listen 443 ssl http2;
                    server_name {domain};

                    ssl_certificate /etc/letsencrypt/live/{domain}/fullchain.pem;
                    ssl_certificate_key /etc/letsencrypt/live/{domain}/privkey.pem;
                    ssl_session_cache shared:SSL:10m;
                    ssl_protocols TLSv1.2 TLSv1.3;
                    ssl_ciphers "ECDHE-ECDSA-AES128-GCM-SHA256:ECDHE-RSA-AES128-GCM-SHA256:ECDHE-ECDSA-AES256-GCM-SHA384:ECDHE-RSA-AES256-GCM-SHA384:ECDHE-ECDSA-CHACHA20-POLY1305:ECDHE-RSA-CHACHA20-POLY1305";
                    ssl_prefer_server_ciphers on;
                """,
            _ => $"""
                    listen 80;
                    server_name {domain};
                """,
        };
        var redirect = kind == SourceSiteKind.Https
            ? $$"""
                server {
                    listen 80;
                    server_name {{domain}};
                    return 301 https://$server_name$request_uri;
                }


                """
            : "";
        return $"# {ManagedBy}\n{redirect}server {{\n{head}\n\n{Locations(l)}\n}}\n";
    }

    /// <summary>
    /// Adds the required locations that a site (for example one written by the old bash installer) lacks,
    /// right before the "location / {" of every server block that proxies to Next.js. Returns the input when
    /// nothing is missing.
    /// </summary>
    public static string EnsureLocations(string site)
    {
        var missing = RequiredLocations.Where(r => !site.Contains(r.Marker, StringComparison.Ordinal)).ToList();
        if (missing.Count == 0) return site;
        var insert = string.Join("\n\n", missing.Select(m => m.Block)) + "\n\n";
        return Regex.Replace(site, @"^([ \t]*)location / \{", m => insert + m.Value, RegexOptions.Multiline);
    }

    /// <summary>
    /// Removes an old php-fpm "server { listen 8721 }" block so FrankenPHP can own the port (port of
    /// fp_strip_nginx_fpm_backend). Returns the input unchanged when there is no such block.
    /// </summary>
    public static string StripFpmBackend(string site, int port = SourceLayout.BackendPort)
    {
        var listen = new Regex($@"listen\s+(127\.0\.0\.1:)?{port}[\s;]");
        var lines = site.Split('\n');
        var output = new List<string>();
        var block = new List<string>();
        int depth = 0;
        bool inBlock = false, drop = false;
        foreach (var line in lines)
        {
            if (!inBlock && depth == 0 && Regex.IsMatch(line, @"^\s*server\s*\{"))
            {
                inBlock = true;
                drop = false;
                block.Clear();
            }
            if (!inBlock)
            {
                output.Add(line);
                continue;
            }
            block.Add(line);
            if (listen.IsMatch(line)) drop = true;
            depth += line.Count(c => c == '{') - line.Count(c => c == '}');
            if (depth == 0)
            {
                if (!drop) output.AddRange(block);
                inBlock = false;
            }
        }
        if (inBlock) output.AddRange(block);
        return string.Join('\n', output);
    }

    public static bool HasFpmBackend(string site, int port = SourceLayout.BackendPort) =>
        Regex.IsMatch(site, $@"listen\s+(127\.0\.0\.1:)?{port}[\s;]");

    // ---- build memory ------------------------------------------------------------------------

    /// <summary>MemTotal + SwapTotal from /proc/meminfo, in MB (null when unreadable).</summary>
    public static long? MemoryPlusSwapMb(string meminfo)
    {
        long total = 0;
        var found = false;
        foreach (var line in meminfo.Split('\n'))
        {
            var m = Regex.Match(line, @"^(MemTotal|SwapTotal):\s+(\d+)\s*kB");
            if (!m.Success) continue;
            total += long.Parse(m.Groups[2].Value);
            found = true;
        }
        return found ? total / 1024 : null;
    }

    /// <summary>A warning when RAM + swap is unlikely to fit the frontend build, else null.</summary>
    public static string? LowMemoryWarning(long? memoryPlusSwapMb, int heapMb)
    {
        var needed = heapMb + 1024;
        if (memoryPlusSwapMb is not { } have || have >= needed) return null;
        return $"This server has {have} MB of RAM + swap; building the frontend needs about {needed} MB. " +
               "If the build is killed, add swap (for example a 4 GB swap file) and run the install again.";
    }

    // ---- redis -------------------------------------------------------------------------------

    public static string? ReadRequirePass(string redisConf)
    {
        string? value = null;
        foreach (var line in redisConf.Split('\n'))
        {
            var m = Regex.Match(line, @"^\s*requirepass\s+(.+?)\s*$");
            if (m.Success) value = m.Groups[1].Value.Trim('"');
        }
        return string.IsNullOrEmpty(value) ? null : value;
    }

    /// <summary>Sets requirepass (replacing an existing one). The panel and the runner use REDIS_PASSWORD.</summary>
    public static string SetRequirePass(string redisConf, string password)
    {
        var line = $"requirepass {password}";
        if (Regex.IsMatch(redisConf, @"^\s*requirepass\s", RegexOptions.Multiline))
            return Regex.Replace(redisConf, @"^\s*requirepass\s.*$", line.Replace("$", "$$"), RegexOptions.Multiline);
        var sep = redisConf.EndsWith('\n') || redisConf.Length == 0 ? "" : "\n";
        return $"{redisConf}{sep}\n# Set by FeatherCli (must match REDIS_PASSWORD in the panel .env).\n{line}\n";
    }
}
