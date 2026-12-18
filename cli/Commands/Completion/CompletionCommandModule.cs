using System.CommandLine;
using System.Reflection;

namespace FeatherCli.Commands.Completion;

/// <summary>
/// `feathercli completion bash|zsh|fish|powershell` prints a tab-completion script. Every script asks the
/// binary for suggestions through System.CommandLine's [suggest:position] directive, so they never go stale.
/// </summary>
public static class CompletionCommandModule
{
    private const string Names = "feathercli feathercli-dev";

    public static Command Create()
    {
        var shell = new Argument<string>("shell", "bash, zsh, fish or powershell");
        shell.AddCompletions("bash", "zsh", "fish", "powershell");
        var command = new Command("completion", "Print a tab-completion script for your shell")
        {
            shell,
        };
        command.Description =
            "Print a tab-completion script for your shell.\n\n" +
            "  bash        source <(feathercli completion bash)        (the .deb installs it already)\n" +
            "  zsh         source <(feathercli completion zsh)         (add to ~/.zshrc)\n" +
            "  fish        feathercli completion fish > ~/.config/fish/completions/feathercli.fish\n" +
            "  powershell  feathercli completion powershell | Out-String | Invoke-Expression   (add to $PROFILE)";
        command.SetHandler(ctx =>
        {
            var name = ctx.ParseResult.GetValueForArgument(shell).ToLowerInvariant();
            var script = name switch
            {
                "bash" => Bash(),
                "zsh" => "# zsh completion for feathercli (uses the bash completion through bashcompinit)\n" +
                         "autoload -U +X compinit && compinit\nautoload -U +X bashcompinit && bashcompinit\n" + Bash(),
                "fish" => Fish(),
                "powershell" or "pwsh" => PowerShell(),
                _ => null,
            };
            if (script == null)
            {
                Console.Error.WriteLine($"Unknown shell '{name}'. Use bash, zsh, fish or powershell.");
                ctx.ExitCode = 1;
                return;
            }
            Console.Out.Write(script);
        });
        return command;
    }

    /// <summary>The same file the .deb installs into /usr/share/bash-completion/completions.</summary>
    private static string Bash()
    {
        using var stream = Assembly.GetExecutingAssembly().GetManifestResourceStream("FeatherCli.Completion.feathercli.bash")
                           ?? throw new InvalidOperationException("bash completion resource missing");
        return new StreamReader(stream).ReadToEnd();
    }

    private static string Fish()
    {
        var lines = new List<string> { "# fish completion for feathercli and feathercli-dev" };
        foreach (var name in Names.Split(' '))
            lines.Add($"complete -c {name} -f -a '(set -l a (string replace -r \"^\\S+\\s*\" \"\" -- (commandline -cp)); " +
                      $"{name} \"[suggest:\"(string length -- \"$a\")\"]\" \"$a\" 2>/dev/null | string match -rv \"^/\")'");
        return string.Join('\n', lines) + "\n";
    }

    private static string PowerShell() => """
        # PowerShell completion for feathercli and feathercli-dev
        Register-ArgumentCompleter -Native -CommandName feathercli, feathercli-dev, feathercli.exe, feathercli-dev.exe -ScriptBlock {
            param($wordToComplete, $commandAst, $cursorPosition)
            $exe = $commandAst.CommandElements[0].ToString()
            $typed = $commandAst.ToString().Substring(0, [Math]::Min($commandAst.ToString().Length, $cursorPosition - $commandAst.Extent.StartOffset))
            $rest = $typed.Substring([Math]::Min($typed.Length, $exe.Length)).TrimStart()
            if ($wordToComplete -eq '' -and $typed.EndsWith(' ') -and -not $rest.EndsWith(' ') -and $rest.Length -gt 0) { $rest += ' ' }
            & $exe "[suggest:$($rest.Length)]" "$rest" 2>$null |
                Where-Object { $_ -notlike '/*' } |
                ForEach-Object { [System.Management.Automation.CompletionResult]::new($_, $_, 'ParameterValue', $_) }
        }

        """;
}
