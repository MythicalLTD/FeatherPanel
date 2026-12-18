using Newtonsoft.Json.Linq;

namespace FeatherCli.Installer.Core;

/// <summary>
/// `--answers file`: every question the installer asks, answered up front. Accepts JSON
/// ({"access":"nginx","domain":"panel.example.com"}) or KEY=VALUE lines. Keys are the FP_* names
/// install.bash uses, or the short names below. Values already in the environment win.
/// </summary>
public static class AnswersFile
{
    private static readonly Dictionary<string, string> Aliases = new(StringComparer.OrdinalIgnoreCase)
    {
        ["access"] = "FP_ACCESS_METHOD",
        ["domain"] = "FP_DOMAIN",
        ["ssl"] = "FP_SSL",
        ["email"] = "FP_EMAIL",
        ["system_upgrade"] = "FP_SYSTEM_UPGRADE",
        ["panel_mode"] = "FP_PANEL_MODE",
        ["cloudflare_mode"] = "FP_CF_MODE",
        ["cloudflare_api_key"] = "FP_API_KEY",
        ["cloudflare_hostname"] = "FP_HOSTNAME",
        ["tunnel_token"] = "FP_TUNNEL_TOKEN",
        ["wings_method"] = "FP_WINGS_METHOD",
        ["wings_channel"] = "FP_WINGS_CHANNEL",
        ["wings_skip_configure"] = "FP_WINGS_SKIP_CONFIGURE",
        ["quilld_channel"] = "FP_QUILLD_CHANNEL",
        ["tail_channel"] = "FP_TAIL_CHANNEL",
        ["tail_token"] = "FP_TAIL_TOKEN",
        ["tail_bind"] = "FP_TAIL_BIND",
        ["panel_url"] = "FP_PANEL_URL",
        ["proxy_channel"] = "FP_PROXY_CHANNEL",
        ["proxy_config"] = "FP_PROXY_CONFIG",
        ["accept_terms"] = "FP_ACCEPT_TERMS",
        ["nest_channel"] = "FP_NEST_CHANNEL",
        ["nest_public_host"] = "FP_NEST_PUBLIC_HOST",
        ["admin_username"] = "FP_ADMIN_USERNAME",
        ["admin_email"] = "FP_ADMIN_EMAIL",
        ["admin_password"] = "FP_ADMIN_PASSWORD",
        ["admin_first_name"] = "FP_ADMIN_FIRST_NAME",
        ["admin_last_name"] = "FP_ADMIN_LAST_NAME",
        ["panel_name"] = "FP_PANEL_NAME",
        ["panel_timezone"] = "FP_PANEL_TIMEZONE",
        ["panel_support_url"] = "FP_PANEL_SUPPORT_URL",
        ["panel_features"] = "FP_PANEL_FEATURES",
        ["registration"] = "FP_REGISTRATION",
    };

    /// <summary>install.bash menu numbers for FP_ACCESS_METHOD.</summary>
    private static readonly Dictionary<string, string> AccessValues = new(StringComparer.OrdinalIgnoreCase)
    {
        ["cloudflare"] = "1", ["tunnel"] = "1", ["nginx"] = "2", ["apache"] = "3", ["apache2"] = "3", ["direct"] = "4", ["ip"] = "4",
    };

    public static IReadOnlyDictionary<string, string> Parse(string path)
    {
        if (!File.Exists(path)) throw new InstallerException($"Answers file not found: {path}");
        var text = File.ReadAllText(path);
        var pairs = new Dictionary<string, string>(StringComparer.OrdinalIgnoreCase);

        if (text.TrimStart().StartsWith('{'))
        {
            JObject json;
            try { json = JObject.Parse(text); }
            catch (Newtonsoft.Json.JsonException ex) { throw new InstallerException($"{path} is not valid JSON: {ex.Message}"); }
            foreach (var (key, value) in json)
                if (value is { Type: not JTokenType.Null and not JTokenType.Object and not JTokenType.Array })
                    pairs[key] = value.Type == JTokenType.Boolean ? (value.Value<bool>() ? "yes" : "no") : value.ToString();
        }
        else
        {
            foreach (var raw in text.Split('\n'))
            {
                var line = raw.Trim();
                if (line.Length == 0 || line.StartsWith('#')) continue;
                var i = line.IndexOf('=');
                if (i <= 0) throw new InstallerException($"{path}: expected KEY=VALUE, got '{line}'");
                pairs[line[..i].Trim()] = line[(i + 1)..].Trim().Trim('"', '\'');
            }
        }

        var result = new Dictionary<string, string>();
        foreach (var (key, value) in pairs)
        {
            var name = Aliases.TryGetValue(key, out var alias) ? alias : key.ToUpperInvariant();
            if (!name.StartsWith("FP_") && name is not "FEATHERCLI_NO_ANIMATION")
                throw new InstallerException($"{path}: unknown answer '{key}'.",
                    $"Use FP_* names or: {string.Join(", ", Aliases.Keys)}");
            result[name] = name == "FP_ACCESS_METHOD" && AccessValues.TryGetValue(value, out var n) ? n : value;
        }
        return result;
    }

    /// <summary>Exports the answers as environment variables (also seen by install.bash when it is called).</summary>
    public static int Apply(string path)
    {
        var applied = 0;
        foreach (var (key, value) in Parse(path))
        {
            if (Environment.GetEnvironmentVariable(key) is { Length: > 0 }) continue;
            Environment.SetEnvironmentVariable(key, value);
            applied++;
        }
        return applied;
    }
}
