using System.Net;
using System.Net.NetworkInformation;
using FeatherCli.Installer.Core;
using FeatherCli.Installer.Platform;
using FeatherCli.Installer.Services;
using FeatherCli.Installer.Ui;
using Spectre.Console;
using Spectre.Console.Rendering;

namespace FeatherCli.Installer.Flows;

public static class SystemFlow
{
    public static async Task<SystemInfo> ScanAsync()
    {
        if (!Theme.Interactive) return await SystemInfo.DetectAsync();
        SystemInfo? info = null;
        await AnsiConsole.Status()
            .Spinner(Spinner.Known.Dots12)
            .SpinnerStyle(new Style(Theme.Accent))
            .StartAsync("Scanning this server…", async _ => info = await SystemInfo.DetectAsync());
        return info!;
    }

    public static IRenderable Card(SystemInfo s, InstallerConfig config)
    {
        var grid = new Grid().AddColumn(new GridColumn().NoWrap().PadRight(2)).AddColumn();
        void Row(string k, string v) => grid.AddRow($"[grey]{k}[/]", v);

        var osBadge = s.IsSupportedOs ? "[green]supported[/]" : "[red]unsupported[/]";
        Row("System", $"{Markup.Escape(s.OsPrettyName)} {osBadge}{EolBadge(s)}");
        Row("Kernel", $"{Markup.Escape(s.Kernel)} [grey]({Markup.Escape(s.Machine)})[/]");
        Row("Virtualization", s.IsIncompatibleVirtualization
            ? $"[red]{Markup.Escape(s.Virtualization)} (Docker will not work here)[/]"
            : Markup.Escape(s.Virtualization));
        Row("Resources", $"{s.MemoryMb / 1024.0:0.0} GB RAM · {s.DiskFreeGb} GB free on /var");
        Row("Docker", s.Docker switch
        {
            { Installed: false } => "[grey]not installed[/]",
            { DaemonRunning: false } => "[yellow]installed, daemon stopped[/]",
            { ComposeWorks: false } => "[yellow]running, compose plugin missing[/]",
            _ => $"[green]ready[/] [grey]{Markup.Escape(s.Docker.Version ?? "")}[/]",
        });
        Row("Panel", DockerPanelService.IsInstalled
            ? $"[green]installed[/] [grey]port {config.PanelPort}{(ReverseProxyService.FindConfiguredDomain() is { } d ? " · " + Markup.Escape(d) : "")}[/]"
            : "[grey]not installed[/]");
        Row("Wings", WingsService.IsInstalled ? "[green]installed[/]" : "[grey]not installed[/]");

        return new Panel(grid)
            .Header($" {Theme.GradientText("this server", 0.2, bold: true)} ")
            .Border(BoxBorder.Rounded)
            .BorderStyle(new Style(Theme.Muted))
            .Padding(2, 1);
    }

    private static string EolBadge(SystemInfo s) => s.Eol switch
    {
        EolStatus.Eol => " [red bold]end of life[/]",
        EolStatus.Extended => $" [yellow]extended support only[/] [grey](standard ended {s.EolDate:yyyy-MM-dd})[/]",
        EolStatus.Warning => $" [yellow]support ends {s.EolDate:yyyy-MM-dd}[/]",
        _ => "",
    };

    /// <summary>Same gate as install.bash: refuse unsupported OS unless --skip-os-check, insist on 'yes' for EOL.</summary>
    public static bool PassesOsGate(SystemInfo s, InstallerOptions o)
    {
        if (!s.IsSupportedOs)
        {
            if (!o.SkipOsCheck)
            {
                AnsiConsole.Write(new Panel(new Markup(
                        $"This installer supports [bold]Debian 11–13[/] and [bold]Ubuntu 20.04–26.04[/].\n" +
                        $"Detected: [yellow]{Markup.Escape(s.OsPrettyName)}[/]\n\n" +
                        "[grey]Re-run with --skip-os-check to continue at your own risk.[/]"))
                    .Header("[red] unsupported operating system [/]").BorderColor(Theme.Bad).Border(BoxBorder.Rounded));
                return false;
            }
            AnsiConsole.MarkupLine("[yellow]⚠ OS check skipped (--skip-os-check). Unsupported systems get no support.[/]");
        }

        if (s.Eol == EolStatus.Eol)
        {
            AnsiConsole.Write(new Panel(new Markup(
                    $"[bold]{Markup.Escape(s.OsPrettyName)}[/] no longer receives security updates.\n" +
                    "FeatherPanel may not work and the host is exposed to known vulnerabilities.\n" +
                    "[bold]Upgrade the OS before installing.[/]"))
                .Header("[red] end of life [/]").BorderColor(Theme.Bad).Border(BoxBorder.Rounded));
            if (!Ask.TypeToConfirm("Continue anyway?", "yes")) return false;
            InstallLog.Warn($"User continued on EOL OS {s.OsPrettyName}");
        }
        return true;
    }

