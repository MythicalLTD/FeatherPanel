# Aggregate telemetry

When the administrator enables telemetry, the cron worker sends `telemetry.daily`
to `https://dynhost.mythical.systems/api/send`, using website ID
`71281b01-8c95-4fac-9f58-6d68aac179d7`. Successful reports run once every 24 hours;
failed attempts retry after one hour. A database lease prevents concurrent workers
from sending the same scheduled report.

The event data is a fixed allowlist of nonnegative integer counts. SQL computes
aggregates without retrieving individual activity records or their metadata.

| Category | Counts |
| --- | --- |
| Resources | Users, servers, backups, nodes, database agents, web nodes, webspaces, VM nodes, VMs, installed extensions |
| Adoption | Users with 2FA or client API keys; servers with backups, schedules, databases or subusers; webspaces with mailboxes |
| Features | Schedules and active schedules; backup, power and command schedule tasks; databases; client API keys; SSH keys; server, VM and webspace subusers; mounts; tickets; mailboxes; webspace schedules |
| Backup health | Successful, failed, pending and stale server backups; completed and failed VM and webspace backups |
| Last 30 days | New users and tickets; backups created and failed; schedules used; file operations; executed server schedules; VM backup, restore and failed tasks |

`*_30d` uses a rolling 30-day UTC window over retained database records. A schedule
used means its last execution falls inside that window; it is not a count of all
executions. `schedule_runs_30d` counts recorded executions, excluding manual queue
requests so a queued execution is not counted twice. `file_operations_30d` counts
only predefined file-operation event types, without paths, names or metadata.
VM task counts use the task creation time. A pending server backup becomes stale
after 24 hours. Current server-backup health and adoption exclude soft-deleted
backups; recent creation and failure counts include their retained history.
Resource totals count retained rows, including soft-deleted rows where present.
Hard-deleted records and expired activity history cannot contribute to these
counts. Missing feature tables or columns omit the corresponding metric group;
supported features with no records report zero.

No installation ID, account IDs, names, email addresses, credentials, file paths,
commands, error messages, software versions, uptime, visitor IPs or user agents
are placed in the report. Event hostname, URL, language and transport user agent
are fixed values. The receiving service still sees the server connection IP;
aggregate reporting does not make the network connection anonymous. Counts may
also distinguish small installations, so administrators can disable reporting.

## Optional cookies and device recognition

Every visitor sees a cookie banner, whether or not telemetry is on. Until they accept,
the browser creates no `_fp_ui_sid` device ID and sends no `X-FP-UI-Sync` or
`X-FP-UI-Meta` headers. `UserDeviceTracker` also checks the consent cookie and the
`Sec-GPC` header itself, so a declined or unanswered visitor is never written to
`user_devices`, and the registration device limit cannot recognise them. Declining
deletes the device ID from the cookie and local storage. Rows stored before a visitor
declined are kept until the account is deleted. The privacy page at `/privacy` lists
the cookies and only mentions the usage stats below while telemetry is on.

## Browser usage statistics (opt-in)

When the administrator telemetry setting is on, the cookie banner also asks for usage statistics.
Nothing is loaded or sent from the browser until the visitor accepts; declining is
stored in the `featherpanel_analytics_consent_v2` cookie for 180 days, after which
the visitor is asked again. Global Privacy Control counts as declining. Choices from
the older `_v1` cookie are discarded, so earlier answers do not enable the tracker.
Development builds and localhost never load it.

After acceptance the panel loads the Umami script from the same host and website ID
with auto-tracking off. Pageviews and events are sent by hand with the URL, title
and referrer replaced by a route template such as `/server/[uuidShort]/files`, so
server IDs, names, query strings and page titles are not sent. Events are limited
to the sanitized `panel.action` categories and fixed interaction names from
`frontendv2/src/lib/panel-analytics.ts`. Umami sees the visitor IP for an
approximate country and does not set cookies. Visitors change their choice under
Account → Profile.

Heatmaps, session recordings and external Sentry error reporting remain disabled.
Local error logging remains available.

Disable the administrator telemetry setting, set `UMAMI_ENABLED=false`, or disable
the application `TELEMETRY` flag to stop collection and transmission. The host and
website ID are shared constants, not administrator-configurable destinations.
`UmamiTelemetry::preview()` returns the same allowlisted counts without sending
them. Tests in `tests/Telemetry` cover payload filtering, feature counts, time
windows, opt-out behavior, disabled Sentry and report scheduling.
