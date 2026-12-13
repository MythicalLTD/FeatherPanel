using FeatherCli.Installer.Platform;
using FeatherCli.Installer.Ui;
using Spectre.Console;
using Spectre.Console.Rendering;

namespace FeatherCli.Installer.Tui.Pages;

/// <summary>Every panel container and FeatherPanel-related systemd unit in one list, with live CPU and memory.</summary>
public sealed class ServicesPage(AppState app) : TuiPage(app)
{
    public override string Title => "Services";
    public override string Icon => "⚙";
    public override string Subtitle => "containers · systemd";
    public override TimeSpan RefreshEvery => TimeSpan.FromSeconds(5);

    private IReadOnlyList<ServiceRow> _rows = Array.Empty<ServiceRow>();
    private readonly Dictionary<string, History> _cpu = new();
    private string? _selectedKey;

    public override int ItemCount => _rows.Count;
    private ServiceRow? Current => _rows.Count == 0 ? null : _rows[Math.Clamp(Selected, 0, _rows.Count - 1)];

    public override Badge Badge =>
        _rows.Count == 0 ? Badge.None
        : _rows.Any(r => r.State == "failed" || (r.Kind == ServiceKind.Container && !r.Running)) ? Badge.Bad
        : Badge.Good;

    protected override async Task LoadAsync()
    {
        _selectedKey = Current?.Key ?? _selectedKey;
        var containers = ServiceControl.Containers(await LiveStats.PanelContainersAsync());
        var units = await ServiceControl.UnitsAsync();
        var rows = containers.Concat(units).ToList();
        foreach (var r in rows)
        {
            if (!_cpu.TryGetValue(r.Key, out var h)) _cpu[r.Key] = h = new History(40);
            h.Add(r.CpuPercent ?? 0);
        }
        _rows = rows;
        // Keep the same service highlighted when rows come and go.
        var again = rows.FindIndex(r => r.Key == _selectedKey);
        if (again >= 0) Selected = again;
    }

    private static string Glyph(ServiceRow r) => r.Kind == ServiceKind.Container ? "◫" : r.IsTimer ? "◷" : "⚙";

    public override int? ItemAt(IReadOnlyList<string> lines, int y)
    {
        for (var i = 0; i < _rows.Count; i++)
            if (lines[y].Contains($"{Glyph(_rows[i])} {_rows[i].ShortName} ") || lines[y].TrimEnd().EndsWith($"{Glyph(_rows[i])} {_rows[i].ShortName}"))
                return i;
        return null;
    }

    private static string StateMarkup(ServiceRow r) => r.State switch
    {
        "active" when r.IsTimer => "[green]● scheduled[/]",
        "running" or "active" => "[green]● running[/]",
        "failed" => "[red]● failed[/]",
        "activating" or "reloading" or "restarting" => "[yellow]● starting[/]",
        "exited" when r.Kind == ServiceKind.Container => "[red]● exited[/]",
        _ => r.Kind == ServiceKind.Container ? $"[red]● {Markup.Escape(r.State)}[/]" : "[grey]○ stopped[/]",
    };

