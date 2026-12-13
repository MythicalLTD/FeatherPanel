using Spectre.Console;

namespace FeatherCli.Installer.Ui;

public sealed record Choice<T>(T Value, string Label, string? Hint = null);

/// <summary>
/// Prompts that degrade to defaults when there's no terminal (CI, `curl | bash` handoff without a TTY)
/// so automated installs never hang waiting for input.
/// </summary>
public static class Ask
{
    /// <summary>FEATHERCLI_SIMPLE_PROMPTS=1 falls back to plain Spectre prompts (screen readers, odd terminals).</summary>
    private static bool Rich => Environment.GetEnvironmentVariable("FEATHERCLI_SIMPLE_PROMPTS") is not ("1" or "true" or "yes");

    /// <summary>Pick from a list. Without a terminal the first choice is used.</summary>
    public static T Select<T>(string title, IReadOnlyList<Choice<T>> choices) =>
        Select(title, choices, choices[0].Value, highlightFallback: false);

    /// <summary>Pick from a list, with the cursor starting on (and non-interactive runs using) <paramref name="fallback"/>.</summary>
    public static T Select<T>(string title, IReadOnlyList<Choice<T>> choices, T fallback) =>
        Select(title, choices, fallback, highlightFallback: true);

    private static T Select<T>(string title, IReadOnlyList<Choice<T>> choices, T fallback, bool highlightFallback)
    {
        if (!Theme.Interactive)
        {
            var pick = fallback;
            AnsiConsole.MarkupLine($"[grey]{Markup.Escape(title)} → {Markup.Escape(Label(choices, pick))} (non-interactive default)[/]");
            return pick;
        }

        if (Rich)
        {
            var start = highlightFallback ? Math.Max(0, choices.ToList().FindIndex(c => EqualityComparer<T>.Default.Equals(c.Value, fallback))) : 0;
            return Widgets.Select(title, choices, start);
        }

        var prompt = new SelectionPrompt<Choice<T>>()
            .Title($"[bold]{Markup.Escape(title)}[/]")
            .PageSize(12)
            .HighlightStyle(new Style(Theme.Accent, decoration: Decoration.Bold))
            .UseConverter(c => c.Hint == null
                ? Markup.Escape(c.Label)
                : $"{Markup.Escape(c.Label)} [grey]{Markup.Escape(c.Hint)}[/]")
            .AddChoices(choices);
        if (highlightFallback)
        {
            var def = choices.FirstOrDefault(c => EqualityComparer<T>.Default.Equals(c.Value, fallback));
            if (def != null) prompt.DefaultValue(def);
        }

        var result = AnsiConsole.Prompt(prompt);
        AnsiConsole.MarkupLine($"[grey]{Markup.Escape(title)}[/] [bold]{Markup.Escape(result.Label)}[/]");
        return result.Value;
    }

    public static string Text(string title, string? fallback = null, Func<string, string?>? validate = null)
    {
        if (!Theme.Interactive)
        {
            if (fallback == null)
                throw new InvalidOperationException($"'{title}' needs an answer, but there is no terminal to ask on.");
            return fallback;
        }

        if (Rich) return Widgets.Text(title, fallback, validate, secret: false);

        var prompt = new TextPrompt<string>($"[bold]{Markup.Escape(title)}[/]")
            .PromptStyle(new Style(Theme.Accent));
        if (fallback != null) prompt.DefaultValue(fallback).ShowDefaultValue();
        if (validate != null)
            prompt.Validate(v => validate(v.Trim()) is { } err ? ValidationResult.Error($"[red]{Markup.Escape(err)}[/]") : ValidationResult.Success());
        return AnsiConsole.Prompt(prompt).Trim();
    }

    public static string Secret(string title)
    {
        if (!Theme.Interactive)
            throw new InvalidOperationException($"'{title}' needs an answer, but there is no terminal to ask on.");
        if (Rich) return Widgets.Text(title, null, v => v.Length == 0 ? "Required" : null, secret: true);
        return AnsiConsole.Prompt(new TextPrompt<string>($"[bold]{Markup.Escape(title)}[/]").Secret('•')).Trim();
    }

