using System.Net;

namespace FeatherCli.Installer.Services;

/// <summary>
/// Reads data from mythicalsystems.org, a Laravel + Inertia app, the way its own frontend does: a GET with
/// <c>X-Inertia: true</c> and a partial reload header, so the answer is JSON with only the props asked for instead of
/// the whole HTML page. Inertia answers 409 when the asset version is unknown and names the current one in
/// <c>X-Inertia-Version</c>; that is learned once per run and reused.
/// </summary>
public static class Inertia
{
    private static string? _version;

    /// <summary>The page object as JSON (<c>{component, props, url, version}</c>), or null when the site does not speak Inertia.</summary>
    public static async Task<string?> FetchAsync(HttpClient http, string url, string component, string props, CancellationToken ct)
    {
        for (var attempt = 0; attempt < 2; attempt++)
        {
            using var request = new HttpRequestMessage(HttpMethod.Get, url);
            request.Headers.TryAddWithoutValidation("Accept", "text/html, application/xhtml+xml");
            request.Headers.Add("X-Inertia", "true");
            request.Headers.Add("X-Requested-With", "XMLHttpRequest");
            request.Headers.Add("X-Inertia-Partial-Component", component);
            request.Headers.Add("X-Inertia-Partial-Data", props);
            if (_version != null) request.Headers.Add("X-Inertia-Version", _version);
            using var response = await http.SendAsync(request, ct);
            if (response.StatusCode == HttpStatusCode.Conflict && response.Headers.TryGetValues("X-Inertia-Version", out var versions))
            {
                var version = versions.FirstOrDefault();
                if (string.IsNullOrEmpty(version) || version == _version) return null;
                _version = version;
                continue;
            }
            if (!response.IsSuccessStatusCode || response.Content.Headers.ContentType?.MediaType != "application/json") return null;
            return await response.Content.ReadAsStringAsync(ct);
        }
        return null;
    }
}
