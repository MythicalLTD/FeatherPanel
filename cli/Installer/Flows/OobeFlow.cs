using System.Text.RegularExpressions;
using FeatherCli.Installer.Core;
using FeatherCli.Installer.Services;
using FeatherCli.Installer.Ui;
using Spectre.Console;
using Spectre.Console.Rendering;

namespace FeatherCli.Installer.Flows;

/// <summary>What the first-run setup collected, and what it changed.</summary>
public sealed class OobeAnswers
{
    public string PanelName { get; set; } = "FeatherPanel";
    public string PanelUrl { get; set; } = "";
    public string? SupportUrl { get; set; }
    public string Timezone { get; set; } = "UTC";

    /// <summary>True when the panel had no account and this run creates the first one (it becomes the root admin).</summary>
    public bool CreateAccount { get; set; }
    public string Username { get; set; } = "";
    public string Email { get; set; } = "";
    public string FirstName { get; set; } = "";
    public string LastName { get; set; } = "";
    public string Password { get; set; } = "";

    public HashSet<string> Enabled { get; set; } = new();
    public bool Registration { get; set; }
    public bool Telemetry { get; set; } = true;

    /// <summary>The settings PATCH body: every key the wizard owns, as the panel stores them ("true"/"false").</summary>
    public Dictionary<string, string> Settings()
    {
        var map = new Dictionary<string, string>
        {
            ["app_name"] = PanelName,
            ["app_url"] = PanelUrl,
            ["app_timezone"] = Timezone,
            ["registration_enabled"] = Registration ? "true" : "false",
            ["telemetry"] = Telemetry ? "true" : "false",
        };
        if (!string.IsNullOrWhiteSpace(SupportUrl)) map["app_support_url"] = SupportUrl!;
        foreach (var f in OobeFlow.Features) map[f.Key] = Enabled.Contains(f.Key) ? "true" : "false";
        return map;
    }
}

/// <summary>
/// First-run setup in the terminal: the panel's name and address, the first admin account, which parts of the panel
/// are on, then one apply step. Runs right after an install, from the control center, or as `feathercli install setup`.
/// The panel's own web wizard covers the rest (mail, captcha, logos) and stays closed once this finishes.
/// </summary>
public static class OobeFlow
{
    public sealed record Feature(string Key, string Label, string Hint);

    public static readonly Feature[] Features =
    {
        new("module_game_enabled", "Game servers", "Wings nodes, servers, spells"),
        new("module_web_enabled", "Web hosting", "webspaces through FeatherQuilld"),
        new("module_vds_enabled", "Virtual servers", "VPS through FeatherTail / Proxmox"),
        new("ticket_system_enabled", "Support tickets", ""),
        new("knowledgebase_enabled", "Knowledge base", "articles for your users"),
        new("status_page_enabled", "Status page", "public uptime page"),
    };

    private static readonly string[] StepNames = { "Panel", "Admin", "Features", "Review" };

    private static bool Animate => Theme.Interactive && InstallerOptions.Env("FEATHERCLI_NO_ANIMATION") == null;

    /// <summary>Asks first, then runs. Used right after an install.</summary>
    public static async Task<OobeAnswers?> OfferAsync(InstallerConfig config, string? url)
    {
        var unattended = InstallerOptions.Env("FP_ADMIN_PASSWORD") != null;
        if (!Theme.Interactive && !unattended)
        {
            AnsiConsole.MarkupLine("[grey]Finish setup later with:[/] feathercli install setup [grey](or set FP_ADMIN_* to do it during the install)[/]");
            return null;
        }
        if (!unattended && !Ask.Confirm("Set up the panel now? (admin account, name, features; about a minute)", true)) return null;
        return await RunAsync(config, url);
    }

    /// <summary>
    /// For the control center: a setup that stops without creating anything (the API didn't answer, the account was
    /// rejected) is reported as a failure there, not as done.
    /// </summary>
    public static async Task RunFromDashboardAsync(InstallerConfig config)
    {
        if (await RunAsync(config, null) == null)
            throw new InstallerException("First-run setup did not finish, so nothing was saved.",
                $"The reason is shown above and in {InstallLog.Path}. Press g on the Overview to try again.");
    }

