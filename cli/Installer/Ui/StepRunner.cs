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
                Console.WriteLine($"    {Symbol(_steps[i].State)} {_steps[i].State.ToString().ToLowerInvariant()} ({Format(_steps[i].Elapsed)})");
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

    private IRenderable Render()
    {
        var finished = _steps.Count(s => s.State is StepState.Done or StepState.Skipped or StepState.Warned);
        var width = Math.Clamp(AnsiConsole.Profile.Width, 60, 110);
        var rows = new List<IRenderable>
        {
            new Markup($"  {Theme.GradientText(_title, _frame / 60.0, bold: true)}  [grey]{Format(_clock.Elapsed)}[/]"),
            new Markup("  " + ProgressBar(finished, _steps.Count, width - 20)),
            new Text(""),
        };

        foreach (var step in _steps)
        {
            var icon = step.State switch
            {
                StepState.Running => $"[{Theme.Hex(Theme.At(_frame / 25.0))}]{Theme.SpinnerFrames[_frame % Theme.SpinnerFrames.Length]}[/]",
                _ => Symbol(step.State),
            };
            var title = step.State switch
            {
                StepState.Pending => $"[grey]{Markup.Escape(step.Title)}[/]",
                StepState.Running => $"[bold]{Markup.Escape(step.Title)}[/]",
                StepState.Failed => $"[red]{Markup.Escape(step.Title)}[/]",
                _ => Markup.Escape(step.Title),
            };
            var note = string.IsNullOrEmpty(step.Note) ? "" : $" [grey]· {Markup.Escape(Truncate(step.Note!, width - step.Title.Length - 20))}[/]";
            var elapsed = step.State == StepState.Running ? step.Timer?.Elapsed ?? TimeSpan.Zero : step.Elapsed;
            var time = step.State is StepState.Pending ? "" : $" [grey]{Format(elapsed)}[/]";
            rows.Add(new Markup($"  {icon} {title}{note}{time}"));
        }

        string[] tail;
        lock (_gate) tail = _tail.ToArray();
        if (tail.Length > 0 && _steps.Any(s => s.State == StepState.Running))
        {
            var body = string.Join("\n", tail.Select(l => $"[grey]{Markup.Escape(Truncate(l, width - 8))}[/]"));
            rows.Add(new Text(""));
            rows.Add(new Panel(new Markup(body))
                .Header("[grey] output [/]")
                .Border(BoxBorder.Rounded)
                .BorderStyle(new Style(Theme.Muted))
                .Padding(1, 0)
                .Expand());
        }
        return new Padder(new Rows(rows), new Padding(0, 0));
    }

    private string ProgressBar(int done, int total, int width)
    {
        width = Math.Clamp(width, 10, 70);
        var ratio = total == 0 ? 1 : (double)done / total;
        var filled = (int)Math.Round(ratio * width);
        var sb = new System.Text.StringBuilder();
        for (var i = 0; i < width; i++)
        {
            if (i < filled)
                sb.Append($"[{Theme.Hex(Theme.At(i / (double)width * 0.5 - _frame / 40.0))}]━[/]");
            else if (i == filled && done < total)
                sb.Append($"[{Theme.Hex(Theme.At(_frame / 20.0))}]╸[/]");
            else
                sb.Append("[grey23]━[/]");
        }
        sb.Append($" [bold]{(int)(ratio * 100),3}%[/] [grey]{done}/{total}[/]");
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
            AnsiConsole.Write(new Panel(new Rows(body)).Header("[red] failed [/]").BorderColor(Theme.Bad).Expand());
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
