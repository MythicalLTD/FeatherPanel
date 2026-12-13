using System.Diagnostics;
using FeatherCli.Installer.Core;
using Spectre.Console;
using Spectre.Console.Rendering;

namespace FeatherCli.Installer.Ui;

public enum StepState { Pending, Running, Done, Skipped, Failed, Warned }

public sealed class InstallStep(string title, Func<StepContext, Task> run)
{
    public string Title { get; } = title;
    public Func<StepContext, Task> Run { get; } = run;

    /// <summary>A failure is reported as a warning and the plan carries on.</summary>
    public bool Optional { get; init; }

    public StepState State { get; internal set; } = StepState.Pending;
    public string? Note { get; internal set; }
    public TimeSpan Elapsed { get; internal set; }

    /// <summary>How far the running step is (0–1), when it can tell. Moves the progress bar inside a long step.</summary>
    public double? Fraction { get; internal set; }
    internal Stopwatch? Timer { get; set; }
}

public sealed class StepSkippedException(string reason) : Exception(reason);

public sealed class StepContext
{
    private readonly StepRunner _runner;
    private readonly InstallStep _step;

    internal StepContext(StepRunner runner, InstallStep step)
    {
        _runner = runner;
        _step = step;
    }

    /// <summary>Feed a line of command output into the live output pane.</summary>
    public void Log(string line) => _runner.PushOutput(line);

    /// <summary>Short status shown next to the step title (e.g. "pulling 3/5 images").</summary>
    public void Note(string note) => _step.Note = note;

    /// <summary>Progress inside this step, 0–1. The bar fills between this step's start and end.</summary>
    public void Progress(double fraction) => _step.Fraction = Math.Clamp(double.IsFinite(fraction) ? fraction : 0, 0, 1);

    public void Warn(string message)
    {
        _runner.Warnings.Add($"{_step.Title}: {message}");
        InstallLog.Warn(message);
    }

    public void Info(string message)
    {
        _runner.PushOutput("» " + message);
        InstallLog.Info(message);
    }

    public static void Skip(string reason) => throw new StepSkippedException(reason);
}

/// <summary>
/// Runs a list of steps under a live dashboard: progress bar, checklist with spinners and timings,
/// and a scrolling tail of whatever the current command prints. Prints plain lines when there's no TTY.
/// </summary>
public sealed class StepRunner
{
    private const int TailLines = 7;
    private readonly string _title;
    private readonly List<InstallStep> _steps;
    private readonly Queue<string> _tail = new();
    private readonly List<string> _failureOutput = new();
    private readonly object _gate = new();
    private readonly Stopwatch _clock = new();
    private int _frame;

    public List<string> Warnings { get; } = new();
    public Exception? Failure { get; private set; }

    /// <summary>Offer the support log upload when a step fails (off for checks that are expected to fail).</summary>
    public bool OfferSupport { get; init; } = true;
    public InstallStep? FailedStep { get; private set; }

    public StepRunner(string title, IEnumerable<InstallStep> steps)
    {
        _title = title;
        _steps = steps.ToList();
    }

    internal void PushOutput(string line)
    {
        line = line.Replace("\t", "  ").TrimEnd();
        if (line.Length == 0) return;
        // apt/docker redraw progress with \r; keep the newest segment only.
        var cr = line.LastIndexOf('\r');
        if (cr >= 0) line = line[(cr + 1)..];
        lock (_gate)
        {
            _tail.Enqueue(line);
            while (_tail.Count > TailLines) _tail.Dequeue();
            _failureOutput.Add(line);
            if (_failureOutput.Count > 40) _failureOutput.RemoveAt(0);
        }
        if (!Theme.Interactive) Console.WriteLine($"    │ {line}");
    }

    public async Task<bool> RunAsync()
    {
        InstallLog.Info($"=== {_title} ===");
        _clock.Start();

        if (!Theme.Interactive)
        {
            for (var i = 0; i < _steps.Count; i++)
            {
                Console.WriteLine($"[{i + 1}/{_steps.Count}] {_steps[i].Title}");
                if (!await ExecuteAsync(_steps[i])) break;
                AnsiConsole.MarkupLine($"    {Symbol(_steps[i].State)} {_steps[i].State.ToString().ToLowerInvariant()} ({Format(_steps[i].Elapsed)})");
            }
        }
        else
        {
            await AnsiConsole.Live(Render())
                .AutoClear(false)
                .Overflow(VerticalOverflow.Ellipsis)
                .Cropping(VerticalOverflowCropping.Top)
                .StartAsync(async ctx =>
                {
                    foreach (var step in _steps)
                    {
                        lock (_gate) _tail.Clear();
                        var work = ExecuteAsync(step);
                        while (!work.IsCompleted)
                        {
                            _frame++;
                            ctx.UpdateTarget(Render());
                            await Task.WhenAny(work, Task.Delay(80));
                        }
                        if (!await work) break;
                    }
                    lock (_gate) _tail.Clear();
                    ctx.UpdateTarget(Render());
                });
        }

        _clock.Stop();
        PrintSummary();
        if (Failure != null && OfferSupport)
            await Services.SupportService.OfferUploadAsync($"{_title} → {FailedStep?.Title}: {Failure.Message}");
        return Failure == null;
    }