    public static async Task<OobeAnswers?> RunAsync(InstallerConfig config, string? url)
    {
        await IntroAsync();

        using var api = new PanelApi(config.PanelPort);
        var ready = false;
        await Waiting("Waking the panel up", async note => ready = await api.WaitReadyAsync(TimeSpan.FromMinutes(4), note));
        if (!ready)
        {
            Fail("The panel API doesn't answer on 127.0.0.1:" + config.PanelPort + ".",
                "Check the containers on the Services page, then run: feathercli install setup");
            return null;
        }

        var settings = await api.PublicSettingsAsync();
        var counts = await PanelDb.CountsAsync();
        var hasUsers = counts?.Users > 0;
        string S(string key, string fallback = "") => settings.TryGetValue(key, out var v) && !string.IsNullOrWhiteSpace(v) ? v : fallback;

        if (!hasUsers && S("turnstile_enabled") == "true")
        {
            Fail("A captcha is turned on, so the first account can't be made from the terminal.",
                $"Open {Markup.Escape(url ?? S("app_url", "the panel"))} and register there; the first account becomes the admin.");
            return null;
        }

        var a = new OobeAnswers
        {
            PanelName = S("app_name", "FeatherPanel"),
            PanelUrl = BestUrl(url, S("app_url")),
            SupportUrl = S("app_support_url") is { Length: > 0 } su && su != "https://discord.mythical.systems" ? su : null,
            Timezone = S("app_timezone") is { Length: > 0 } tz && tz != "UTC" ? tz : HostTimezone(),
            CreateAccount = !hasUsers,
            Registration = S("registration_enabled", "true") == "true" && hasUsers,
            Telemetry = S("telemetry", "true") == "true",
            Enabled = Features.Select(f => f.Key).ToHashSet(),
        };

        if (InstallerOptions.Env("FP_ADMIN_PASSWORD") is { } unattendedPassword)
        {
            if (!FromEnvironment(a, unattendedPassword)) return null;
        }
        else if (!Ask_(a, hasUsers))
            return null;

        var ok = await ApplyAsync(api, a);
        if (!ok) return null;
        InstallLog.Info($"First-run setup finished: {a.PanelName} at {a.PanelUrl}");
        await FinaleAsync(a);
        return a;
    }

    // ---- questions ----------------------------------------------------------------------------

    private static bool Ask_(OobeAnswers a, bool hasUsers)
    {
        Rail(0);
        Card("Name your panel", "This is what people see in the browser tab, emails and the sidebar.");
        a.PanelName = Ask.Text("Panel name", a.PanelName, v => v.Length is < 1 or > 64 ? "1–64 characters" : null);
        a.PanelUrl = Ask.Text("Address people use to open it", a.PanelUrl, UrlError).TrimEnd('/');
        a.Timezone = Ask.Text("Time zone", a.Timezone, v => TimezoneValid(v) ? null : "Use a name like Europe/Berlin or UTC");
        var support = Ask.Text("Support link (Discord, website; Enter to skip)", a.SupportUrl ?? "-",
            v => v is "-" or "" || UrlError(v) == null ? null : "A full URL starting with https://, or - to skip");
        a.SupportUrl = support is "-" or "" ? null : support;

        Rail(1);
        if (!hasUsers)
        {
            Card("Create your admin account", "The first account on a new panel gets every permission. Keep it for yourself.");
            a.FirstName = Ask.Text("First name", null, NameError);
            a.LastName = Ask.Text("Last name", null, NameError);
            a.Username = Ask.Text("Username", Suggest(a.FirstName), v => Regex.IsMatch(v, "^[a-zA-Z0-9_]{3,64}$") ? null : "3–64 letters, digits or _");
            a.Email = Ask.Text("Email", null, Ask.Email);
            a.Password = Ask.NewPassword("Password", 8, v => PasswordMeter.Score(v) == 0 ? "Too easy to guess; add length or mix in digits and symbols" : null);
        }
        else
        {
            Card("Sign in as an admin", "This panel already has accounts, so settings are saved as one of its admins.");
            a.Username = Ask.Text("Username or email", null, v => v.Length >= 3 ? null : "Required");
            a.Password = Ask.Secret("Password");
        }

        Rail(2);
        Card("Pick what the panel offers", "Turn off what you don't sell; menus for it disappear. Everything can be changed later under Admin → Settings.");
        a.Enabled = Ask.Toggles("Features", Features.Select(f => new Choice<string>(f.Key, f.Label, f.Hint.Length > 0 ? f.Hint : null)).ToList(), a.Enabled).ToHashSet();
        a.Registration = Ask.Confirm("Let people create accounts on their own?", a.Registration, "Open sign-up", "Invite only");
        a.Telemetry = Ask.Confirm("Send anonymous usage stats to help the FeatherPanel team?", a.Telemetry, "Sure", "No thanks");

        Rail(3);
        AnsiConsole.Write(Review(a));
        // Cancel here is a cancel, not a failure: callers report it as such.
        if (!Ask.Confirm("Apply this setup?", true, "Apply", "Cancel")) throw new PromptCancelledException();
        return true;
    }

