using System.Text;
using System.Text.RegularExpressions;
using FeatherCli.Installer.Core;
using FeatherCli.Installer.Ui;
using Newtonsoft.Json.Linq;
using Spectre.Console;
using Spectre.Console.Rendering;

namespace FeatherCli.Installer.Services;

/// <summary>
/// Support helpers from install.bash (upload_logs_on_fail, support_hint, show_sshx_support_hint).
/// Unlike the bash version, uploads are redacted first: tunnel tokens, API keys and passwords never leave the server.
/// </summary>
public static partial class SupportService
{
    public const string PasteApi = "https://pastes.mythicalsystems.org/log";
    public const string Discord = "https://discord.mythical.systems";
    public const string Docs = "https://docs.mythical.systems";
    private const int MaxBytes = 409_600;

    [GeneratedRegex(@"eyJ[A-Za-z0-9_\-]{20,}(\.[A-Za-z0-9_\-]+)*")]
    private static partial Regex JwtLike();

    [GeneratedRegex(@"(?i)((?:token|api[_-]?key|auth[_-]?key|password|passwd|secret)[""']?\s*[=:]\s*[""']?)([^\s""',}]+)")]
    private static partial Regex KeyValueSecret();

    [GeneratedRegex(@"(?i)(identified by\s+')([^']*)(')")]
    private static partial Regex SqlPassword();

    [GeneratedRegex(@"(?i)(X-Auth-Key:\s*|Bearer\s+|--token\s+|service install\s+)(\S+)")]
    private static partial Regex FlagSecret();

    /// <summary>Masks credentials in one log line. Used both when writing and when uploading the log.</summary>
    public static string Redact(string text)
    {
        text = FlagSecret().Replace(text, "$1[redacted]");
        text = JwtLike().Replace(text, "[redacted]");
        text = SqlPassword().Replace(text, "$1[redacted]$3");
        return KeyValueSecret().Replace(text, "$1[redacted]");
    }

    /// <summary>Newest lines first (so a cut-off paste still shows the failure), redacted, capped at 400 KB.</summary>
    public static string BuildExcerpt(string? context = null)
    {
        var sb = new StringBuilder();
        sb.AppendLine("===== FeatherPanel installer log excerpt (most recent lines first below header) =====");
        sb.AppendLine(DateTime.Now.ToString("yyyy-MM-dd HH:mm:ss zzz"));
        sb.AppendLine($"Source: {InstallLog.Path} (uploaded by feathercli {UpdateServiceVersion()})");
        if (context != null) sb.AppendLine($"Context: {Redact(context)}");
        sb.AppendLine("=====");
        if (!File.Exists(InstallLog.Path))
        {
            sb.AppendLine($"Log file missing: {InstallLog.Path}");
            return sb.ToString();
        }

        using var fs = new FileStream(InstallLog.Path, FileMode.Open, FileAccess.Read, FileShare.ReadWrite);
        if (fs.Length > MaxBytes) fs.Seek(-MaxBytes, SeekOrigin.End);
        using var reader = new StreamReader(fs);
        var lines = reader.ReadToEnd().Split('\n');
        if (fs.Length > MaxBytes) lines = lines.Skip(1).ToArray(); // first line is probably cut in half
        foreach (var line in lines.Reverse())
            if (line.Length > 0) sb.AppendLine(Redact(line.TrimEnd('\r')));
        return sb.ToString();
    }

    public sealed record PasteResult(string Url, string? Raw);

    public static async Task<PasteResult> UploadAsync(string? context = null)
    {
        using var http = new HttpClient { Timeout = TimeSpan.FromSeconds(60) };
        using var form = new FormUrlEncodedContent(new Dictionary<string, string>
        {
            ["content"] = BuildExcerpt(context),
            ["source"] = "featherpanel-installer",
        });
        using var res = await http.PostAsync(PasteApi, form);
        var body = await res.Content.ReadAsStringAsync();
        JObject json;
        try { json = JObject.Parse(body); }
        catch { throw new InstallerException($"The paste service answered {(int)res.StatusCode}: {Truncate(body)}"); }
        if (json["success"]?.Value<bool>() != true)
            throw new InstallerException($"The paste service refused the upload: {Truncate(json["error"]?.ToString() ?? body)}");
        return new PasteResult(json["url"]?.ToString() ?? "", json["raw"]?.ToString());
    }

    /// <summary>After a failure: offer the upload (interactive) or do it unless FP_NO_LOG_UPLOAD is set.</summary>
    public static async Task OfferUploadAsync(string context)
    {
        var optOut = InstallerOptions.Env("FP_NO_LOG_UPLOAD") is "1" or "true" or "yes";
        var upload = Theme.Interactive
            ? Ask.Confirm("Upload the install log for support? Secrets are removed first", false)
            : !optOut;
        if (upload)
        {
            try
            {
                var paste = await UploadAsync(context);
                AnsiConsole.MarkupLine($"[green]✓ Log uploaded:[/] [link={paste.Url}]{Markup.Escape(paste.Url)}[/]");
                if (paste.Raw != null) AnsiConsole.MarkupLine($"[grey]  raw: {Markup.Escape(paste.Raw)}[/]");
                InstallLog.Info($"Support log uploaded: {paste.Url}");
            }
            catch (Exception ex)
            {
                AnsiConsole.MarkupLine($"[yellow]Could not upload the log: {Markup.Escape(ex.Message)}[/]");
            }
        }
        Hint();
    }

    public static void Hint() =>
        AnsiConsole.MarkupLine($"[yellow]Need help?[/] Discord: [link]{Discord}[/]  Docs: [link]{Docs}[/]");

    public static IRenderable SshxNotice() => new Panel(new Markup(
            "[yellow]Use this [bold]only[/] if you are talking with FeatherPanel developers in a support ticket right now\n" +
            "and they asked for shell access.[/] [red]An sshx link gives anyone full access to this server.[/]\n\n" +
            "  [cyan]1.[/] Install: [bold]curl -sSf https://sshx.io/get | sh[/]\n" +
            "  [cyan]2.[/] Start:   [bold]sshx[/]\n" +
            "  [cyan]3.[/] Paste the [bold]Link:[/] URL only in that ticket.\n" +
            "  [cyan]4.[/] Press [bold]Ctrl+C[/] when support is done.\n\n" +
            "[grey]Panel guide: Admin → Settings → Support → Remote shell (sshx)[/]"))
        .Header("[red] remote shell (sshx), ticket only [/]").BorderColor(Theme.Bad).Border(BoxBorder.Rounded);

    private static string Truncate(string s) => s.Length <= 200 ? s : s[..200] + "…";

    private static string UpdateServiceVersion() =>
        typeof(SupportService).Assembly.GetName().Version?.ToString(3) ?? "?";
}
