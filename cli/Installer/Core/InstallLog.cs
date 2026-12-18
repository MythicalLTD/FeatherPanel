namespace FeatherCli.Installer.Core;

/// <summary>Appends to the same install.log the bash installer uses, so support uploads keep working.</summary>
public static class InstallLog
{
    private static readonly object Gate = new();
    private static bool _disabled;
    private static readonly AsyncLocal<bool> Muted = new();

    /// <summary>Silences the log for the current async flow, e.g. the TUI's read-only status probes.</summary>
    public static IDisposable Mute()
    {
        var previous = Muted.Value;
        Muted.Value = true;
        return new Restore(() => Muted.Value = previous);
    }

    private sealed class Restore(Action undo) : IDisposable
    {
        public void Dispose() => undo();
    }

    public static string Path => InstallerPaths.LogFile;

    public static void Write(string level, string message)
    {
        if (_disabled || Muted.Value) return;
        try
        {
            lock (Gate)
            {
                Directory.CreateDirectory(System.IO.Path.GetDirectoryName(Path)!);
                File.AppendAllText(Path, $"{DateTime.Now:yyyy-MM-dd HH:mm:ss} [{level}] {Services.SupportService.Redact(message)}{Environment.NewLine}");
            }
        }
        catch (Exception)
        {
            // Not root or read-only filesystem: keep going without a log file.
            _disabled = true;
        }
    }

    public static void Info(string message) => Write("INFO", message);
    public static void Warn(string message) => Write("WARN", message);
    public static void Error(string message) => Write("ERROR", message);
    public static void Raw(string line) => Write("OUT", line);
}
