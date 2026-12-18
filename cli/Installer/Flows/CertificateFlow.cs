using FeatherCli.Installer.Core;
using FeatherCli.Installer.Platform;
using FeatherCli.Installer.Services;
using FeatherCli.Installer.Ui;
using Spectre.Console;
using Spectre.Console.Rendering;

namespace FeatherCli.Installer.Flows;

public static class CertificateFlow
{
    private enum Action { List, IssueHttp, IssueDns, SelfSigned, Renew, DryRun, AutoRenew, Check, Delete, Back }

    public static async Task MenuAsync()
    {
        while (true)
        {
            Banner.Section("Certificates");
            ShowInventory();
            var action = Ask.Select("What do you want to do?", new List<Choice<Action>>
            {
                new(Action.IssueHttp, "Get a Let's Encrypt certificate", "(HTTP challenge, needs port 80)"),
                new(Action.IssueDns, "Get a Let's Encrypt certificate via DNS", "(manual TXT record, no port 80 needed)"),
                new(Action.SelfSigned, "Create a self-signed certificate", "(LAN / IP-only setups)"),
                new(Action.Renew, "Renew a certificate now"),
                new(Action.DryRun, "Test renewal of all certificates", "(certbot --dry-run)"),
                new(Action.AutoRenew, "Set up automatic renewal"),
                new(Action.Check, "Check what a domain is serving", "(live TLS handshake)"),
                new(Action.Delete, "Delete a certificate"),
                new(Action.Back, "Back"),
            });
            try
            {
                switch (action)
                {
                    case Action.Back: return;
                    case Action.IssueHttp: await IssueAsync(dns: false); break;
                    case Action.IssueDns: await IssueAsync(dns: true); break;
                    case Action.SelfSigned: SelfSigned(); break;
                    case Action.Renew: await RenewOneAsync(); break;
                    case Action.DryRun:
                        await new StepRunner("Testing renewal", new[]
                        {
                            new InstallStep("certbot renew --dry-run", ctx => CertificateService.RenewAsync(null, true, ctx.Log)),
                        }).RunAsync();
                        break;
                    case Action.AutoRenew:
                        await new StepRunner("Automatic renewal", new[]
                        {
                            new InstallStep("Install renewal schedule and reload hook", async ctx => ctx.Note(await CertificateService.EnsureAutoRenewAsync(ctx.Log))),
                        }).RunAsync();
                        break;
                    case Action.Check: await CheckAsync(); break;
                    case Action.Delete: await DeleteAsync(); break;
                }
            }
            catch (InvalidOperationException ex)
            {
                AnsiConsole.MarkupLine($"[red]{Markup.Escape(ex.Message)}[/]");
                return;
            }
            Ask.Pause();
        }
    }

