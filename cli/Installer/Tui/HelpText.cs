namespace FeatherCli.Installer.Tui;

/// <summary>
/// The words behind <c>?</c>: what each section is for and what each of its actions really does. Action texts are
/// keyed "Section:key", or "Section:key:Label" where one key means different things depending on the state.
/// </summary>
public static class HelpText
{
    public static string About(string section) => Sections.GetValueOrDefault(section, "");

    public static string? Action(string section, TuiAction action) =>
        Actions.GetValueOrDefault($"{section}:{char.ToLowerInvariant(action.Key)}:{action.Label}")
        ?? Actions.GetValueOrDefault($"{section}:{char.ToLowerInvariant(action.Key)}");

    private static readonly Dictionary<string, string> Sections = new()
    {
        ["Overview"] = "The live state of this server: CPU, memory, disk and network, the panel with its users, servers and containers, " +
                       "and a getting-started checklist. Anything that needs attention shows up as an alert at the top (F4 lists them; most can be fixed from there).",
        ["Panel"] = "FeatherPanel itself. A Docker install runs it as containers from docker-compose.yml in /var/www/featherpanel; " +
                    "this is where you update it, start and stop it, read its logs and run the first-run setup.",
        ["Services"] = "Every container and systemd service that belongs to FeatherPanel on this server, whether it runs and whether it starts at boot. " +
                       "Pick a row with ↑↓, then act on it.",
        ["Daemons"] = "The programs that run next to the panel: Wings runs game servers, Quilld, Proxy, Nest and Tail add their own features, the CLI is this tool. " +
                      "Install, configure, update and restart them here.",
        ["Access"] = "How people reach the panel: a web server (Nginx or Apache) with your domain, or a Cloudflare Tunnel when the server has no public ports, " +
                     "plus the firewall rules.",
        ["Certificates"] = "TLS certificates on this server: Let's Encrypt ones issued by certbot and self-signed ones. Expired or soon-expiring ones raise an alert; " +
                           "renewals normally happen on their own once automatic renewal is set up.",
        ["Backups"] = "Panel and Wings archives in /var/www/featherpanel/backups and migrations. A backup restores on this server; a migration package moves the " +
                      "panel to a new one. Off-site copies send them to another machine over SSH.",
        ["Databases"] = "Database hosts that game servers can create databases on: MariaDB, MySQL, PostgreSQL, MongoDB, ClickHouse or Redis, each in its own container, " +
                        "or MariaDB installed directly on the host. Add the shown login to the panel under Admin → Databases.",
        ["Settings"] = "Choices this tool remembers in .featherpanel.conf: schedules for updates and backups, the panel port, where images come from and more.",
        ["Health"] = "A full check of the server: OS, Docker, ports, DNS, disk, memory and the panel's own state, with what to do about every problem found.",
        ["Logs"] = "Everything this tool did, step by step, in install.log. Support asks for this file first.",
    };