    /// <summary>
    /// OpenVZ/Virtuozzo and LXC usually can't run Docker. Instead of a hard stop: explain, then two buttons.
    /// A Proxmox LXC container works once nesting (and keyctl for unprivileged containers) is on.
    /// </summary>
    public static bool VirtualizationOk(SystemInfo s, InstallerOptions o, string component)
    {
        if (!s.IsIncompatibleVirtualization || o.SkipVirtCheck) return true;
        var lxc = s.Virtualization.StartsWith("lxc", StringComparison.OrdinalIgnoreCase);
        var body = lxc
            ? $"This server is an [bold]LXC container[/]. {Markup.Escape(component)} runs in Docker, which works in LXC only when the host allows nesting.\n\n" +
              "[bold]Proxmox:[/] CT → Options → Features → turn on [bold]nesting[/] (and [bold]keyctl[/] for unprivileged containers), then restart the CT.\n" +
              "[grey]Other hosts: ask your provider whether Docker is supported in their containers.[/]"
            : $"This server runs under [bold]{Markup.Escape(s.Virtualization)}[/], where Docker usually cannot run containers.\n" +
              "[grey]Use a KVM, VMware, Xen or Hyper-V VPS, or a dedicated server.[/]";
        AnsiConsole.Write(new Panel(new Markup(body + "\n\n[grey]Installs on unsupported virtualization get no support.[/]"))
            .Header($"[yellow] {(lxc ? "LXC container" : "incompatible virtualization")} [/]").BorderColor(Theme.Warn).Padding(1, 0).Border(BoxBorder.Rounded));
        if (!Theme.Interactive || o.Unattended)
        {
            AnsiConsole.MarkupLine("[grey]Re-run with --skip-virt-check to install anyway.[/]");
            return false;
        }
        var go = Ask.Confirm(lxc ? "Nesting is enabled; continue?" : $"Install on {s.Virtualization} anyway?", false, "Continue anyway", "Cancel", danger: true);
        if (go) InstallLog.Warn($"User continued on {s.Virtualization}");
        return go;
    }

    public static async Task DoctorAsync(SystemInfo s, InstallerConfig config)
    {
        AnsiConsole.Write(Card(s, config));
        Banner.Section("Health check");
        var (table, bad, warn) = await HealthTableAsync(s, config);
        AnsiConsole.Write(table);
        AnsiConsole.MarkupLine(bad > 0 ? $"[red]{bad} problem(s)[/], {warn} warning(s)" : warn > 0 ? $"[yellow]{warn} warning(s)[/]" : "[green]All good.[/]");
    }