    public static void ShowInventory()
    {
        var certs = CertificateService.List();
        if (certs.Count == 0)
        {
            AnsiConsole.MarkupLine("[grey]No certificates on this server yet.[/]");
            return;
        }

        var table = new Table().Border(TableBorder.Rounded).BorderColor(Theme.Muted)
            .AddColumn("[grey]name[/]").AddColumn("[grey]covers[/]").AddColumn("[grey]issuer[/]")
            .AddColumn("[grey]key[/]").AddColumn("[grey]lifetime[/]");
        foreach (var c in certs)
        {
            table.AddRow(
                new Markup($"[bold]{Markup.Escape(c.Name)}[/]\n[grey]{(c.Source == CertSource.SelfSigned ? "self-signed" : "let's encrypt")}[/]"),
                new Markup(Markup.Escape(string.Join("\n", c.Names.Take(4)) + (c.Names.Count > 4 ? $"\n+{c.Names.Count - 4} more" : ""))),
                new Markup($"[grey]{Markup.Escape(c.Issuer)}[/]"),
                new Markup($"[grey]{Markup.Escape(c.KeyAlgorithm)}[/]"),
                Lifetime(c));
        }
        AnsiConsole.Write(table);
    }

    private static IRenderable Lifetime(CertInfo c)
    {
        const int width = 20;
        var color = c.DaysLeft <= 0 ? Theme.Bad : c.DaysLeft <= 14 ? Theme.Warn : Theme.Good;
        var used = (int)Math.Round(c.LifetimeUsed * width);
        var bar = $"[{Theme.Hex(color)}]{new string('━', width - used)}[/][grey23]{new string('━', used)}[/]";
        var label = c.DaysLeft <= 0 ? "[red]expired[/]" : $"[{Theme.Hex(color)}]{c.DaysLeft} days left[/]";
        return new Markup($"{bar}\n{label} [grey]· {c.NotAfter:yyyy-MM-dd}[/]");
    }

    public static async Task<string?> IssueAsync(bool dns, string? domain = null, string? email = null)
    {
        domain ??= Ask.Text("Domain for the certificate", ReverseProxyService.FindConfiguredDomain(), Ask.Domain);
        email ??= Ask.Text("Email for expiry notices from Let's Encrypt", $"admin@{domain}", Ask.Email);
        await ShowDnsInstructionsAsync(domain);
        Ask.Pause("Press Enter once the DNS records exist");

        var server = await CertificateService.ActiveWebServerAsync();
        if (dns)
        {
            var prepared = await new StepRunner("Preparing certbot", new[]
            {
                new InstallStep("Install certbot", ctx => CertificateService.EnsureCertbotAsync(WebServer.None, ctx.Log)),
            }).RunAsync();
            if (!prepared) return null;
            AnsiConsole.MarkupLine("[grey]Certbot will now show a TXT record. Create it at your DNS provider, wait a minute, then press Enter in certbot.[/]");
            if (!await CertificateService.IssueDnsInteractiveAsync(domain, email))
            {
                AnsiConsole.MarkupLine("[red]✗ certbot did not issue the certificate.[/]");
                return null;
            }
        }
        else
        {
            var ok = await new StepRunner($"Certificate for {domain}", new[]
            {
                new InstallStep("Install certbot", ctx => CertificateService.EnsureCertbotAsync(server, ctx.Log)),
                new InstallStep("Request certificate from Let's Encrypt", ctx => CertificateService.IssueHttpAsync(domain, email, ctx.Log)),
                new InstallStep("Automatic renewal", async ctx => ctx.Note(await CertificateService.EnsureAutoRenewAsync(ctx.Log))) { Optional = true },
            }).RunAsync();
            if (!ok) return null;
        }

        AnsiConsole.MarkupLine($"[green]✓ Certificate ready:[/] {InstallerPaths.LetsEncryptLive}/{Markup.Escape(domain)}/");
        await OfferProxyUpgradeAsync(domain);
        return domain;
    }

    /// <summary>If the panel site is HTTP-only for this domain, offer to switch it to the SSL template.</summary>
    private static async Task OfferProxyUpgradeAsync(string domain)
    {
        if (ReverseProxyService.FindConfiguredDomain() != domain) return;
        var server = File.Exists(InstallerPaths.NginxSite) ? WebServer.Nginx : File.Exists(InstallerPaths.ApacheSite) ? WebServer.Apache : WebServer.None;
        if (server == WebServer.None || !Ask.Confirm($"Switch the {server} site for {domain} to HTTPS now?", true)) return;

        var port = InstallerConfig.Load().PanelPort;
        await new StepRunner("Enabling HTTPS", new[]
        {
            new InstallStep($"Rewrite {server} site with SSL", ctx => server == WebServer.Nginx
                ? ReverseProxyService.SetupNginxAsync(domain, true, port, null, ctx.Log)
                : ReverseProxyService.SetupApacheAsync(domain, true, port, null, ctx.Log)),
        }).RunAsync();
    }

    public static void SelfSigned()
    {
        AnsiConsole.MarkupLine("[grey]Browsers will warn about a self-signed certificate. Use it for LAN/testing or for Wings behind a trusted network.[/]");
        var hosts = Ask.Text("Hostnames and/or IPs (comma separated)", "localhost")
            .Split(',', StringSplitOptions.RemoveEmptyEntries | StringSplitOptions.TrimEntries);
        var name = Ask.Text("Name for this certificate", hosts[0].Replace(':', '_'));
        var days = int.Parse(Ask.Text("Valid for how many days", "825", v => int.TryParse(v, out var d) && d is > 0 and <= 3650 ? null : "1–3650"));

        var cert = CertificateService.CreateSelfSigned(name, hosts, days);
        AnsiConsole.MarkupLine($"[green]✓ Created[/] {Markup.Escape(cert.FullChainPath)}");
        AnsiConsole.MarkupLine($"  key: {Markup.Escape(cert.KeyPath)} [grey](mode 600)[/]");
    }

    private static CertInfo? Pick(string title, bool letsEncryptOnly)
    {
        var certs = CertificateService.List().Where(c => !letsEncryptOnly || c.Source == CertSource.LetsEncrypt).ToList();
        if (certs.Count == 0)
        {
            AnsiConsole.MarkupLine("[grey]No matching certificates.[/]");
            return null;
        }
        var choices = certs.Select(c => new Choice<CertInfo?>(c, c.Name, $"({c.DaysLeft} days left)")).ToList();
        choices.Add(new Choice<CertInfo?>(null, "Cancel"));
        return Ask.Select(title, choices);
    }

    public static async Task RenewOneAsync()
    {
        if (Pick("Renew which certificate?", letsEncryptOnly: true) is not { } cert) return;
        await new StepRunner($"Renewing {cert.Name}", new[]
        {
            new InstallStep("certbot renew --force-renewal", ctx => CertificateService.RenewAsync(cert.Name, false, ctx.Log)),
        }).RunAsync();
    }

    /// <summary>
    /// Renews every Let's Encrypt certificate that expired or expires within 14 days, one step each so a dead domain
    /// doesn't stop the rest. Shows first where each domain points, because "no longer points here" is the usual
    /// reason a renewal fails, and afterwards offers to delete the ones that still failed so their alert goes away.
    /// </summary>
    public static async Task RenewDueAsync()
    {
        var due = CertificateService.Due(CertificateService.List());
        if (due.Count == 0)
        {
            AnsiConsole.MarkupLine($"[{Theme.Hex(Theme.Good)}]✓[/] Nothing to renew: every certificate has more than {CertificateService.DueDays} days left.");
            return;
        }

        var mine = new HashSet<string>(DatabaseHostService.LocalAddresses().Select(a => a.Address));
        var (v4, v6) = await SystemInfo.DetectPublicIpsAsync();
        if (v4 != null) mine.Add(v4);
        if (v6 != null) mine.Add(v6);
        var table = new Table().Border(TableBorder.Rounded).BorderColor(Theme.Muted)
            .AddColumn("[grey]certificate[/]").AddColumn("[grey]expires[/]").AddColumn("[grey]DNS[/]");
        foreach (var c in due)
        {
            var when = c.DaysLeft < 0 ? $"[{Theme.Hex(Theme.Bad)}]expired {-c.DaysLeft}d ago[/]" : $"[{Theme.Hex(Theme.Warn)}]in {c.DaysLeft}d[/]";
            var dns = await CertificateService.ResolveAsync(c.Names.FirstOrDefault() ?? c.Name);
            var where = dns.Count == 0 ? $"[{Theme.Hex(Theme.Bad)}]no DNS record[/]"
                : dns.Any(mine.Contains) ? $"[{Theme.Hex(Theme.Good)}]points here[/]"
                : $"[{Theme.Hex(Theme.Warn)}]→ {Markup.Escape(string.Join(", ", dns.Take(2)))}[/] [grey](elsewhere or behind a proxy)[/]";
            if (c.Source == CertSource.SelfSigned) where = "[grey]self-signed: recreate it with Certificates → s[/]";
            table.AddRow(Markup.Escape(c.Name), when, where);
        }
        AnsiConsole.Write(table);

        var renewable = due.Where(c => c.Source == CertSource.LetsEncrypt).ToList();
        if (renewable.Count == 0) return;
        if (!Ask.Confirm($"Renew {(renewable.Count == 1 ? renewable[0].Name : $"these {renewable.Count} certificates")} now?", true)) throw new PromptCancelledException();
        await new StepRunner("Renewing certificates", renewable.Select(c =>
            new InstallStep($"Renew {c.Name}", ctx => CertificateService.RenewAsync(c.Name, false, ctx.Log)) { Optional = true })).RunAsync();

        var failed = CertificateService.List().Where(c => c.DaysLeft < 0 && renewable.Any(r => r.Name == c.Name)).ToList();
        if (failed.Count == 0) return;
        AnsiConsole.MarkupLine($"\n[{Theme.Hex(Theme.Warn)}]{failed.Count} still expired.[/] [grey]Usually the domain no longer points at this server or port 80 is closed. " +
                               "If you don't use them anymore, delete them and the alert goes away.[/]");
        var pick = Ask.Toggles("Delete which of these? (space toggles, ⏎ confirms, none = keep all)",
            failed.Select(c => new Choice<string>(c.Name, c.Name, $"(expired {-c.DaysLeft}d ago)")).ToList(), Array.Empty<string>());
        if (pick.Count == 0) return;
        if (!Ask.Confirm($"Delete {pick.Count} certificate(s)? Sites still using them stop loading over HTTPS.", false, "Delete", "Keep", danger: true)) return;
        await new StepRunner("Deleting certificates", failed.Where(c => pick.Contains(c.Name)).Select(c =>
            new InstallStep($"Delete {c.Name}", ctx => CertificateService.DeleteAsync(c, ctx.Log)) { Optional = true })).RunAsync();
    }

    public static async Task DeleteAsync()
    {
        if (Pick("Delete which certificate?", letsEncryptOnly: false) is not { } cert) return;
        if (!Ask.TypeToConfirm($"Delete {cert.Name}? Sites using it will stop loading over HTTPS.", cert.Name)) return;
        await new StepRunner($"Deleting {cert.Name}", new[]
        {
            new InstallStep("Remove certificate", ctx => CertificateService.DeleteAsync(cert, ctx.Log)),
        }).RunAsync();
    }

    public static async Task CheckAsync()
    {
        var target = Ask.Text("Domain (optionally host:port)", ReverseProxyService.FindConfiguredDomain());
        var host = target;
        var port = 443;
        if (target.LastIndexOf(':') is var i and > 0 && int.TryParse(target[(i + 1)..], out var p))
        {
            host = target[..i];
            port = p;
        }

        RemoteCertCheck? result = null;
        await AnsiConsole.Status().Spinner(Spinner.Known.Dots12).SpinnerStyle(new Style(Theme.Accent))
            .StartAsync($"Connecting to {host}:{port}…", async _ => result = await CertificateService.CheckRemoteAsync(host, port));

        if (!result!.Reachable || result.Certificate == null)
        {
            AnsiConsole.MarkupLine($"[red]✗ Could not complete a TLS handshake:[/] {Markup.Escape(result.Error ?? "no certificate")}");
            return;
        }

        var c = result.Certificate;
        var grid = new Grid().AddColumn(new GridColumn().PadRight(2)).AddColumn();
        grid.AddRow("[grey]trusted[/]", result.PolicyErrors == System.Net.Security.SslPolicyErrors.None
            ? "[green]yes[/]"
            : $"[red]no[/] [grey]({Markup.Escape(result.PolicyErrors.ToString())})[/]");
        grid.AddRow("[grey]covers[/]", Markup.Escape(string.Join(", ", c.Names)));
        grid.AddRow("[grey]issuer[/]", Markup.Escape(c.Issuer));
        grid.AddRow("[grey]protocol[/]", Markup.Escape(result.Protocol ?? "?"));
        grid.AddRow("[grey]key[/]", Markup.Escape(c.KeyAlgorithm));
        grid.AddRow(new Markup("[grey]lifetime[/]"), Lifetime(c));
        foreach (var s in result.ChainStatus)
            grid.AddRow("[grey]chain[/]", $"[yellow]{Markup.Escape(s)}[/]");
        AnsiConsole.Write(new Panel(grid).Header($" {Markup.Escape(host)}:{port} ").BorderColor(Theme.Muted).Padding(2, 1).Border(BoxBorder.Rounded));
    }

    public static async Task ShowDnsInstructionsAsync(string domain)
    {
        (string? v4, string? v6) ips = (null, null);
        if (Theme.Interactive)
            await AnsiConsole.Status().Spinner(Spinner.Known.Dots12).StartAsync("Detecting public IPs…",
                async _ => ips = await SystemInfo.DetectPublicIpsAsync());
        else
            ips = await SystemInfo.DetectPublicIpsAsync();

        var table = new Table().Border(TableBorder.Rounded).BorderColor(Theme.Muted)
            .AddColumn("type").AddColumn("name").AddColumn("value").AddColumn("ttl");
        if (ips.v4 != null) table.AddRow("A", Markup.Escape(domain), $"[bold]{ips.v4}[/]", "300");
        if (ips.v6 != null) table.AddRow("AAAA", Markup.Escape(domain), $"[bold]{ips.v6}[/]", "300");

        Banner.Section("DNS records needed");
        if (ips.v4 == null && ips.v6 == null)
            AnsiConsole.MarkupLine("[yellow]Could not detect this server's public IP. Point the domain at it manually.[/]");
        else
            AnsiConsole.Write(table);
        AnsiConsole.MarkupLine("[grey]Propagation usually takes a few minutes, sometimes up to an hour. With Cloudflare, keep the record DNS-only (grey cloud) while issuing.[/]");
    }
}
