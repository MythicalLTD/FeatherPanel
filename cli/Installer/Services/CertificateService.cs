using System.Net;
using System.Net.Security;
using System.Net.Sockets;
using System.Security.Cryptography;
using System.Security.Cryptography.X509Certificates;
using FeatherCli.Installer.Core;
using FeatherCli.Installer.Platform;

namespace FeatherCli.Installer.Services;

public enum CertSource { LetsEncrypt, SelfSigned }

public sealed record CertInfo(
    string Name,
    CertSource Source,
    string FullChainPath,
    string KeyPath,
    string Subject,
    IReadOnlyList<string> Names,
    string Issuer,
    DateTime NotBefore,
    DateTime NotAfter,
    string KeyAlgorithm)
{
    public int DaysLeft => (int)Math.Floor((NotAfter - DateTime.UtcNow).TotalDays);
    public double LifetimeUsed => Math.Clamp((DateTime.UtcNow - NotBefore) / (NotAfter - NotBefore), 0, 1);
}

public sealed record RemoteCertCheck(
    string Host, int Port, bool Reachable, string? Error, CertInfo? Certificate,
    SslPolicyErrors PolicyErrors, IReadOnlyList<string> ChainStatus, string? Protocol);

public enum WebServer { None, Nginx, Apache }

/// <summary>Let's Encrypt (certbot) and self-signed certificates for the panel and for Wings nodes.</summary>
public static class CertificateService
{
    private const string DeployHook = "/etc/letsencrypt/renewal-hooks/deploy/featherpanel-reload.sh";

    // ---- inventory -------------------------------------------------------------------------

    public static IReadOnlyList<CertInfo> List()
    {
        var result = new List<CertInfo>();
        foreach (var (root, source) in new[] { (InstallerPaths.LetsEncryptLive, CertSource.LetsEncrypt), (InstallerPaths.SelfSignedDir, CertSource.SelfSigned) })
        {
            if (!Directory.Exists(root)) continue;
            foreach (var dir in Directory.GetDirectories(root).OrderBy(d => d))
            {
                var chain = Path.Combine(dir, "fullchain.pem");
                if (!File.Exists(chain)) continue;
                try
                {
                    result.Add(Describe(Path.GetFileName(dir), source, chain, Path.Combine(dir, "privkey.pem"), LoadFirstCertificate(chain)));
                }
                catch (Exception ex)
                {
                    InstallLog.Warn($"Could not read {chain}: {ex.Message}");
                }
            }
        }
        return result;
    }

    private static X509Certificate2 LoadFirstCertificate(string pemPath)
    {
        var pem = File.ReadAllText(pemPath);
        var fields = PemEncoding.Find(pem);
        var der = Convert.FromBase64String(pem[fields.Base64Data]);
        return X509CertificateLoader.LoadCertificate(der);
    }

    private static CertInfo Describe(string name, CertSource source, string chain, string key, X509Certificate2 cert)
    {
        var names = new List<string>();
        foreach (var ext in cert.Extensions)
        {
            if (ext is X509SubjectAlternativeNameExtension san)
            {
                names.AddRange(san.EnumerateDnsNames());
                names.AddRange(san.EnumerateIPAddresses().Select(ip => ip.ToString()));
            }
        }
        var cn = cert.GetNameInfo(X509NameType.SimpleName, false);
        if (names.Count == 0 && !string.IsNullOrEmpty(cn)) names.Add(cn);

        var keyAlg = cert.GetECDsaPublicKey() is { } ec ? $"ECDSA P-{ec.KeySize}"
            : cert.GetRSAPublicKey() is { } rsa ? $"RSA {rsa.KeySize}" : cert.PublicKey.Oid.FriendlyName ?? "?";
        var issuer = cert.GetNameInfo(X509NameType.SimpleName, true);
        var org = cert.IssuerName.EnumerateRelativeDistinguishedNames()
            .FirstOrDefault(r => r.GetSingleElementType().Value == "2.5.4.10")?.GetSingleElementValue();

        return new CertInfo(name, source, chain, key, cn, names, org != null ? $"{org} ({issuer})" : issuer,
            cert.NotBefore.ToUniversalTime(), cert.NotAfter.ToUniversalTime(), keyAlg);
    }