    public override IRenderable Render(RenderContext ctx)
    {
        if (_rows.Count == 0)
            return new Markup("[grey]No panel containers or FeatherPanel services on this machine yet. Install the panel or a daemon and they show up here.[/]");

        var wide = ctx.Width >= 80;
        var accent = Theme.Hex(Theme.Accent);
        var table = new Table().Border(TableBorder.Simple).BorderColor(ItemsFocused ? Theme.Accent : Theme.Muted).Expand()
            .AddColumn(new TableColumn("").Width(1).NoWrap())
            .AddColumn(new TableColumn("[grey]service[/]").NoWrap())
            .AddColumn(new TableColumn("[grey]state[/]").NoWrap())
            .AddColumn(new TableColumn("[grey]cpu[/]").NoWrap())
            .AddColumn(new TableColumn("[grey]memory[/]").RightAligned().NoWrap());
        if (wide) table.AddColumn(new TableColumn("[grey]details[/]").NoWrap());

        var nameWidth = Math.Clamp(_rows.Max(r => r.ShortName.Length) + 2, 12, 30);
        ServiceKind? group = null;
        for (var i = 0; i < _rows.Count; i++)
        {
            var r = _rows[i];
            if (r.Kind != group)
            {
                group = r.Kind;
                var heading = r.Kind == ServiceKind.Container ? "panel containers" : "systemd";
                var cells0 = new List<string> { "", $"[grey35]{heading.ToUpperInvariant()}[/]", "", "", "" };
                if (wide) cells0.Add("");
                table.AddRow(cells0.ToArray());
            }
            var sel = i == Selected;
            var marker = sel ? $"[{Theme.Hex(Theme.At(ctx.Frame / 30.0))}]▶[/]" : " ";
            var name = $"{Glyph(r)} {r.ShortName}";
            var nameMarkup = sel ? $"[bold {accent}]{Markup.Escape(name)}[/]" : $"[bold]{Markup.Escape(name)}[/]";
            var cpu = r.CpuPercent is { } c && r.Running
                ? $"{Draw.Spark(_cpu.GetValueOrDefault(r.Key)?.Values ?? Array.Empty<double>(), 8, Math.Max(5, _cpu[r.Key].Max * 1.2), ctx.Frame / 120.0)} {c,5:0.0}%"
                : "[grey]        —[/]";
            var mem = r.MemoryBytes is { } m && r.Running ? ServiceControl.Size(m) : "[grey]—[/]";
            var cells = new List<string> { marker, nameMarkup, StateMarkup(r), cpu, mem };
            if (wide)
            {
                var boot = r.Kind == ServiceKind.Unit && r.EnabledAtBoot == false && !r.IsTimer ? " · [yellow]off at boot[/]" : "";
                var detail = $"{(r.Description.Length > 0 ? r.Description + " · " : "")}{r.Detail}";
                cells.Add($"[grey]{Markup.Escape(Draw.Clip(detail, Math.Max(10, ctx.Width - nameWidth - 50)))}[/]{boot}");
            }
            table.AddRow(cells.ToArray());
        }

        var running = _rows.Count(r => r.Running);
        var down = _rows.Where(r => r.State == "failed" || (r.Kind == ServiceKind.Container && !r.Running)).ToList();
        var summary = down.Count == 0
            ? $"[green]●[/] [grey]{running}/{_rows.Count} running · CPU is the share of one core[/]"
            : $"[red]●[/] {down.Count} down: {Markup.Escape(string.Join(", ", down.Select(d => d.ShortName)))} [grey]· pick it and press s to start, l for its logs[/]";
        return new Rows(table, new Markup(summary));
    }

    public override IReadOnlyList<TuiAction> Actions
    {
        get
        {
            if (Current is not { } r) return Array.Empty<TuiAction>();
            var list = new List<TuiAction>();
            if (r.Running)
            {
                list.Add(new('r', $"Restart {r.ShortName}", () => ServiceControl.ControlAsync(r, "restart")) { Quick = true });
                list.Add(new('t', $"Stop {r.ShortName}", async () =>
                {
                    var critical = r.Name is "docker.service" || r.Kind == ServiceKind.Container;
                    if (!Ask.Confirm($"Stop {r.ShortName}?{(critical ? " The panel goes offline until it is started again." : "")}", false,
                            "Stop", "Keep running", danger: true))
                        throw new PromptCancelledException();
                    await ServiceControl.ControlAsync(r, "stop");
                }, r.Kind == ServiceKind.Container ? "panel goes offline" : null, Danger: true) { Quick = true });
            }
            else
            {
                list.Add(new('s', $"Start {r.ShortName}", () => ServiceControl.ControlAsync(r, "start")) { Quick = true });
            }
            if (!r.IsTimer)
            {
                var (file, args) = ServiceControl.LogsCommand(r);
                list.Add(new('l', "Follow logs", () => Ops.FollowAsync(file, args), "Ctrl+C to return") { Quick = true });
            }
            if (r.Kind == ServiceKind.Unit && r.EnabledAtBoot is { } enabled)
                list.Add(new('b', enabled ? "Don't start at boot" : "Start at boot", () => ServiceControl.SetBootAsync(r, !enabled),
                    enabled ? "systemctl disable" : "systemctl enable") { Quick = true });
            return list;
        }
    }
}