    private static bool FromEnvironment(OobeAnswers a, string password)
    {
        string E(string key, string fallback) => InstallerOptions.Env(key) ?? fallback;
        a.PanelName = E("FP_PANEL_NAME", a.PanelName);
        a.PanelUrl = E("FP_PANEL_URL", a.PanelUrl).TrimEnd('/');
        a.Timezone = E("FP_PANEL_TIMEZONE", a.Timezone);
        a.SupportUrl = InstallerOptions.Env("FP_PANEL_SUPPORT_URL") ?? a.SupportUrl;
        a.Username = E("FP_ADMIN_USERNAME", "admin");
        a.Email = E("FP_ADMIN_EMAIL", "");
        a.FirstName = E("FP_ADMIN_FIRST_NAME", "Panel");
        a.LastName = E("FP_ADMIN_LAST_NAME", "Admin");
        a.Password = password;
        if (InstallerOptions.Env("FP_PANEL_FEATURES") is { } list)
            a.Enabled = list.Split(',', StringSplitOptions.RemoveEmptyEntries | StringSplitOptions.TrimEntries)
                .Select(FeatureKey).OfType<string>().ToHashSet();
        if (InstallerOptions.Env("FP_REGISTRATION") is { } reg) a.Registration = reg is "yes" or "true" or "1";
        var problem = !Regex.IsMatch(a.Username, "^[a-zA-Z0-9_]{3,64}$") ? "FP_ADMIN_USERNAME must be 3–64 letters, digits or _"
            : Ask.Email(a.Email) != null ? "FP_ADMIN_EMAIL is missing or not an email address"
            : password.Length < 8 ? "FP_ADMIN_PASSWORD needs at least 8 characters"
            : NameError(a.FirstName) != null || NameError(a.LastName) != null ? "FP_ADMIN_FIRST_NAME / FP_ADMIN_LAST_NAME need 3–64 characters"
            : UrlError(a.PanelUrl) != null ? "FP_PANEL_URL must be a full URL such as https://panel.example.com"
            : !TimezoneValid(a.Timezone) ? "FP_PANEL_TIMEZONE must be a name like Europe/Berlin or UTC"
            : null;
        if (problem != null)
        {
            Fail(problem, "Fix the answer and run: feathercli install setup");
            return false;
        }
        AnsiConsole.MarkupLine($"[grey]First-run setup from FP_ADMIN_* / FP_PANEL_*: {Markup.Escape(a.Username)} · {Markup.Escape(a.PanelName)}[/]");
        return true;
    }

    // ---- apply --------------------------------------------------------------------------------

    /// <summary>An account error the person can fix by changing one answer.</summary>
    private sealed class AccountRejected(PanelApi.Result result) : Exception(result.Message)
    {
        public PanelApi.Result Result { get; } = result;
    }

    private static async Task<bool> ApplyAsync(PanelApi api, OobeAnswers a)
    {
        for (var attempt = 1; ; attempt++)
        {
            var runner = new StepRunner("Setting up " + a.PanelName, Steps(api, a)) { OfferSupport = false };
            if (await runner.RunAsync())
            {
                a.Password = "";
                return true;
            }
            // Fixable answers (taken username, weak password) are asked again; everything else stops here.
            if (runner.Failure is not AccountRejected { Result: var r } || !Theme.Interactive || attempt >= 5 || !Reask(a, r)) return false;
        }
    }