    // ---- remote check ----------------------------------------------------------------------

    /// <summary>Connects to host:port over TLS and reports the served certificate and any trust problems.</summary>
    /// <summary>Certificates renewal should look at: expired, or expiring within <see cref="DueDays"/>. Soonest first.</summary>
    public const int DueDays = 14;

    public static IReadOnlyList<CertInfo> Due(IEnumerable<CertInfo> certs) =>
        certs.Where(c => c.DaysLeft <= DueDays).OrderBy(c => c.NotAfter).ToList();

    /// <summary>A host's addresses, or none when it doesn't resolve (within 5 s).</summary>
    public static async Task<IReadOnlyList<string>> ResolveAsync(string host)
    {
        try
        {
            using var cts = new CancellationTokenSource(TimeSpan.FromSeconds(5));
            return (await Dns.GetHostAddressesAsync(host.TrimStart('*', '.'), cts.Token)).Select(a => a.ToString()).ToList();
        }
        catch (Exception ex) when (ex is SocketException or OperationCanceledException or ArgumentException)
        {
            return Array.Empty<string>();
        }
    }

    public static async Task<RemoteCertCheck> CheckRemoteAsync(string host, int port = 443)
    {
        SslPolicyErrors errors = SslPolicyErrors.None;
        var chainStatus = new List<string>();
        X509Certificate2? served = null;
        try
        {
            using var tcp = new TcpClient();
            using var cts = new CancellationTokenSource(TimeSpan.FromSeconds(10));
            await tcp.ConnectAsync(host, port, cts.Token);
            await using var ssl = new SslStream(tcp.GetStream(), false, (_, cert, chain, err) =>
            {
                errors = err;
                if (cert != null) served = new X509Certificate2(cert);
                if (chain != null)
                    chainStatus.AddRange(chain.ChainStatus.Select(s => s.StatusInformation.Trim()).Where(s => s.Length > 0));
                return true; // inspect, don't enforce
            });
            await ssl.AuthenticateAsClientAsync(new SslClientAuthenticationOptions { TargetHost = host }, cts.Token);
            var info = served == null ? null : Describe(host, CertSource.LetsEncrypt, "", "", served);
            return new RemoteCertCheck(host, port, true, null, info, errors, chainStatus.Distinct().ToList(), ssl.SslProtocol.ToString());
        }
        catch (Exception ex)
        {
            return new RemoteCertCheck(host, port, false, ex.Message, null, errors, chainStatus, null);
        }
    }

    // ---- certbot ---------------------------------------------------------------------------

    public static async Task<WebServer> ActiveWebServerAsync()
    {
        if (await Shell.ServiceActiveAsync("nginx")) return WebServer.Nginx;
        if (await Shell.ServiceActiveAsync("apache2")) return WebServer.Apache;
        return WebServer.None;
    }

    public static async Task EnsureCertbotAsync(WebServer plugin, Action<string> log)
    {
        var packages = new List<string> { "certbot" };
        if (plugin == WebServer.Nginx) packages.Add("python3-certbot-nginx");
        if (plugin == WebServer.Apache) packages.Add("python3-certbot-apache");
        await Apt.EnsureAsync(packages, log);
    }

