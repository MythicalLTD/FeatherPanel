using FeatherCli.Installer.Core;

namespace FeatherCli.Installer.Platform;

public static class Apt
{
    private static readonly string[] DpkgKeepConfig =
        { "-o", "Dpkg::Options::=--force-confdef", "-o", "Dpkg::Options::=--force-confold" };

    public static bool Available => Shell.CommandExists("apt-get") && Shell.CommandExists("dpkg");

    public static async Task<bool> IsInstalledAsync(string package)
    {
        var r = await Shell.RunAsync("dpkg-query", new[] { "-W", "-f=${Status}", package });
        return r.Ok && r.Output.Contains("install ok installed");
    }

    public static async Task UpdateAsync(Action<string>? onLine = null)
    {
        var r = await Shell.RunAsync("apt-get", new[] { "update" }, onLine, Shell.AptEnv);
        if (!r.Ok) throw new InstallerException("apt-get update failed.", $"Check {InstallLog.Path} for details.");
    }

    public static async Task UpgradeAsync(Action<string>? onLine = null)
    {
        var r = await Shell.RunAsync("apt-get", new[] { "upgrade", "-y" }.Concat(DpkgKeepConfig), onLine, Shell.AptEnv);
        if (!r.Ok) InstallLog.Warn("apt-get upgrade reported issues; continuing.");
    }

    /// <summary>Installs only the packages that are missing. Returns the ones it installed.</summary>
    public static async Task<IReadOnlyList<string>> EnsureAsync(IEnumerable<string> packages, Action<string>? onLine = null)
    {
        var missing = new List<string>();
        foreach (var p in packages)
            if (!await IsInstalledAsync(p)) missing.Add(p);
        if (missing.Count == 0) return missing;

        var r = await Shell.RunAsync("apt-get",
            new[] { "install", "-y" }.Concat(DpkgKeepConfig).Concat(missing), onLine, Shell.AptEnv);
        if (!r.Ok)
            throw new InstallerException($"Could not install: {string.Join(", ", missing)}",
                $"Run 'apt-get install {string.Join(' ', missing)}' by hand to see the error.");
        return missing;
    }

    public static async Task RemoveAsync(string package, Action<string>? onLine = null)
        => await Shell.RunAsync("apt-get", new[] { "remove", "-y", package }, onLine, Shell.AptEnv);

    /// <summary>Adds apt.mythicalsystems.org (Wings, Quilld, Tail, FeatherCLI packages).</summary>
    public static async Task EnsureMythicalRepoAsync(Action<string>? onLine = null)
    {
        const string repo = "https://apt.mythicalsystems.org/repository/MythicalSystems/";
        const string keyring = "/etc/apt/keyrings/mythicalsystems.gpg";
        const string list = "/etc/apt/sources.list.d/mythicalsystems.list";
        const UnixFileMode readable = UnixFileMode.UserRead | UnixFileMode.UserWrite |
            UnixFileMode.GroupRead | UnixFileMode.OtherRead;

        var architecture = await Shell.RunAsync("dpkg", new[] { "--print-architecture" });
        var targets = await Shell.RunAsync("apt-get", new[]
        {
            "indextargets", "--no-release-info", "--format", "$(REPO_URI) $(RELEASE) $(COMPONENT) $(IDENTIFIER) $(ARCHITECTURE)",
        });
        if (!architecture.Ok || !targets.Ok)
            throw new InstallerException("Could not read the APT configuration.", $"Check {InstallLog.Path} for details.");

        var arch = architecture.Output.Trim();
        var source = $"deb [arch={arch} signed-by={keyring}] {repo} stable main";
        var httpRepo = "http" + repo["https".Length..];
        var configured = targets.Output.Split('\n').Any(line =>
            line == $"{repo} stable main Packages {arch}" || line == $"{httpRepo} stable main Packages {arch}");
        if (configured)
        {
            const string message = "Using the existing MythicalSystems APT repository.";
            InstallLog.Info(message);
            onLine?.Invoke(message);
        }

        var keyFile = new FileInfo(keyring);
        if ((!keyFile.Exists || keyFile.Length == 0) &&
            (!configured || (File.Exists(list) && File.ReadLines(list).Contains(source))))
        {
            await EnsureAsync(new[] { "ca-certificates", "curl", "gnupg" }, onLine);
            Directory.CreateDirectory("/etc/apt/keyrings");
            var tempKey = $"{keyring}.{Guid.NewGuid():N}";
            try
            {
                var key = await Shell.BashAsync(
                    $"set -o pipefail; curl -fsSL https://apt.mythicalsystems.org/repository/keys/public.gpg | gpg --batch --dearmor > {tempKey}",
                    onLine);
                if (!key.Ok) throw new InstallerException("Could not import the MythicalSystems APT key.");
                Unix.Chmod(tempKey, readable);
                File.Move(tempKey, keyring, overwrite: true);
            }
            finally
            {
                File.Delete(tempKey);
            }
        }

        if (!configured)
        {
            var tempList = $"{list}.{Guid.NewGuid():N}";
            try
            {
                await File.WriteAllTextAsync(tempList, source + "\n");
                Unix.Chmod(tempList, readable);
                File.Move(tempList, list, overwrite: true);
            }
            finally
            {
                File.Delete(tempList);
            }
        }

        var update = await Shell.RunAsync("apt-get", new[] { "update", "-qq" }, onLine, Shell.AptEnv);
        if (!update.Ok) throw new InstallerException("apt-get update failed.", $"Check {InstallLog.Path} for details.");
    }
}