    private async Task<bool> ExecuteAsync(InstallStep step)
    {
        step.State = StepState.Running;
        lock (_gate) _failureOutput.Clear();
        InstallLog.Info($"--- step: {step.Title}");
        var sw = Stopwatch.StartNew();
        step.Timer = sw;
        try
        {
            await Task.Run(() => step.Run(new StepContext(this, step)));
            step.State = StepState.Done;
        }
        catch (StepSkippedException skip)
        {
            step.State = StepState.Skipped;
            step.Note = skip.Message;
        }
        catch (Exception ex) when (step.Optional)
        {
            step.State = StepState.Warned;
            step.Note = ex.Message;
            Warnings.Add($"{step.Title}: {ex.Message}");
            InstallLog.Warn($"{step.Title} (optional) failed: {ex}");
        }
        catch (Exception ex)
        {
            step.State = StepState.Failed;
            step.Note = ex.Message;
            Failure = ex;
            FailedStep = step;
            InstallLog.Error($"{step.Title} failed: {ex}");
        }
        step.Elapsed = sw.Elapsed;
        return step.State != StepState.Failed;
    }

    /// <summary>
    /// One rounded card: title and clock in the header, a progress bar, numbered steps with their times in a
    /// right-hand column (the running one highlighted), and the live command output at the bottom.
    /// </summary>
    private IRenderable Render()
    {
        var finished = _steps.Count(s => s.State is StepState.Done or StepState.Skipped or StepState.Warned);
        var failed = _steps.Any(s => s.State == StepState.Failed);
        var width = Math.Clamp(AnsiConsole.Profile.Width - 2, 60, 118);
        var inner = width - 4;
        var running = _steps.FirstOrDefault(s => s.State == StepState.Running);

        var rows = new List<IRenderable>
        {
            new Text(""),
            new Markup(ProgressBar(finished + (running?.Fraction ?? 0), finished, _steps.Count, inner - 15, failed)),
            new Text(""),
        };

        var numberWidth = _steps.Count >= 10 ? 2 : 1;
        for (var i = 0; i < _steps.Count; i++)
        {
            var step = _steps[i];
            var number = $"[grey35]{(i + 1).ToString().PadLeft(numberWidth)}[/]";
            var icon = step.State switch
            {
                StepState.Running => $"[{Theme.Hex(Theme.At(_frame / 25.0))}]{Theme.SpinnerFrames[_frame % Theme.SpinnerFrames.Length]}[/]",
                _ => Symbol(step.State),
            };
            var titleRoom = Math.Max(12, inner - 14 - numberWidth);
            var note = string.IsNullOrEmpty(step.Note) ? "" : Truncate(step.Note!, Math.Max(0, titleRoom - step.Title.Length - 3));
            var title = step.State switch
            {
                StepState.Pending => $"[grey50]{Markup.Escape(step.Title)}[/]",
                StepState.Running => $"[bold {Theme.Hex(Theme.Accent)}]{Markup.Escape(step.Title)}[/]",
                StepState.Failed => $"[bold red]{Markup.Escape(step.Title)}[/]",
                StepState.Skipped => $"[grey]{Markup.Escape(step.Title)}[/]",
                _ => Markup.Escape(step.Title),
            };
            if (note.Length > 0) title += $" [grey]· {Markup.Escape(note)}[/]";
            var elapsed = step.State == StepState.Running ? step.Timer?.Elapsed ?? TimeSpan.Zero : step.Elapsed;
            var time = step.State switch
            {
                StepState.Pending => "",
                StepState.Running => step.Fraction is { } f ? $"[grey]{(int)(f * 100),3}%[/]  [bold]{Format(elapsed)}[/]" : $"[bold]{Format(elapsed)}[/]",
                StepState.Skipped => "[grey]skipped[/]",
                _ => $"[grey]{Format(elapsed)}[/]",
            };
            // Pad by hand so every time lines up at the card's right edge.
            var used = numberWidth + 3 + Markup.Remove(title).Length + Markup.Remove(time).Length;
            var gap = new string(' ', Math.Max(1, inner - 1 - used));
            var line = $"{number} {icon} {title}{gap}{time}";
            rows.Add(new Markup(step.State == StepState.Running ? $"[on grey15]{line}[/]" : line).Overflow(Overflow.Crop));
        }

        string[] tail;
        lock (_gate) tail = _tail.ToArray();
        if (running != null)
        {
            rows.Add(new Text(""));
            var lines = new List<IRenderable>();
            // Fixed height so the card does not jump while commands print.
            for (var i = 0; i < TailLines; i++)
            {
                var line = i < tail.Length ? tail[i] : "";
                var bar = i < tail.Length ? $"[{Theme.Hex(Theme.At(i / (double)TailLines / 2 + _frame / 90.0))}]▎[/]" : "[grey19]▎[/]";
                lines.Add(new Markup($"{bar} [grey]{Markup.Escape(Truncate(line, inner - 8))}[/]"));
            }
            rows.Add(new Panel(new Rows(lines))
                .Header($" [grey]output ·[/] [bold]{Markup.Escape(Truncate(running.Title, inner - 20))}[/] ")
                .Border(BoxBorder.Rounded)
                .BorderStyle(new Style(Theme.Muted))
                .Padding(1, 0)
                .Expand());
        }

        var border = failed ? Theme.Bad : finished == _steps.Count ? Theme.Good : Theme.Accent;
        var clock = $"[grey]{Format(_clock.Elapsed)}[/]";
        return new Panel(new Rows(rows))
        {
            Width = width,
            Header = new PanelHeader($" {Theme.GradientText("◆ " + _title, _frame / 60.0, bold: true)}  {clock} "),
            Border = BoxBorder.Rounded,
            BorderStyle = new Style(border),
            Padding = new Padding(1, 0, 1, 0),
        };
    }