    /// <summary>
    /// HTTP-01 issuance. Uses the running web server's certbot plugin when present, otherwise frees
    /// port 80 for standalone mode and brings the web server back afterwards (same as install.bash).
    /// </summary>
    public static async Task IssueHttpAsync(string domain, string email, Action<string> log)
    {
        var server = await ActiveWebServerAsync();
        var common = new[] { "certonly", "-d", domain, "--non-interactive", "--agree-tos", "--email", email, "--keep-until-expiring" };

        if (server == WebServer.Nginx && await Apt.IsInstalledAsync("python3-certbot-nginx"))
        {
            log("Using the certbot nginx plugin");
            await Certbot(common.Append("--nginx"), log);
            return;
        }
        if (server == WebServer.Apache && await Apt.IsInstalledAsync("python3-certbot-apache"))
        {
            log("Using the certbot apache plugin");
            await Certbot(common.Append("--apache"), log);
            return;
        }

        var unit = server switch { WebServer.Nginx => "nginx", WebServer.Apache => "apache2", _ => null };
        if (unit != null)
        {
            log($"Stopping {unit} for a moment to free port 80");
            await Shell.RunAsync("systemctl", new[] { "stop", unit });
        }
        try
        {
            await Certbot(common.Append("--standalone"), log);
        }
        finally
        {
            if (unit != null)
            {
                log($"Starting {unit} again");
                if (unit == "nginx") await ReverseProxyService.RestartNginxSafelyAsync(log);
                else await Shell.RunAsync("systemctl", new[] { "start", unit });
            }
        }
    }

    /// <summary>DNS-01 with manual TXT records. Certbot asks the user directly, so this runs on the terminal.</summary>
    public static async Task<bool> IssueDnsInteractiveAsync(string domain, string email)
    {
        var code = await Shell.RunInteractiveAsync("certbot", new[]
        {
            "certonly", "--manual", "--preferred-challenges", "dns", "-d", domain, "--agree-tos", "--email", email,
        });
        return code == 0;
    }

    public static async Task RenewAsync(string? certName, bool dryRun, Action<string> log)
    {
        var args = new List<string> { "renew", "--non-interactive" };
        if (certName != null) args.AddRange(new[] { "--cert-name", certName });
        if (dryRun) args.Add("--dry-run");
        else if (certName != null) args.Add("--force-renewal");
        await Certbot(args, log);
    }

    public static async Task DeleteAsync(CertInfo cert, Action<string> log)
    {
        if (cert.Source == CertSource.SelfSigned)
        {
            Directory.Delete(Path.GetDirectoryName(cert.FullChainPath)!, recursive: true);
            log($"Removed {Path.GetDirectoryName(cert.FullChainPath)}");
            return;
        }
        await Certbot(new[] { "delete", "--cert-name", cert.Name, "--non-interactive" }, log);
    }

    /// <summary>
    /// Makes sure renewals happen and that nginx/apache/Wings pick up the new files.
    /// Prefers the certbot.timer shipped by the Debian package; falls back to the cron line install.bash uses.
    /// </summary>
    public static async Task<string> EnsureAutoRenewAsync(Action<string> log)
    {
        Directory.CreateDirectory(Path.GetDirectoryName(DeployHook)!);
        await File.WriteAllTextAsync(DeployHook, """
            #!/bin/sh
            # Installed by feathercli install: reload whatever serves FeatherPanel certificates.
            for unit in nginx apache2 featherwings; do
                if systemctl is-active --quiet "$unit"; then
                    systemctl reload "$unit" 2>/dev/null || systemctl restart "$unit"
                fi
            done
            """ + "\n");
        Unix.Chmod(DeployHook, UnixFileMode.UserRead | UnixFileMode.UserWrite | UnixFileMode.UserExecute
                                         | UnixFileMode.GroupRead | UnixFileMode.GroupExecute | UnixFileMode.OtherRead | UnixFileMode.OtherExecute);
        log($"Deploy hook written: {DeployHook}");

        var timer = await Shell.RunAsync("systemctl", new[] { "list-unit-files", "certbot.timer", "--no-legend" });
        if (timer.Ok && timer.Output.Contains("certbot.timer"))
        {
            await Shell.RunAsync("systemctl", new[] { "enable", "--now", "certbot.timer" }, log);
            return "certbot.timer (systemd, twice daily) + deploy hook";
        }

        var crontab = await Shell.RunAsync("crontab", new[] { "-l" });
        if (crontab.Output.Contains("certbot renew"))
            return "existing cron job + deploy hook";

        var lines = crontab.Ok ? crontab.Output.TrimEnd() + "\n" : "";
        lines += "0 23 * * * certbot renew --quiet\n";
        var set = await Shell.RunAsync("crontab", new[] { "-" }, stdin: lines);
        if (!set.Ok) throw new InstallerException("Could not install the renewal cron job.");
        return "cron (daily 23:00) + deploy hook";
    }