    private static List<InstallStep> Steps(PanelApi api, OobeAnswers a) => new()
    {
        new(a.CreateAccount ? $"Create admin account {a.Username}" : $"Sign in as {a.Username}", async ctx =>
        {
            if (!api.SignedIn)
            {
                var r = a.CreateAccount
                    ? await api.RegisterAsync(a.Username, a.Email, a.Password, a.FirstName, a.LastName)
                    : await api.LoginAsync(a.Username, a.Password);
                if (!r.Ok)
                {
                    if (Fixable(r, a.CreateAccount) != null) throw new AccountRejected(r);
                    throw new InstallerException($"{(a.CreateAccount ? "Account" : "Sign-in")} failed: {r.Message}", Advice(r));
                }
                if (r.Data?["requires_email_verification"]?.GetValue<bool>() == true)
                    throw new InstallerException("The account needs email verification before it can sign in.",
                        "Verify it from the email, then run: feathercli install setup");
                if (!api.SignedIn)
                    throw new InstallerException("The panel did not start a session.",
                        a.CreateAccount ? "The account exists; run feathercli install setup again and sign in." : "If two-factor sign-in is on, finish the setup in the browser.");
            }
            ctx.Note(a.CreateAccount ? "root admin" : "signed in");
        }),
        new("Save panel settings", async ctx =>
        {
            var settings = a.Settings();
            var r = await api.SaveSettingsAsync(settings);
            if (!r.Ok) throw new InstallerException($"The panel refused the settings: {r.Message}", Advice(r));
            ctx.Note($"{settings.Count} settings");
        }),
        new("Close the web setup wizard", async ctx =>
        {
            var r = await api.CompleteSetupAsync();
            if (!r.Ok) ctx.Warn($"The web wizard will still open once: {r.Message}");
        }) { Optional = true },
    };

    /// <summary>Which answer a register/login error points at, or null when changing an answer won't help.</summary>
    public static string? Fixable(PanelApi.Result r, bool creating) => r.Code switch
    {
        "USERNAME_ALREADY_EXISTS" or "INVALID_USERNAME_FORMAT" when creating => "username",
        "EMAIL_ALREADY_EXISTS" or "INVALID_EMAIL_ADDRESS" when creating => "email",
        "PASSWORD_POLICY_VIOLATION" when creating => "password",
        "INVALID_DATA_LENGTH" when creating => "names",
        "INVALID_CREDENTIALS" or "INVALID_USERNAME_OR_EMAIL" when !creating => "login",
        _ => null,
    };

    private static bool Reask(OobeAnswers a, PanelApi.Result r)
    {
        AnsiConsole.MarkupLine($" [{Theme.Hex(Theme.Warn)}]![/] {Markup.Escape(r.Message)}");
        switch (Fixable(r, a.CreateAccount))
        {
            case "username":
                a.Username = Ask.Text("Another username", a.Username + "1", v => Regex.IsMatch(v, "^[a-zA-Z0-9_]{3,64}$") ? null : "3–64 letters, digits or _");
                break;
            case "email":
                a.Email = Ask.Text("Another email", null, Ask.Email);
                break;
            case "password":
                a.Password = Ask.NewPassword("A stronger password");
                break;
            case "names":
                a.FirstName = Ask.Text("First name", a.FirstName, NameError);
                a.LastName = Ask.Text("Last name", a.LastName, NameError);
                break;
            case "login":
                a.Username = Ask.Text("Username or email", a.Username, v => v.Length >= 3 ? null : "Required");
                a.Password = Ask.Secret("Password");
                break;
            default:
                return false;
        }
        return true;
    }

    private static string? Advice(PanelApi.Result r) => r.Code switch
    {
        "REGISTRATION_NOT_ENABLED" => "Registration is off. Run feathercli install setup again and sign in as an admin.",
        "TWO_FACTOR_REQUIRED" => "This account uses two-factor sign-in; finish the setup in the browser.",
        "CAPTCHA_TOKEN_REQUIRED" or "CAPTCHA_VALIDATION_FAILED" => "A captcha is on; finish the setup in the browser.",
        "EMAIL_VERIFICATION_SMTP_REQUIRED" => "Email verification is on but mail isn't set up; finish the setup in the browser.",
        "LOCAL_LOGIN_DISABLED" => "Password sign-in is off on this panel; finish the setup in the browser.",
        _ when r.Status == 429 => "Too many attempts; wait a minute and run feathercli install setup again.",
        _ => null,
    };

    // ---- drawing ------------------------------------------------------------------------------

