using FeatherCli.Installer.Platform;
using FeatherCli.Installer.Services;

namespace FeatherCli.Tests;

public class ServiceControlTests
{
    private const string Show = """
        Id=nginx.service
        LoadState=loaded
        ActiveState=active
        SubState=running
        MemoryCurrent=18874368
        CPUUsageNSec=1000000000
        UnitFileState=enabled
        ActiveEnterTimestamp=Sun 2026-12-13 08:00:00 UTC

        Id=featherwings.service
        LoadState=loaded
        ActiveState=failed
        SubState=failed
        MemoryCurrent=[not set]
        CPUUsageNSec=[not set]
        UnitFileState=disabled
        ActiveEnterTimestamp=

        Id=apache2.service
        LoadState=not-found
        ActiveState=inactive
        SubState=dead

        Id=certbot.timer
        LoadState=loaded
        ActiveState=active
        SubState=waiting
        UnitFileState=enabled
        ActiveEnterTimestamp=
        """;

    [Fact]
    public void Parses_units_and_skips_missing_ones()
    {
        var rows = ServiceControl.ParseShow(Show, new DateTime(2026, 12, 13, 10, 30, 0, DateTimeKind.Utc));
        Assert.Equal(new[] { "nginx.service", "featherwings.service", "certbot.timer" }, rows.Select(r => r.Name));

        var nginx = rows[0];
        Assert.True(nginx.Running);
        Assert.Equal("nginx", nginx.ShortName);
        Assert.Equal(18874368, nginx.MemoryBytes);
        Assert.True(nginx.EnabledAtBoot);
        Assert.Contains("up 2h 30m", nginx.Detail);
        Assert.Equal("web server", nginx.Description);

        var wings = rows[1];
        Assert.False(wings.Running);
        Assert.Equal("failed", wings.State);
        Assert.Null(wings.MemoryBytes);
        Assert.False(wings.EnabledAtBoot);

        Assert.True(rows[2].IsTimer);
    }

    [Fact]
    public void Cpu_is_the_share_of_one_core_between_two_samples()
    {
        var t0 = new DateTime(2026, 12, 13, 10, 0, 0, DateTimeKind.Utc);
        static string Sample(long ns) => $"Id=cpu-test-{nameof(Cpu_is_the_share_of_one_core_between_two_samples)}.service\nLoadState=loaded\nActiveState=active\nSubState=running\nCPUUsageNSec={ns}\n";
        var first = ServiceControl.ParseShow(Sample(5_000_000_000), t0);
        Assert.Null(first[0].CpuPercent);
        // 500 ms of CPU over 2 s of wall time = 25 % of one core.
        var second = ServiceControl.ParseShow(Sample(5_500_000_000), t0.AddSeconds(2));
        Assert.Equal(25, second[0].CpuPercent!.Value, 3);
    }

    [Theory]
    [InlineData("120MiB", 120L * 1024 * 1024)]
    [InlineData("1.5GiB", 1610612736L)]
    [InlineData("512kB", 512_000L)]
    [InlineData("12B", 12L)]
    [InlineData(" 2 MB", 2_000_000L)]
    public void Parses_docker_sizes(string text, long bytes) => Assert.Equal(bytes, ServiceControl.ParseSize(text));

    [Theory]
    [InlineData("")]
    [InlineData("--")]
    [InlineData("12 parsecs")]
    public void Unparsable_sizes_are_null(string text) => Assert.Null(ServiceControl.ParseSize(text));

    [Theory]
    [InlineData("1.25%", 1.25)]
    [InlineData("0.00%", 0)]
    [InlineData("250%", 250)]
    public void Parses_docker_percentages(string text, double value) => Assert.Equal(value, ServiceControl.ParsePercent(text));

    [Fact]
    public void Containers_map_from_compose_stats()
    {
        var rows = ServiceControl.Containers(new[]
        {
            new ContainerStat("mysql", "running", "Up 3 hours", "mariadb:11", "0.50%", "120MiB"),
            new ContainerStat("frontend", "exited", "Exited (1) 2 minutes ago", "featherpanel:latest", "", ""),
        }).ToList();
        Assert.True(rows[0].Running);
        Assert.Equal(0.5, rows[0].CpuPercent);
        Assert.Equal(120L * 1024 * 1024, rows[0].MemoryBytes);
        Assert.False(rows[1].Running);
        Assert.Null(rows[1].CpuPercent);
        Assert.Equal("Container:frontend", rows[1].Key);
    }

    [Fact]
    public void Timestamps_in_utc_and_garbage()
    {
        Assert.True(ServiceControl.TryParseSystemdTime("Sun 2026-12-13 08:00:01 UTC", out var t));
        Assert.Equal(new DateTime(2026, 12, 13, 8, 0, 1, DateTimeKind.Utc), t);
        Assert.False(ServiceControl.TryParseSystemdTime("", out _));
        Assert.False(ServiceControl.TryParseSystemdTime("n/a", out _));
    }

    [Theory]
    [InlineData(45, "45m")]
    [InlineData(150, "2h 30m")]
    [InlineData(60 * 26, "1d 2h")]
    public void Uptime_reads_naturally(int minutes, string expected) =>
        Assert.Equal(expected, ServiceControl.Uptime(TimeSpan.FromMinutes(minutes)));
}

public class OffsiteTargetTests
{
    [Theory]
    [InlineData("backup@10.0.0.5:/srv/featherpanel")]
    [InlineData("root@backup.example.com:/var/backups/")]
    [InlineData("  user_1@host:/x  ")]
    public void Accepts_user_host_absolute_path(string target) => Assert.Null(OffsiteService.ValidateTarget(target));

    [Theory]
    [InlineData("host:/srv")]
    [InlineData("user@host:relative/path")]
    [InlineData("user@host")]
    [InlineData("user@host:/path with space")]
    [InlineData("user@host:/path'quote")]
    public void Rejects_anything_else(string target) => Assert.NotNull(OffsiteService.ValidateTarget(target));
}