    private static readonly Dictionary<string, string> Actions = new()
    {
        // Overview
        ["Overview:g"] = "Runs the next unfinished step of the getting-started checklist (install, domain, certificate, admin account, backup…).",
        ["Overview:u"] = "Updates the panel to the newest release. Shows what's new first, offers a backup, pulls the new images and rolls back on its own if the new version doesn't start.",
        ["Overview:i"] = "Installs FeatherPanel on this server, with Docker (recommended) or from source.",
        ["Overview:w"] = "Installs Wings, the daemon that runs game servers, or reconnects it to the panel if it is already installed.",
        ["Overview:r"] = "Renews every Let's Encrypt certificate that expired or expires within 14 days. Shows where each domain points first, " +
                         "renews them one by one, and offers to delete the ones that still fail (domains you no longer use).",
        ["Overview:b"] = "Makes a full panel backup now: database, uploads and configuration, in one archive under backups/.",
        ["Overview:h"] = "Runs the health check and prints every problem with how to fix it.",
        ["Overview:x"] = "Opens the classic install.bash menu, for anything this tool doesn't cover yet.",

        // Panel
        ["Panel:i"] = "Installs FeatherPanel: picks Docker or source, asks for the port and domain, starts it and offers the first-run setup.",
        ["Panel:m"] = "Brings a panel over from another server using a migration package exported there.",
        ["Panel:r:Remove leftovers of the old install"] = "Removes what an earlier install left behind: the host updater service and the 'featherpanel' command. Backups stay.",
        ["Panel:u"] = "Updates to the newest release: shows the changelog, offers a backup, pulls the images and recreates the containers. A failed update rolls back to the old images.",
        ["Panel:s"] = "Starts every panel container (docker compose up).",
        ["Panel:r"] = "Restarts every panel container. The panel is offline for a few seconds.",
        ["Panel:t"] = "Stops every panel container. The panel stays offline until you start it again.",
        ["Panel:l"] = "Follows the containers' logs live. Ctrl+C returns here.",
        ["Panel:n"] = "Opens the changelog: everything released since the version this server runs, or the latest releases when it is up to date.",
        ["Panel:o"] = "The first-run setup: creates the admin account and sets the panel name, URL, time zone, features and registration.",
        ["Panel:c"] = "Runs the installer over the existing panel. It asks what to do: update, repair (install again, keeping all data) or start over.",
        ["Panel:h"] = "Installs the host updater (lets the panel update itself from its admin area) and the 'featherpanel' command.",
        ["Panel:f"] = "Allows the web ports and blocks direct access to the panel port, so the panel is only reachable through the web server. Uses ufw when it is active, otherwise iptables.",
        ["Panel:x"] = "Removes the panel: containers, volumes with the database and uploads, .env and the host updater. Offers a backup first; backups/ is kept.",

        // Services
        ["Services:r"] = "Restarts the selected service or container.",
        ["Services:t"] = "Stops the selected service. Stopping a panel container takes the panel offline until it is started again.",
        ["Services:s"] = "Starts the selected service or container.",
        ["Services:l"] = "Follows the selected service's logs live (journalctl or docker logs). Ctrl+C returns here.",
        ["Services:b"] = "Switches whether the selected systemd service starts when the server boots.",

        // Daemons (Wings uses the same keys when it is the selected row)
        ["Daemons:i"] = "Installs the selected daemon from the FeatherPanel package repository.",
        ["Daemons:u"] = "Updates the selected daemon to its newest version and restarts it.",
        ["Daemons:c:Setup wizard"] = "Walks through connecting the daemon to the panel: the node token or configuration from the panel's admin area, then starts it.",
        ["Daemons:c:Set up node"] = "Sets up this Proxy node: its key, its configuration and the service, then starts it.",
        ["Daemons:c:Configure"] = "Sets Nest's public host name and the API token it uses to talk to the panel.",
        ["Daemons:c"] = "Configures the selected daemon.",
        ["Daemons:t"] = "Sets the token Tail uses to send logs to the panel.",
        ["Daemons:r"] = "Restarts the selected daemon.",
        ["Daemons:l"] = "Follows the selected daemon's logs live. Ctrl+C returns here.",
        ["Daemons:s"] = "Gets a Let's Encrypt certificate for this node's domain, so the panel can talk to Wings over HTTPS.",
        ["Daemons:x"] = "Removes the selected daemon and its service. On a Wings node every game server stops.",

        // Access
        ["Access:w"] = "Sets up Nginx or Apache in front of the panel for your domain, with or without a certificate.",
        ["Access:t"] = "Puts the panel behind a Cloudflare Tunnel: no open ports needed, Cloudflare handles HTTPS. Needs a Cloudflare account and a domain there.",
        ["Access:x"] = "Removes the Cloudflare Tunnel and its DNS record.",
        ["Access:b"] = "Raises Nginx's proxy buffer sizes. Fixes 502 errors on pages with large headers.",
        ["Access:f"] = "Allows the web ports and blocks direct access to the panel port, so the panel is only reachable through the web server. Uses ufw when it is active, otherwise iptables.",

        // Certificates
        ["Certificates:l"] = "Gets a Let's Encrypt certificate over HTTP. The domain must point at this server and port 80 must be reachable.",
        ["Certificates:d"] = "Gets a Let's Encrypt certificate by adding a TXT record at your DNS provider. Works without port 80 and for servers behind NAT.",
        ["Certificates:s"] = "Creates a self-signed certificate for LAN or IP-only setups. Browsers warn about it.",
        ["Certificates:r"] = "Forces a renewal of one certificate you pick.",
        ["Certificates:e"] = "Renews every certificate that expired or expires within 14 days, one by one, and offers to delete the ones that still fail.",
        ["Certificates:t"] = "Runs certbot renew --dry-run: tests that every renewal would work, changes nothing.",
        ["Certificates:a"] = "Makes sure renewals run on their own (certbot timer or cron) and that Nginx, Apache and Wings reload after one.",
        ["Certificates:c"] = "Connects to a domain and shows the certificate it really serves: issuer, names, expiry and chain problems.",
        ["Certificates:x"] = "Deletes a certificate. Sites still using it stop loading over HTTPS.",

        // Backups
        ["Backups:r:Import this package"] = "Imports the selected migration package: replaces this panel's database, uploads and settings with the package's.",
        ["Backups:r"] = "Restores the selected archive: everything in the panel database is replaced by it. Asks whether to bring back docker-compose.yml and .env too. Make a fresh backup first if unsure.",
        ["Backups:v"] = "Reads the selected archive end to end and checks every file in it, without restoring anything.",
        ["Backups:c"] = "Copies the selected archive to the off-site server.",
        ["Backups:x"] = "Deletes the selected archive file.",
        ["Backups:b"] = "Makes a panel backup now: database, uploads and configuration.",
        ["Backups:e"] = "Exports a migration package to move the panel to a new server (import it there with Import migration).",
        ["Backups:m"] = "Imports a migration package from a path or from the list.",
        ["Backups:w"] = "Backs up this Wings node: its configuration and game server data.",
        ["Backups:n"] = "Exports this Wings node to move it to a new server.",
        ["Backups:i"] = "Restores or imports a Wings archive.",
        ["Backups:s"] = "Schedules automatic panel backups (daily or weekly) with a systemd timer.",
        ["Backups:o"] = "Sets up off-site copies: another server reached over SSH, where new backups are copied with rsync.",

        // Databases
        ["Databases:v"] = "Shows the login for the selected database host: address, port, user and password, ready to paste into the panel.",
        ["Databases:r"] = "Restarts the selected database container.",
        ["Databases:s"] = "Starts the selected database container.",
        ["Databases:l"] = "Follows the selected database's logs live. Ctrl+C returns here.",
        ["Databases:x"] = "Removes the selected database container. Asks whether to delete its data volume too.",
        ["Databases:n"] = "Creates a new database host in Docker: pick the engine, which address it listens on and the port. Prints the login when it's ready.",
        ["Databases:m"] = "Installs MariaDB directly on the host (apt, no Docker) with a featherworker user, or gives that user a new password.",

        // Settings
        ["Settings:a"] = "Schedules automatic panel updates (systemd timer). A backup is made first when Backup before update is on.",
        ["Settings:s"] = "Schedules automatic panel backups.",
        ["Settings:b"] = "Whether an update makes a backup first (recommended).",
        ["Settings:p"] = "The local port the panel listens on. Change it when something else uses the default.",
        ["Settings:g"] = "Where Docker images are pulled from, for mirrors or private registries.",
        ["Settings:d"] = "Runs development builds instead of stable releases. For testing only.",
        ["Settings:o"] = "Skips the supported-OS check during installs, for systems that aren't on the list.",
        ["Settings:t"] = "Reads the Terms of Service, Privacy Policy, EULA and license you accepted, in the terminal.",

        // Health
        ["Health:r"] = "Runs every check again.",
        ["Health:u"] = "Updates the system packages (apt update && apt upgrade).",
        ["Health:c"] = "Frees disk space with docker system prune: stopped containers, unused networks, dangling images and build cache. Volumes with data are kept.",

        // Logs
        ["Logs:f"] = "Follows install.log live. Ctrl+C returns here.",
        ["Logs:u"] = "Uploads the newest part of install.log to pastes.mythicalsystems.org with tokens, keys and passwords removed, and gives you the link to send to support.",
        ["Logs:r"] = "Explains how support can get a temporary shell on this server with sshx, only when you open a ticket and agree.",
        ["Logs:c"] = "Empties install.log.",
    };
}