    private string ProgressBar(double progress, int done, int total, int width, bool failed)
    {
        width = Math.Clamp(width, 10, 90);
        var ratio = total == 0 ? 1 : Math.Clamp(progress / total, 0, 1);
        var filled = (int)Math.Round(ratio * width);
        var sb = new System.Text.StringBuilder();
        for (var i = 0; i < width; i++)
        {
            if (i < filled)
                sb.Append(failed ? "[red]█[/]" : $"[{Theme.Hex(Theme.At(i / (double)width * 0.5 - _frame / 40.0))}]█[/]");
            else if (i == filled && done < total && !failed)
                sb.Append($"[{Theme.Hex(Theme.At(_frame / 20.0))}]{(_frame / 4 % 2 == 0 ? "▓" : "▒")}[/]");
            else
                sb.Append("[grey19]█[/]");
        }
        sb.Append($"  [bold]{(int)(ratio * 100),3}%[/] [grey]{done}/{total}[/]");
        return sb.ToString();
    }

    private void PrintSummary()
    {
        AnsiConsole.WriteLine();
        if (Failure != null && FailedStep != null)
        {
            string[] output;
            lock (_gate) output = _failureOutput.TakeLast(15).ToArray();
            var body = new List<IRenderable>
            {
                new Markup($"[bold red]{Markup.Escape(FailedStep.Title)}[/] failed: {Markup.Escape(Failure.Message)}"),
            };
            if (Failure is InstallerException { Hint: { } hint })
                body.Add(new Markup($"[yellow]Hint:[/] {Markup.Escape(hint)}"));
            if (output.Length > 0)
            {
                body.Add(new Text(""));
                body.Add(new Markup("[grey]Last output:[/]"));
                body.AddRange(output.Select(l => new Markup($"[grey]  {Markup.Escape(l)}[/]")));
            }
            body.Add(new Text(""));
            body.Add(new Markup($"[grey]Full log: {Markup.Escape(InstallLog.Path)}[/]"));
            AnsiConsole.Write(new Panel(new Rows(body)).Header("[bold red] ✗ failed [/]").Border(BoxBorder.Rounded).BorderColor(Theme.Bad).Padding(1, 0).Expand());
        }
        else if (Theme.Interactive)
        {
            var skipped = _steps.Count(s => s.State == StepState.Skipped);
            var extra = (skipped > 0 ? $" · {skipped} skipped" : "") + (Warnings.Count > 0 ? $" · {Warnings.Count} warning{(Warnings.Count == 1 ? "" : "s")}" : "");
            AnsiConsole.MarkupLine($"  {Theme.Fill(Warnings.Count > 0 ? Theme.Warn : Theme.Good, $" {(Warnings.Count > 0 ? "⚠" : "✓")} done ")} [bold]{Markup.Escape(_title)}[/] [grey]in {Format(_clock.Elapsed)} · {_steps.Count} steps{extra}[/]");
        }

        foreach (var w in Warnings)
            AnsiConsole.MarkupLine($"  [yellow]⚠[/] {Markup.Escape(w)}");
    }

    private static string Symbol(StepState s) => s switch
    {
        StepState.Done => "[green]✓[/]",
        StepState.Skipped => "[grey]–[/]",
        StepState.Warned => "[yellow]⚠[/]",
        StepState.Failed => "[red]✗[/]",
        _ => "[grey]○[/]",
    };

    private static string Format(TimeSpan t) => t.TotalMinutes >= 1 ? $"{(int)t.TotalMinutes}m{t.Seconds:00}s" : $"{t.TotalSeconds:0.0}s";

    private static string Truncate(string s, int max) => max <= 1 || s.Length <= max ? s : s[..(max - 1)] + "…";
}
