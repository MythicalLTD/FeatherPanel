using FeatherCli.Installer.Services;

namespace FeatherCli.Tests;

public class BackupProgressTests
{
    [Fact]
    public void ReadsRcharFromProcIo()
    {
        const string io = "rchar: 410632486\nwchar: 1234\nsyscr: 10\nsyscw: 2\nread_bytes: 0\n";
        Assert.Equal(410632486, PanelBackupService.ParseRchar(io));
        Assert.Null(PanelBackupService.ParseRchar("wchar: 5\n"));
    }

    [Fact]
    public void OwnProcessCountsReads() =>
        Assert.True(PanelBackupService.ReadBytes(Environment.ProcessId) > 0);

    [Fact]
    public void MeasuresAFolder()
    {
        using var dir = new TempDir();
        File.WriteAllBytes(Path.Combine(dir.Path, "a.bin"), new byte[1000]);
        Directory.CreateDirectory(Path.Combine(dir.Path, "sub"));
        File.WriteAllBytes(Path.Combine(dir.Path, "sub", "b.bin"), new byte[234]);
        var size = PanelBackupService.Measure(dir.Path);
        Assert.Equal(1234, size.Bytes);
        Assert.Equal(2, size.Files);
    }
}