    /// <summary>The step rail: done steps in green, the current one in the theme gradient.</summary>
    private static void Rail(int current)
    {
        AnsiConsole.WriteLine();
        var parts = new List<string>();
        for (var i = 0; i < StepNames.Length; i++)
        {
            var label = $"{i + 1} {StepNames[i]}";
            parts.Add(i < current ? $"[{Theme.Hex(Theme.Good)}]✓ {label}[/]"
                : i == current ? Theme.Fill(Theme.Accent, $" ● {label} ")
                : $"[grey]○ {label}[/]");
        }
        var joiner = $" [{Theme.Hex(Theme.Dim(Theme.Accent, 0.4))}]──[/] ";
        AnsiConsole.MarkupLine(" " + string.Join(joiner, parts));
    }

    private static void Card(string title, string text)
    {
        AnsiConsole.WriteLine();
        AnsiConsole.MarkupLine($" {Theme.GradientText(title, 0.15, bold: true)}");
        AnsiConsole.MarkupLine($" [grey]{Markup.Escape(text)}[/]");
    }

    private static IRenderable Review(OobeAnswers a)
    {
        var grid = new Grid().AddColumn(new GridColumn().PadRight(3)).AddColumn();
        grid.AddRow("[grey]name[/]", $"[bold]{Markup.Escape(a.PanelName)}[/]");
        grid.AddRow("[grey]address[/]", Markup.Escape(a.PanelUrl));
        grid.AddRow("[grey]time zone[/]", Markup.Escape(a.Timezone));
        if (a.SupportUrl != null) grid.AddRow("[grey]support[/]", Markup.Escape(a.SupportUrl));
        grid.AddRow("", "");
        grid.AddRow("[grey]admin[/]", a.CreateAccount
            ? $"[bold]{Markup.Escape(a.Username)}[/] [grey]· {Markup.Escape(a.FirstName)} {Markup.Escape(a.LastName)} · {Markup.Escape(a.Email)}[/]"
            : $"[bold]{Markup.Escape(a.Username)}[/] [grey](existing account)[/]");
        grid.AddRow("[grey]password[/]", PasswordMeter.Markup(a.Password));
        grid.AddRow("", "");
        grid.AddRow("[grey]features[/]", string.Join("  ", Features.Select(f => a.Enabled.Contains(f.Key)
            ? $"[{Theme.Hex(Theme.Good)}]●[/] {Markup.Escape(f.Label)}"
            : $"[grey]○ {Markup.Escape(f.Label)}[/]")));
        grid.AddRow("[grey]sign-up[/]", a.Registration ? "open to anyone" : "invite only [grey](you add users)[/]");
        grid.AddRow("[grey]usage stats[/]", a.Telemetry ? "on" : "off");
        return new Panel(grid) { Width = Math.Clamp(AnsiConsole.Profile.Width - 2, 40, 96) }
            .Header($" {Theme.GradientText("◆ Your panel", 0.2, bold: true)} ")
            .Border(BoxBorder.Rounded).BorderColor(Theme.Accent).Padding(2, 1);
    }

    /// <summary>Short names for FP_PANEL_FEATURES ("game,tickets,kb") or the setting key itself.</summary>
    public static string? FeatureKey(string name) => name.ToLowerInvariant() switch
    {
        "game" or "games" or "game_servers" => "module_game_enabled",
        "web" or "webhosting" or "web_hosting" or "webspaces" => "module_web_enabled",
        "vds" or "vps" or "virtual_servers" => "module_vds_enabled",
        "tickets" or "ticket" or "support" => "ticket_system_enabled",
        "kb" or "knowledgebase" or "knowledge_base" => "knowledgebase_enabled",
        "status" or "status_page" => "status_page_enabled",
        var key => Features.FirstOrDefault(f => f.Key == key)?.Key,
    };

    private static void Fail(string what, string? next)
    {
        AnsiConsole.Write(new Panel(new Markup($"[bold]{Markup.Escape(what)}[/]" + (next != null ? $"\n[grey]{next}[/]" : "")))
            .Header($"[{Theme.Hex(Theme.Warn)}] setup paused [/]").Border(BoxBorder.Rounded).BorderColor(Theme.Warn).Padding(1, 0));
    }

