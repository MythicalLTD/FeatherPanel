using System.Diagnostics;
using System.Text;

namespace FeatherCli.Installer.Core;

public sealed record ShellResult(int ExitCode, string Output)
{
    public bool Ok => ExitCode == 0;
}

/// <summary>Runs host commands. Output is streamed line by line to the log and to an optional callback.</summary>
public static class Shell
{
    public static readonly IReadOnlyDictionary<string, string> AptEnv = new Dictionary<string, string>
    {
        ["DEBIAN_FRONTEND"] = "noninteractive",
        ["APT_LISTCHANGES_FRONTEND"] = "none",
        ["NEEDRESTART_MODE"] = "a",
    };

    public static async Task<ShellResult> RunAsync(
        string file,
        IEnumerable<string> args,
        Action<string>? onLine = null,
        IReadOnlyDictionary<string, string>? env = null,
        string? workingDirectory = null,
        string? stdin = null,
        CancellationToken ct = default)
    {
        var argList = args.ToList();
        InstallLog.Info($"$ {file} {string.Join(' ', argList)}");

        var psi = new ProcessStartInfo(file)
        {
            RedirectStandardOutput = true,
            RedirectStandardError = true,
            RedirectStandardInput = true,
            UseShellExecute = false,
            WorkingDirectory = workingDirectory ?? Environment.CurrentDirectory,
        };
        foreach (var a in argList) psi.ArgumentList.Add(a);
        if (env != null)
            foreach (var (k, v) in env) psi.Environment[k] = v;

        Process process;
        try
        {
            process = Process.Start(psi) ?? throw new InvalidOperationException($"Could not start {file}");
        }
        catch (System.ComponentModel.Win32Exception ex)
        {
            InstallLog.Error($"{file}: {ex.Message}");
            return new ShellResult(127, ex.Message);
        }

        using (process)
        {
            var output = new StringBuilder();
            var gate = new object();

            void Handle(string? line)
            {
                if (line == null) return;
                lock (gate) output.AppendLine(line);
                InstallLog.Raw(line);
                onLine?.Invoke(line);
            }

            process.OutputDataReceived += (_, e) => Handle(e.Data);
            process.ErrorDataReceived += (_, e) => Handle(e.Data);
            process.BeginOutputReadLine();
            process.BeginErrorReadLine();

            if (stdin != null) await process.StandardInput.WriteAsync(stdin);
            process.StandardInput.Close();

            try
            {
                await process.WaitForExitAsync(ct);
            }
            catch (OperationCanceledException)
            {
                try { process.Kill(entireProcessTree: true); } catch { /* already gone */ }
                throw;
            }

            InstallLog.Info($"exit {process.ExitCode}");
            lock (gate) return new ShellResult(process.ExitCode, output.ToString());
        }
    }

    /// <summary>Runs a bash snippet. Use only for pipelines; prefer <see cref="RunAsync"/> with an argument list.</summary>
    public static Task<ShellResult> BashAsync(string script, Action<string>? onLine = null,
        IReadOnlyDictionary<string, string>? env = null, CancellationToken ct = default)
        => RunAsync("bash", new[] { "-c", script }, onLine, env, ct: ct);

    /// <summary>Runs a command attached to the user's terminal (for tools that ask questions themselves).</summary>
    public static async Task<int> RunInteractiveAsync(string file, IEnumerable<string> args,
        IReadOnlyDictionary<string, string>? env = null)
    {
        var argList = args.ToList();
        InstallLog.Info($"$ (interactive) {file} {string.Join(' ', argList)}");
        var psi = new ProcessStartInfo(file) { UseShellExecute = false };
        foreach (var a in argList) psi.ArgumentList.Add(a);
        if (env != null)
            foreach (var (k, v) in env) psi.Environment[k] = v;
        try
        {
            using var process = Process.Start(psi)!;
            await process.WaitForExitAsync();
            InstallLog.Info($"exit {process.ExitCode}");
            return process.ExitCode;
        }
        catch (System.ComponentModel.Win32Exception ex)
        {
            InstallLog.Error($"{file}: {ex.Message}");
            return 127;
        }
    }

    public static async Task<bool> SucceedsAsync(string file, params string[] args)
        => (await RunAsync(file, args)).Ok;

    public static bool CommandExists(string name)
    {
        var path = Environment.GetEnvironmentVariable("PATH") ?? "/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin";
        // Windows: PATH is ';'-separated and executables carry an extension (docker.exe, winget.exe).
        var names = OperatingSystem.IsWindows()
            ? (Environment.GetEnvironmentVariable("PATHEXT") ?? ".EXE;.CMD;.BAT").Split(';', StringSplitOptions.RemoveEmptyEntries).Select(e => name + e.ToLowerInvariant()).Prepend(name)
            : new[] { name };
        return path.Split(System.IO.Path.PathSeparator, StringSplitOptions.RemoveEmptyEntries)
            .Any(dir => names.Any(n => File.Exists(System.IO.Path.Combine(dir, n))));
    }

    public static async Task<bool> ServiceActiveAsync(string unit)
        => (await RunAsync("systemctl", new[] { "is-active", "--quiet", unit })).Ok;
}

public sealed class InstallerException(string message, string? hint = null) : Exception(message)
{
    public string? Hint { get; } = hint;
}
