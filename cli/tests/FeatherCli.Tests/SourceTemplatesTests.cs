using FeatherCli.Installer.Services;

namespace FeatherCli.Tests;

public class SourceTemplatesTests
{
    private static readonly SourceLayout Layout = new("/var/www/featherpanel");

    private static int Count(string text, string needle)
    {
        int n = 0, i = 0;
        while ((i = text.IndexOf(needle, i, StringComparison.Ordinal)) >= 0) { n++; i += needle.Length; }
        return n;
    }

    [Theory]
    [InlineData(SourceSiteKind.Http, "panel.example.test")]
    [InlineData(SourceSiteKind.Https, "panel.example.test")]
    [InlineData(SourceSiteKind.CloudflareTunnel, null)]
    public void NginxSiteHasEveryPanelRoute(SourceSiteKind kind, string? domain)
    {
        var site = SourceTemplates.NginxSite(Layout, kind, domain);

        Assert.Equal(Count(site, "{"), Count(site, "}"));
        Assert.DoesNotContain("{{", site);
        Assert.DoesNotContain("\\$", site);
        foreach (var (marker, _) in SourceTemplates.RequiredLocations) Assert.Contains(marker, site);
        Assert.Contains("location /api {", site);
        Assert.Contains("proxy_pass http://127.0.0.1:3000;", site);
        Assert.Contains("proxy_pass http://127.0.0.1:3001;", site);
        Assert.Contains("proxy_pass http://127.0.0.1:9100;", site);
        Assert.Contains("root /var/www/featherpanel/backend/public;", site);
        Assert.Contains("proxy_set_header Host $host;", site);
    }

    [Fact]
    public void HttpsSiteRedirectsAndUsesTheCertificate()
    {
        var site = SourceTemplates.NginxSite(Layout, SourceSiteKind.Https, "panel.example.test");
        Assert.Contains("return 301 https://$server_name$request_uri;", site);
        Assert.Contains("ssl_certificate /etc/letsencrypt/live/panel.example.test/fullchain.pem;", site);
        Assert.Equal(2, Count(site, "server {"));
    }

    [Fact]
    public void TunnelSiteListensOnLocalhostOnly()
    {
        var site = SourceTemplates.NginxSite(Layout, SourceSiteKind.CloudflareTunnel, null);
        Assert.Contains("listen 127.0.0.1:8080;", site);
        Assert.DoesNotContain("listen 80;", site);
    }

    [Fact]
    public void DomainIsRequiredOutsideTunnelMode() =>
        Assert.Throws<ArgumentException>(() => SourceTemplates.NginxSite(Layout, SourceSiteKind.Http, null));

    [Fact]
    public void EnsureLocationsAddsOnlyWhatIsMissingAndIsIdempotent()
    {
        const string old = """
            server {
                listen 80;
                server_name panel.example.test;

                location /api/mercure {
                    proxy_pass http://127.0.0.1:8721;
                }

                location /webmail {
                    proxy_pass http://127.0.0.1:8721;
                }

                location / {
                    proxy_pass http://127.0.0.1:3000;
                }
            }
            """;
        var patched = SourceTemplates.EnsureLocations(old);

        Assert.Equal(1, Count(patched, "location /api/mercure"));
        Assert.Equal(1, Count(patched, "location /webmail"));
        Assert.Equal(1, Count(patched, "location ^~ /vnc-proxy/"));
        Assert.Equal(1, Count(patched, "oauth-authorization-server"));
        Assert.True(patched.IndexOf("/vnc-proxy/", StringComparison.Ordinal) < patched.IndexOf("location / {", StringComparison.Ordinal));
        Assert.Equal(patched, SourceTemplates.EnsureLocations(patched));
    }

    [Fact]
    public void EnsureLocationsPatchesEveryServerBlock()
    {
        var https = SourceTemplates.NginxSite(Layout, SourceSiteKind.Https, "p.example.test");
        var stripped = https.Replace(SourceTemplates.VncProxyLocation + "\n\n", "").Replace(SourceTemplates.McpLocation + "\n\n", "");
        Assert.DoesNotContain("/vnc-proxy/", stripped);
        Assert.Equal(https, SourceTemplates.EnsureLocations(stripped));
    }

