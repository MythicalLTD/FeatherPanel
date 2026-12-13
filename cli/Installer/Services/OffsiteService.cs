using System.Text.RegularExpressions;
using FeatherCli.Installer.Core;
using FeatherCli.Installer.Platform;

namespace FeatherCli.Installer.Services;

/// <summary>
/// Off-site copies of backups to another server over SSH (rsync, falling back to scp).
/// Uses its own key (/root/.ssh/featherpanel_backup) so it never depends on an agent or a passphrase.
/// Settings live in .featherpanel.conf: BACKUP_REMOTE=user@host:/path and BACKUP_REMOTE_PORT.
/// </summary>
public static partial class OffsiteService
{
    public const string KeyPath = "/root/.ssh/featherpanel_backup";

    [GeneratedRegex(@"^(?<user>[a-z_][a-z0-9_.-]*)@(?<host>[A-Za-z0-9.:\[\]-]+):(?<path>/[^\s'""]*)$")]
    private static partial Regex TargetPattern();

    public sealed record Target(string User, string Host, string Path, int Port)
    {
        public string Login => $"{User}@{Host}";
        public override string ToString() => $"{User}@{Host}:{Path}{(Port != 22 ? $" (port {Port})" : "")}";
    }

    public static string? ValidateTarget(string value) =>
        TargetPattern().IsMatch(value.Trim()) ? null : "Use user@host:/absolute/path, e.g. backup@10.0.0.5:/srv/featherpanel";

    public static Target? Configured(InstallerConfig config)
    {
        var m = TargetPattern().Match(config.Get("BACKUP_REMOTE").Trim());
        if (!m.Success) return null;
        var port = int.TryParse(config.Get("BACKUP_REMOTE_PORT", "22"), out var p) && p is > 0 and < 65536 ? p : 22;
        return new Target(m.Groups["user"].Value, m.Groups["host"].Value, m.Groups["path"].Value.TrimEnd('/'), port);
    }

    private static string[] SshOptions(Target t) =>
        new[] { "-i", KeyPath, "-p", t.Port.ToString(), "-o", "BatchMode=yes", "-o", "StrictHostKeyChecking=accept-new", "-o", "ConnectTimeout=15" };

    /// <summary>Creates the dedicated key if missing; returns the public key to put on the remote.</summary>
    public static async Task<string> EnsureKeyAsync(Action<string> log)
    {
        if (!File.Exists(KeyPath))
        {
            Directory.CreateDirectory("/root/.ssh");
            Unix.Chmod("/root/.ssh", UnixFileMode.UserRead | UnixFileMode.UserWrite | UnixFileMode.UserExecute);
            var r = await Shell.RunAsync("ssh-keygen", new[] { "-t", "ed25519", "-N", "", "-f", KeyPath, "-C", $"featherpanel-backup@{Environment.MachineName}" }, log);
            if (!r.Ok) throw new InstallerException("Could not create the SSH key.", "Is openssh-client installed?");
        }
        return (await File.ReadAllTextAsync(KeyPath + ".pub")).Trim();
    }

    /// <summary>Logs in with the key and checks the folder can be created and written.</summary>
    public static async Task TestAsync(Target t, Action<string> log)
    {
        var probe = $".featherpanel-write-test-{Environment.ProcessId}";
        var r = await Shell.RunAsync("ssh", SshOptions(t).Concat(new[]
        {
            t.Login, $"mkdir -p '{t.Path}' && touch '{t.Path}/{probe}' && rm -f '{t.Path}/{probe}' && df -h '{t.Path}' | tail -1",
        }), log);
        if (r.Ok) return;
        if (r.Output.Contains("Permission denied", StringComparison.OrdinalIgnoreCase))
            throw new InstallerException($"{t.Login} refused the key.", $"Add the public key ({KeyPath}.pub) to ~/.ssh/authorized_keys of {t.User} on {t.Host}.");
        throw new InstallerException($"Could not write to {t}.", r.Output.Split('\n', StringSplitOptions.RemoveEmptyEntries).LastOrDefault());
    }

    /// <summary>Copies one archive (and its .meta.json) to the remote folder.</summary>
    public static async Task CopyAsync(Target t, string file, Action<string> log, Action<string> note)
    {
        if (!File.Exists(KeyPath)) throw new InstallerException("No off-site SSH key yet.", "Set up the off-site target first (Backups → Off-site).");
        await Shell.RunAsync("ssh", SshOptions(t).Concat(new[] { t.Login, $"mkdir -p '{t.Path}'" }), log);

        var files = new List<string> { file };
        var meta = file.EndsWith(".tar.gz") ? file[..^".tar.gz".Length] + ".meta.json" : null;
        if (meta != null && File.Exists(meta)) files.Add(meta);

        if (!Shell.CommandExists("rsync") && Apt.Available) await Apt.EnsureAsync(new[] { "rsync" }, log);
        if (Shell.CommandExists("rsync"))
        {
            var ssh = "ssh " + string.Join(' ', SshOptions(t));
            var args = new List<string> { "-a", "--partial", "--info=progress2", "-e", ssh };
            args.AddRange(files);
            args.Add($"{t.Login}:{t.Path}/");
            var r = await Shell.RunAsync("rsync", args, line =>
            {
                log(line);
                var m = Regex.Match(line, @"(\d+)%\s+(\S+/s)");
                if (m.Success) note($"{m.Groups[1].Value}% · {m.Groups[2].Value}");
            });
            if (r.Ok) return;
            // The remote may not have rsync; scp needs nothing there.
            if (!r.Output.Contains("command not found") && !r.Output.Contains("rsync: not found") && r.ExitCode != 12)
                throw new InstallerException("rsync failed.", r.Output.Split('\n', StringSplitOptions.RemoveEmptyEntries).LastOrDefault());
            log("rsync is not available on the remote; using scp");
        }

        var scpArgs = new List<string> { "-i", KeyPath, "-P", t.Port.ToString(), "-o", "BatchMode=yes", "-o", "StrictHostKeyChecking=accept-new" };
        scpArgs.AddRange(files);
        scpArgs.Add($"{t.Login}:{t.Path}/");
        note("scp");
        var s = await Shell.RunAsync("scp", scpArgs, log);
        if (!s.Ok) throw new InstallerException("Copying the backup off-site failed.", s.Output.Split('\n', StringSplitOptions.RemoveEmptyEntries).LastOrDefault());
    }

    /// <summary>Remote listing for the TUI: names and sizes of featherpanel archives already there.</summary>
    public static async Task<IReadOnlyList<string>> RemoteListAsync(Target t)
    {
        var r = await Shell.RunAsync("ssh", SshOptions(t).Concat(new[] { t.Login, $"ls -1 '{t.Path}' 2>/dev/null | grep -E '\\.tar\\.gz$' || true" }));
        return r.Ok ? r.Output.Split('\n', StringSplitOptions.RemoveEmptyEntries | StringSplitOptions.TrimEntries) : Array.Empty<string>();
    }
}