    /// <summary>A short animated title card: the words fade in letter by letter over a moving gradient line.</summary>
    private static async Task IntroAsync()
    {
        const string title = "Let's set up your panel";
        const string sub = "Four short steps. Everything here can be changed later in the panel.";
        var width = Math.Clamp(AnsiConsole.Profile.Width - 2, 40, 96);

        IRenderable Frame(int chars, double phase)
        {
            var shown = title[..Math.Min(chars, title.Length)];
            var caret = chars < title.Length ? $"[{Theme.Hex(Theme.At(phase))}]▌[/]" : " ";
            var stars = Sparkles(width - 6, phase);
            return new Panel(new Rows(
                    new Markup(stars),
                    new Markup(" " + Theme.GradientText(shown, phase, bold: true) + caret),
                    new Markup(chars >= title.Length ? $" [grey]{sub}[/]" : " "),
                    new Markup(Theme.GradientLine(width - 6, phase, '─'))))
                { Width = width, Border = BoxBorder.Rounded, BorderStyle = new Style(Theme.Accent), Padding = new Padding(2, 1) };
        }

        AnsiConsole.WriteLine();
        if (!Animate)
        {
            AnsiConsole.Write(Frame(title.Length, 0.1));
            return;
        }
        await AnsiConsole.Live(Frame(0, 0)).AutoClear(false).StartAsync(async ctx =>
        {
            for (var f = 0; f <= title.Length + 14; f++)
            {
                ctx.UpdateTarget(Frame(f, f / 30.0));
                await Task.Delay(28);
            }
        });
    }

    /// <summary>A row of twinkling sparkles; each cell's brightness follows its own sine so the row shimmers.</summary>
    internal static string Sparkles(int width, double phase)
    {
        var sb = new System.Text.StringBuilder(" ");
        var glyphs = new[] { "·", "✧", "✦", "⋆" };
        for (var x = 0; x < width - 1; x++)
        {
            var seed = (x * 7919) % 23;
            if (seed > 4) { sb.Append(' '); continue; }
            var t = Math.Sin(phase * 6 + seed * 1.7 + x * 0.3);
            if (t < 0.1) { sb.Append(' '); continue; }
            var g = glyphs[Math.Min(glyphs.Length - 1, (int)(t * glyphs.Length))];
            sb.Append($"[{Theme.Hex(Theme.Dim(Theme.At(phase + x / (double)width), 1 - t * 0.8))}]{g}[/]");
        }
        return sb.ToString();
    }

    /// <summary>A pulsing bar while <paramref name="work"/> runs; the note under it shows what it's waiting for.</summary>
    private static async Task Waiting(string label, Func<Action<string>, Task> work)
    {
        var note = "";
        if (!Animate)
        {
            AnsiConsole.MarkupLine($"[grey]{Markup.Escape(label)}…[/]");
            await work(n => note = n);
            return;
        }
        var started = DateTime.UtcNow;
        await AnsiConsole.Live(new Text("")).AutoClear(true).StartAsync(async ctx =>
        {
            var task = work(n => note = n);
            var f = 0;
            while (!task.IsCompleted)
            {
                var width = Math.Clamp(AnsiConsole.Profile.Width - 30, 20, 60);
                var pos = (int)((Math.Sin(f / 8.0) + 1) / 2 * (width - 8));
                var bar = new string('─', pos) + "████████" + new string('─', Math.Max(0, width - pos - 8));
                var colored = string.Concat(bar.Select((c, i) => c == '█'
                    ? $"[{Theme.Hex(Theme.At(i / (double)width + f / 40.0))}]█[/]"
                    : "[grey23]─[/]"));
                ctx.UpdateTarget(new Rows(
                    new Markup($" {Theme.SpinnerFrames[f % Theme.SpinnerFrames.Length]} [bold]{Markup.Escape(label)}[/] [grey]{(DateTime.UtcNow - started).TotalSeconds:0}s[/]"),
                    new Markup($"   {colored}"),
                    new Markup($"   [grey]{Markup.Escape(note)}[/]")));
                f++;
                await Task.WhenAny(task, Task.Delay(60));
            }
            await task;
        });
        AnsiConsole.MarkupLine($" [{Theme.Hex(Theme.Good)}]✓[/] [grey]{Markup.Escape(label)}[/] [grey]({(DateTime.UtcNow - started).TotalSeconds:0}s)[/]");
    }