    private static async Task Certbot(IEnumerable<string> args, Action<string> log)
    {
        if (!Shell.CommandExists("certbot"))
            throw new InstallerException("certbot is not installed.");
        var r = await Shell.RunAsync("certbot", args, log);
        if (!r.Ok)
        {
            var hint = r.Output.Contains("NXDOMAIN") || r.Output.Contains("DNS problem")
                ? "The domain doesn't resolve to this server yet. Check the A/AAAA records and wait for DNS to propagate."
                : r.Output.Contains("Connection refused") || r.Output.Contains("Timeout during connect")
                    ? "Let's Encrypt could not reach port 80 on this server. Open port 80 in your firewall / provider panel."
                    : r.Output.Contains("too many certificates") || r.Output.Contains("rateLimited")
                        ? "Let's Encrypt rate limit hit. Wait before retrying, or test with a dry run."
                        : null;
            throw new InstallerException("certbot failed.", hint);
        }
    }

    // ---- self-signed -----------------------------------------------------------------------

    /// <summary>
    /// ECDSA P-256 certificate for LAN / IP-only setups where Let's Encrypt can't be used.
    /// Files land in /etc/featherpanel/certs/&lt;name&gt;/ with the same names certbot uses.
    /// </summary>
    public static CertInfo CreateSelfSigned(string name, IReadOnlyList<string> hosts, int days)
    {
        using var key = ECDsa.Create(ECCurve.NamedCurves.nistP256);
        var request = new CertificateRequest($"CN={hosts[0]}, O=FeatherPanel self-signed", key, HashAlgorithmName.SHA256);

        var san = new SubjectAlternativeNameBuilder();
        foreach (var h in hosts)
        {
            if (IPAddress.TryParse(h, out var ip)) san.AddIpAddress(ip);
            else san.AddDnsName(h);
        }
        request.CertificateExtensions.Add(san.Build());
        request.CertificateExtensions.Add(new X509BasicConstraintsExtension(false, false, 0, true));
        request.CertificateExtensions.Add(new X509KeyUsageExtension(X509KeyUsageFlags.DigitalSignature | X509KeyUsageFlags.KeyEncipherment, true));
        request.CertificateExtensions.Add(new X509EnhancedKeyUsageExtension(new OidCollection { new("1.3.6.1.5.5.7.3.1") }, false));
        request.CertificateExtensions.Add(new X509SubjectKeyIdentifierExtension(request.PublicKey, false));

        using var cert = request.CreateSelfSigned(DateTimeOffset.UtcNow.AddMinutes(-5), DateTimeOffset.UtcNow.AddDays(days));

        var dir = Path.Combine(InstallerPaths.SelfSignedDir, name);
        Directory.CreateDirectory(dir);
        var chainPath = Path.Combine(dir, "fullchain.pem");
        var keyPath = Path.Combine(dir, "privkey.pem");
        File.WriteAllText(chainPath, cert.ExportCertificatePem() + "\n");
        File.WriteAllText(keyPath, key.ExportPkcs8PrivateKeyPem() + "\n");
        Unix.Chmod(keyPath, UnixFileMode.UserRead | UnixFileMode.UserWrite);
        // certbot-style aliases so templates that expect cert.pem/chain.pem also work.
        File.Copy(chainPath, Path.Combine(dir, "cert.pem"), overwrite: true);

        return Describe(name, CertSource.SelfSigned, chainPath, keyPath, LoadFirstCertificate(chainPath));
    }
}