    public static async Task<(IRenderable Table, int Bad, int Warn)> HealthTableAsync(SystemInfo s, InstallerConfig config, int? width = null)
    {
        // Narrow terminals: give the result column the room, the check name gets an ellipsis.
        var checkWidth = width is { } w && w < 90 ? Math.Max(14, w / 3) : 38;
        var table = new Table().Border(TableBorder.Simple).BorderColor(Theme.Muted).Expand()
            .AddColumn("")
            .AddColumn(new TableColumn("[grey]check[/]").NoWrap().Width(checkWidth))
            .AddColumn("[grey]result[/]");
        int bad = 0, warn = 0;
        void Add(bool? ok, string check, string result)
        {
            if (ok == false) bad++;
            if (ok == null) warn++;
            table.AddRow(ok switch { true => "[green]✓[/]", false => "[red]✗[/]", _ => "[yellow]![/]" }, check, result);
        }

        Add(s.IsSupportedOs, "Operating system", Markup.Escape(s.OsPrettyName));
        Add(s.Eol switch { EolStatus.Eol => false, EolStatus.Extended or EolStatus.Warning => null, _ => true },
            "Security support", s.EolDate is { } d ? $"until {d:yyyy-MM-dd}{(s.ExtendedEolDate is { } e ? $" (extended {e:yyyy-MM-dd})" : "")}" : "unknown");
        Add(!s.IsIncompatibleVirtualization, "Virtualization", Markup.Escape(s.Virtualization));
        Add(s.IsX64 || s.IsArm64 ? true : s.IsLegacyArm ? null : false, "CPU architecture",
            s.IsLegacyArm ? $"{s.Machine} (runs under QEMU emulation, slow)" : s.Machine);
        Add(s.MemoryMb >= 2000 ? true : s.MemoryMb >= 1000 ? null : false, "Memory", $"{s.MemoryMb} MB (2 GB recommended)");
        Add(s.DiskFreeGb >= 10 ? true : s.DiskFreeGb >= 5 ? null : false, "Free disk", $"{s.DiskFreeGb} GB (10 GB recommended)");
        Add(s.Docker.ComposeWorks ? true : s.Docker.Installed ? false : null, "Docker + compose",
            s.Docker.Installed ? Markup.Escape(s.Docker.Version ?? "") : "not installed yet");

        var upgradable = (await Shell.RunAsync("apt-get", new[] { "-s", "upgrade" })).Output.Split('\n').Count(l => l.StartsWith("Inst "));
        if (Apt.Available) Add(upgradable == 0 ? true : null, "Pending updates", upgradable == 0 ? "system is up to date" : $"{upgradable} packages can be upgraded");

        var listeners = IPGlobalProperties.GetIPGlobalProperties().GetActiveTcpListeners().Select(e => e.Port).ToHashSet();
        foreach (var port in new[] { 80, 443, config.PanelPort })
            Add(listeners.Contains(port) ? (port == config.PanelPort && DockerPanelService.IsInstalled ? true : null) : true, $"Port {port}",
                listeners.Contains(port) ? "in use (fine if it's FeatherPanel / your web server)" : "free");

        var (v4, v6) = await SystemInfo.DetectPublicIpsAsync();
        Add(v4 != null || v6 != null, "Public IP", $"{v4 ?? "no IPv4"} · {v6 ?? "no IPv6"}");

        if (ReverseProxyService.FindConfiguredDomain() is { } domain)
        {
            try
            {
                var addrs = (await Dns.GetHostAddressesAsync(domain)).Select(a => a.ToString()).ToList();
                var match = addrs.Contains(v4 ?? "-") || addrs.Contains(v6 ?? "-");
                Add(match ? true : null, $"DNS {Markup.Escape(domain)}", Markup.Escape(string.Join(", ", addrs.Take(3))) + (match ? "" : " (not this server; fine behind Cloudflare)"));
            }
            catch (Exception ex)
            {
                Add(false, $"DNS {Markup.Escape(domain)}", Markup.Escape(ex.Message));
            }
        }

        // Healthy certificates share one row so a server with many sites keeps the table short.
        var certs = CertificateService.List();
        var healthy = certs.Where(c => c.DaysLeft > 14).ToList();
        if (healthy.Count > 0)
            Add(true, healthy.Count == 1 ? $"TLS {Markup.Escape(healthy[0].Name)}" : $"TLS certificates ({healthy.Count})",
                healthy.Count == 1 ? $"expires in {healthy[0].DaysLeft} days" : $"all valid, soonest in {healthy.Min(c => c.DaysLeft)} days");
        foreach (var cert in certs.Where(c => c.DaysLeft <= 14))
            Add(cert.DaysLeft > 0 ? null : false, $"TLS {Markup.Escape(cert.Name)}",
                cert.DaysLeft > 0 ? $"expires in {cert.DaysLeft} days" : $"[red]expired {-cert.DaysLeft} days ago[/]");

        return (table, bad, warn);
    }
}