    [Fact]
    public void StripFpmBackendRemovesOnlyThePhpFpmServer()
    {
        const string site = """
            server {
                listen 127.0.0.1:8721;
                root /var/www/featherpanel/backend/public;
                location ~ \.php$ {
                    fastcgi_pass unix:/run/php/php8.5-fpm.sock;
                }
            }

            server {
                listen 80;
                server_name panel.example.test;
                location / {
                    proxy_pass http://127.0.0.1:3000;
                }
            }
            """;
        Assert.True(SourceTemplates.HasFpmBackend(site));
        var result = SourceTemplates.StripFpmBackend(site);
        Assert.False(SourceTemplates.HasFpmBackend(result));
        Assert.Contains("server_name panel.example.test;", result);
        Assert.DoesNotContain("fastcgi_pass", result);
        Assert.Equal(Count(result, "{"), Count(result, "}"));
    }

    [Fact]
    public void StripFpmBackendLeavesOtherSitesAlone()
    {
        var site = SourceTemplates.NginxSite(Layout, SourceSiteKind.Http, "panel.example.test");
        Assert.False(SourceTemplates.HasFpmBackend(site));
        Assert.Equal(site, SourceTemplates.StripFpmBackend(site));
    }

    [Fact]
    public void RequirePassIsAppendedThenReplaced()
    {
        const string conf = "bind 127.0.0.1 -::1\nport 6379\n# requirepass foobared\n";
        Assert.Null(SourceTemplates.ReadRequirePass(conf));

        var first = SourceTemplates.SetRequirePass(conf, "abc$1");
        Assert.Equal("abc$1", SourceTemplates.ReadRequirePass(first));
        Assert.Contains("# requirepass foobared", first);

        var second = SourceTemplates.SetRequirePass(first, "new-pass");
        Assert.Equal("new-pass", SourceTemplates.ReadRequirePass(second));
        Assert.Equal(1, Count(second, "\nrequirepass "));
    }

    [Fact]
    public void ServicesListenOnLocalhostAndUseTheStandaloneBuild()
    {
        var next = SourceTemplates.NextUnit(Layout);
        Assert.Contains("WorkingDirectory=/var/www/featherpanel/frontendv2/.next/standalone", next);
        Assert.Contains("Environment=HOSTNAME=127.0.0.1", next);
        Assert.Contains("nvm use --silent 24 && exec node server.js", next);
        Assert.DoesNotContain("pnpm start", next);

        var mcp = SourceTemplates.McpUnit(Layout);
        Assert.Contains("Environment=MCP_HOST=127.0.0.1", mcp);
        Assert.Contains("exec node dist/index.js", mcp);

        var runner = SourceTemplates.RunnerUnit(Layout);
        Assert.Contains("VNC_PROXY_LISTEN=127.0.0.1:9100", runner);
        Assert.Contains("EnvironmentFile=/var/www/featherpanel/backend/storage/config/.env", runner);
    }

    [Fact]
    public void MemoryCheckAddsRamAndSwap()
    {
        const string meminfo = "MemTotal:        2048000 kB\nMemFree:          100000 kB\nSwapTotal:       1024000 kB\n";
        Assert.Equal(3000, SourceTemplates.MemoryPlusSwapMb(meminfo));
        Assert.Null(SourceTemplates.MemoryPlusSwapMb("garbage"));
    }

    [Fact]
    public void LowMemoryWarningOnlyBelowTheBuildNeed()
    {
        Assert.NotNull(SourceTemplates.LowMemoryWarning(3000, SourceLayout.DefaultBuildHeapMb));
        Assert.Null(SourceTemplates.LowMemoryWarning(16000, SourceLayout.DefaultBuildHeapMb));
        Assert.Null(SourceTemplates.LowMemoryWarning(null, SourceLayout.DefaultBuildHeapMb));
    }
}