    /// <summary>The closing card: a burst of sparkles, then where to log in.</summary>
    private static async Task FinaleAsync(OobeAnswers a)
    {
        var width = Math.Clamp(AnsiConsole.Profile.Width - 2, 44, 96);
        IRenderable Frame(double phase, bool final)
        {
            var rows = new List<IRenderable>
            {
                new Markup(Sparkles(width - 6, phase)),
                new Markup(" " + Theme.GradientText($"✦ {a.PanelName} is ready", phase, bold: true)),
                new Text(""),
                new Markup($" [grey]open[/]      [link={a.PanelUrl}][bold underline]{Markup.Escape(a.PanelUrl)}[/][/]"),
                new Markup($" [grey]sign in[/]   [bold]{Markup.Escape(a.Username)}[/] [grey]with the password you just set[/]"),
                new Markup($" [grey]features[/]  {Markup.Escape(string.Join(", ", Features.Where(f => a.Enabled.Contains(f.Key)).Select(f => f.Label)) is { Length: > 0 } s ? s : "none yet")}"),
                new Text(""),
                new Markup(" [grey]Next: add a Wings node (Daemons page) and schedule backups.[/]"),
                new Markup(Sparkles(width - 6, phase + 0.37)),
            };
            return new Panel(new Rows(rows))
            {
                Width = width,
                Border = BoxBorder.Double,
                BorderStyle = new Style(final ? Theme.Good : Theme.At(phase)),
                Padding = new Padding(2, 1),
            };
        }

        AnsiConsole.WriteLine();
        if (!Animate)
        {
            AnsiConsole.Write(Frame(0.2, true));
            return;
        }
        await AnsiConsole.Live(Frame(0, false)).AutoClear(false).StartAsync(async ctx =>
        {
            for (var f = 0; f < 40; f++)
            {
                ctx.UpdateTarget(Frame(f / 25.0, false));
                await Task.Delay(40);
            }
            ctx.UpdateTarget(Frame(1.6, true));
        });
    }

    // ---- helpers ------------------------------------------------------------------------------

    /// <summary>The install's address wins over the stored default (which is a placeholder on a new panel).</summary>
    public static string BestUrl(string? fromInstall, string stored)
    {
        static bool Placeholder(string u) => string.IsNullOrWhiteSpace(u) || u.Contains("featherpanel.mythical.systems")
                                             || u.Contains("localhost") || u.Contains("127.0.0.1") || u.Contains("example.com");
        if (!string.IsNullOrWhiteSpace(fromInstall) && !fromInstall.Contains('<')) return fromInstall.TrimEnd('/');
        if (!Placeholder(stored)) return stored.TrimEnd('/');
        var domain = ReverseProxyService.FindConfiguredDomain() ?? EnvFile.Get("CF_HOSTNAME");
        return domain != null ? $"https://{domain}" : stored.Length > 0 ? stored.TrimEnd('/') : "http://localhost";
    }

    public static string? UrlError(string v) =>
        Uri.TryCreate(v, UriKind.Absolute, out var u) && u.Scheme is "http" or "https" && u.Host.Length > 0 && string.IsNullOrEmpty(u.Query)
            ? null
            : "A full address such as https://panel.example.com";

    public static string? NameError(string v) => v.Length is >= 3 and <= 64 ? null : "3–64 characters (the panel's rule)";

    /// <summary>A username guess from the first name: lower case, letters and digits only, at least 3 characters.</summary>
    public static string Suggest(string firstName)
    {
        var clean = new string(firstName.ToLowerInvariant().Where(c => c is >= 'a' and <= 'z' or >= '0' and <= '9' or '_').ToArray());
        return clean.Length >= 3 ? clean : "admin";
    }

    public static bool TimezoneValid(string v)
    {
        if (v == "UTC") return true;
        if (!v.Contains('/') || v.StartsWith("Etc/")) return false;
        try
        {
            TimeZoneInfo.FindSystemTimeZoneById(v);
            return true;
        }
        catch (Exception)
        {
            return false;
        }
    }

    /// <summary>This server's IANA time zone, or UTC. "Etc/UTC" and friends are not in PHP's list, so they map to UTC.</summary>
    public static string HostTimezone()
    {
        var id = TimeZoneInfo.Local.Id;
        return TimezoneValid(id) ? id : "UTC";
    }
}