    /// <summary>A checkbox list. Without a terminal the values in <paramref name="on"/> are kept.</summary>
    public static List<T> Toggles<T>(string title, IReadOnlyList<Choice<T>> choices, IEnumerable<T> on)
    {
        var set = new HashSet<T>(on);
        if (!Theme.Interactive) return choices.Where(c => set.Contains(c.Value)).Select(c => c.Value).ToList();
        if (Rich) return Widgets.Toggles(title, choices, set);
        var prompt = new MultiSelectionPrompt<Choice<T>>()
            .Title($"[bold]{Markup.Escape(title)}[/]")
            .UseConverter(c => c.Hint == null ? Markup.Escape(c.Label) : $"{Markup.Escape(c.Label)} [grey]{Markup.Escape(c.Hint)}[/]")
            .NotRequired()
            .AddChoices(choices);
        foreach (var c in choices.Where(c => set.Contains(c.Value))) prompt.Select(c);
        return AnsiConsole.Prompt(prompt).Select(c => c.Value).ToList();
    }

    /// <summary>
    /// A new password, typed twice, with a live strength meter. <paramref name="validate"/> adds rules on top of the
    /// length check.
    /// </summary>
    public static string NewPassword(string title, int minLength = 8, Func<string, string?>? validate = null)
    {
        if (!Theme.Interactive)
            throw new InvalidOperationException($"'{title}' needs an answer, but there is no terminal to ask on.");
        string? Check(string v) => v.Length < minLength ? $"At least {minLength} characters" : validate?.Invoke(v);
        while (true)
        {
            var first = Rich
                ? Widgets.Text(title, null, Check, secret: true, live: v => v.Length == 0 ? "[grey]type a password[/]" : PasswordMeter.Markup(v))
                : AnsiConsole.Prompt(new TextPrompt<string>($"[bold]{Markup.Escape(title)}[/]").Secret('•')
                    .Validate(v => Check(v) is { } e ? ValidationResult.Error($"[red]{Markup.Escape(e)}[/]") : ValidationResult.Success()));
            var again = Rich
                ? Widgets.Text("Type it again", null, null, secret: true)
                : AnsiConsole.Prompt(new TextPrompt<string>("[bold]Type it again[/]").Secret('•'));
            if (again == first) return first;
            AnsiConsole.MarkupLine($" [{Theme.Hex(Theme.Bad)}]✗[/] [grey]The two passwords differ. Once more.[/]");
        }
    }

    public static bool Confirm(string title, bool fallback) => Confirm(title, fallback, "Yes", "No");

    /// <summary>Two buttons with custom labels, e.g. "I agree" / "Decline". <paramref name="danger"/> draws the yes button red.</summary>
    public static bool Confirm(string title, bool fallback, string yesLabel, string noLabel, bool danger = false)
    {
        if (!Theme.Interactive) return fallback;
        if (Rich) return Widgets.Confirm(title, fallback, yesLabel, noLabel, danger);
        return AnsiConsole.Prompt(new ConfirmationPrompt($"[bold]{Markup.Escape(title)}[/]") { DefaultValue = fallback });
    }

    /// <summary>For destructive actions: the user has to type the word, a stray Enter is not enough.</summary>
    public static bool TypeToConfirm(string title, string word)
    {
        if (!Theme.Interactive) return false;
        if (Rich) return Widgets.Text($"{title} (type '{word}')", null, null, secret: false, danger: true) == word;
        var answer = AnsiConsole.Prompt(new TextPrompt<string>($"[bold red]{Markup.Escape(title)}[/] [grey](type '{word}')[/]").AllowEmpty());
        return answer.Trim() == word;
    }

    public static void Pause(string message = "Press Enter to continue")
    {
        if (!Theme.Interactive) return;
        if (Rich)
        {
            Widgets.Pause(message.Replace("Enter", "any key"));
            return;
        }
        AnsiConsole.Markup($"[grey]{Markup.Escape(message)}…[/]");
        Console.ReadLine();
    }

    public static string? Domain(string value) =>
        System.Text.RegularExpressions.Regex.IsMatch(value,
            @"^(?=.{1,253}$)(?!-)([a-zA-Z0-9-]{1,63}(?<!-)\.)+[a-zA-Z]{2,63}$")
            ? null
            : "Enter a full domain name such as panel.example.com (no http://, no path).";

    public static string? Email(string value) =>
        System.Text.RegularExpressions.Regex.IsMatch(value, @"^[^@\s]+@[^@\s]+\.[^@\s]+$") ? null : "Enter a valid email address.";

    private static string Label<T>(IReadOnlyList<Choice<T>> choices, T value) =>
        choices.FirstOrDefault(c => EqualityComparer<T>.Default.Equals(c.Value, value))?.Label ?? value?.ToString() ?? "";
}
