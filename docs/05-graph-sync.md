# 5. Directory sync: schema, scheduler and API flow

How the plugin pulls your Entra ID directory into WordPress, where it stores it,
and how to run it in production.

---

## 5.1 Database schema

Three custom tables, created with `dbDelta()` on activation. Nothing is stored
in post meta: the directory is relational, filtered by department and sorted by
name, and a meta table would force a JOIN per attribute and make sorting
impractical past a few hundred rows.

Table names use the site's `$wpdb->prefix` (`wp_` by default).

### `{prefix}entra_sso_directory`

One row per user in the tenant. Written only by a fully successful sync.

| Column | Type | Notes |
|---|---|---|
| `id` | `bigint unsigned` | PK, auto-increment |
| `object_id` | `varchar(36)` | **Unique.** Entra object ID — the immutable identity. Email addresses change; this does not. |
| `user_principal_name` | `varchar(255)` | Sign-in name |
| `display_name` | `varchar(255)` | Indexed, default sort |
| `given_name`, `surname` | `varchar(100)` | |
| `mail` | `varchar(255)` | Indexed |
| `job_title` | `varchar(255)` | |
| `department` | `varchar(255)` | Indexed, drives the filter dropdown |
| `office_location` | `varchar(255)` | |
| `mobile_phone` | `varchar(64)` | |
| `business_phones` | `text` | JSON array — Graph returns a list |
| `manager_object_id` | `varchar(36)` | Reserved for org-chart use |
| `account_enabled` | `tinyint(1)` | Indexed. Disabled accounts are hidden from the front end but kept |
| `wp_user_id` | `bigint unsigned` | Set when that person signs in via SSO |
| `raw_payload` | `longtext` | Full Graph JSON, for debugging and future fields |
| `last_sync_run_id` | `bigint unsigned` | Which run last saw this person — drives reconciliation |
| `synced_at`, `created_at`, `updated_at` | `datetime` | **UTC** |

### `{prefix}entra_sso_sync_log`

One row per run, opened before the first API call and closed at the end.

| Column | Notes |
|---|---|
| `status` | `running` / `success` / `partial` / `failed` |
| `trigger_type` | `cron` or `manual` |
| `started_at`, `finished_at`, `duration_ms` | |
| `records_processed` / `_created` / `_updated` / `_removed` | |
| `api_requests`, `retry_count` | How hard the run had to work |
| `error_code`, `error_message` | Populated on failure |
| `initiated_by` | WordPress user ID for manual runs |

Opening the row *before* the work starts is deliberate. A row still marked
`running` long after `started_at` means the process died mid-sync — a PHP
timeout or fatal error — which a log written only at the end would hide
completely. `close_stale_runs()` reaps those after 15 minutes.

### `{prefix}entra_sso_auth_log`

Authentication and sync events: `logged_at`, `level`, `event`, `message`,
`context` (JSON), `wp_user_id`, `object_id`, `ip_address`.

Credential-shaped context keys (`client_secret`, `code`, `id_token`,
`access_token`, …) are redacted before writing. Only `REMOTE_ADDR` is recorded —
`X-Forwarded-For` is attacker-controlled unless a known proxy is validated
first, and a spoofable value in an audit log is worse than no value.

### Versioning and upgrades

`Schema::DB_VERSION` is compared against the `entra_sso_db_version` option on
every load. When it differs, `Schema::upgrade()` runs — which re-runs `install()`
(because `dbDelta` handles all additive changes) and then applies any explicit
migration steps.

**`dbDelta` will not do destructive work.** Dropping or renaming a column,
changing a key, or transforming data must be written by hand in `upgrade()`.

---

## 5.2 Granting the Graph permission

Sync uses the **client credentials** grant — an app-only token, not the signed-in
user's. Reading the whole directory is not something an individual user should be
able to do on the site's behalf, and cron has no user session at all.

On the same app registration you created for sign-in:

1. **API permissions → Add a permission → Microsoft Graph**
2. Choose **Application permissions** (not Delegated)
3. Select **`User.Read.All`**
4. **Add permissions**
5. **Grant admin consent for \<tenant\>** — mandatory. Application permissions
   never work without it, and this is the single most common reason a first sync
   fails with `403`.

Verify the **Status** column reads *Granted for \<tenant\>* with a green tick.

> Application permissions are tenant-wide and bypass per-user consent. `User.Read.All`
> is read-only, but it reads *every* user. If policy requires narrowing that, use
> [application access policies](https://learn.microsoft.com/graph/auth-limit-mailbox-access)
> or sync from a scoped group instead.

No new secret is needed — sync reuses the `ENTRA_SSO_CLIENT_SECRET` already in
`.env`.

---

## 5.3 API flow

```
  WP-Cron (or "Run Sync Now")
        |
        v
  Sync_Service::run()
        |
        |-- open sync_log row  (status = running)
        |
        v
  Graph_Client::access_token()
        POST /{tenant}/oauth2/v2.0/token
        grant_type=client_credentials
        scope=https://graph.microsoft.com/.default
        -> cached in a transient until 60s before expiry
        |
        v
  Graph_Client::fetch_all_users()          ---- FETCH PHASE ----
        GET /v1.0/users?$select=...&$top=999
        follow @odata.nextLink until exhausted
        retry 429 / 5xx / transport errors with backoff
        |
        |   any page fails after the retry budget?
        |   -> return WP_Error, WRITE NOTHING, keep existing data
        |
        v
  Directory_Repository::upsert() x N       ---- COMMIT PHASE ----
        keyed on object_id, stamped with this run_id
        |
        v
  Directory_Repository::remove_not_in_run()
        deletes rows not stamped with this run
        |
        v
  close sync_log row (success / partial), purge old log rows
```

### Fetch-then-commit

The whole directory is retrieved into memory before a single row is written.
This is the design decision that makes the *"keep previous data if the API is
unavailable"* guarantee hold.

Streaming rows in as they arrive would leave the directory half-updated after an
outage — and then the reconciliation pass would delete everyone who happened to
be on a page that never arrived. Buffering means a failed run is a complete
no-op.

The cost is memory: roughly 2 KB per user, so ~40 MB for a 20,000-person
directory. Raise PHP's memory limit or lower the page size beyond that.

A run that returns **zero** users is treated as a failure rather than an empty
directory, because in practice that means a missing permission, not a tenant
with no staff. Deleting every record on a `403` would be an unpleasant surprise.

### Retry and backoff

`Graph_Client::get_with_retry()`:

| Response | Behaviour |
|---|---|
| `200` | Return the body |
| `401` | Refresh the token and retry **once** — the cached token may have been revoked |
| `429` | Retry, honouring `Retry-After` |
| `5xx` | Retry with exponential backoff |
| other `4xx` | **Fail immediately** — a `403` will not fix itself, and retrying makes throttling worse |
| transport error | Retry with backoff |

Backoff is `500ms × 2^(attempt−1)`, capped at 32s, with **full jitter** (the
actual delay is random between half the ceiling and the ceiling). Jitter matters
when several sites share a tenant: without it, every client throttled at the
same instant retries at the same instant and the spike simply repeats. A
`Retry-After` header always wins over the computed delay.

Five attempts maximum. `retry_count` on the log row records how hard the run had
to work — a rising count is an early warning that you are close to the tenant's
throttling limits.

---

## 5.4 Scheduler setup

The job is registered with `wp_schedule_event()` under the hook
`entra_sso_run_directory_sync`. Interval options: every 15 minutes, every 30
minutes, hourly, twice daily, or daily. The first two are registered by the
plugin via the `cron_schedules` filter.

Configure it at **Settings → Directory Sync**.

### WP-Cron is not a real cron

WordPress fires scheduled events on page loads. **With no traffic, nothing
runs** — on an intranet that is quiet overnight or at weekends, that is exactly
when you would expect a sync to happen.

For anything beyond a demo, disable WP-Cron and drive it from the system
scheduler. In `wp-config.php`:

```php
define( 'DISABLE_WP_CRON', true );
```

Then, on Linux:

```cron
*/15 * * * * cd /var/www/html && wp cron event run --due-now --quiet
```

On Windows, create a Scheduled Task running:

```powershell
docker compose run --rm wpcli wp cron event run --due-now
```

Check what is scheduled:

```powershell
docker compose run --rm wpcli wp cron event list
```

Run it once by hand:

```powershell
docker compose run --rm wpcli wp cron event run entra_sso_run_directory_sync
```

### Overlap protection

A run refuses to start while another is in flight. Two concurrent syncs would
each treat the other's records as stale and fight over the reconciliation pass.
Runs still open after 15 minutes are assumed dead, closed as `failed`, and no
longer block new ones.

---

## 5.5 Displaying the directory

### Shortcode

```
[entra_sso_directory]
[entra_sso_directory department="Engineering" per_page="12" show_search="no"]
```

| Attribute | Default | Notes |
|---|---|---|
| `department` | *(all)* | Must match Entra exactly |
| `per_page` | `24` | 1–100 |
| `show_search` | `yes` | |
| `show_filter` | `yes` | Department dropdown |
| `orderby` | `display_name` | `display_name`, `department`, `job_title` |
| `order` | `ASC` | |

### Gutenberg block

**Employee Directory**, under Widgets. It is a *dynamic* block: markup is
produced by the same PHP renderer the shortcode uses, on every request. Nothing
is saved into post content, so directory data can never go stale in a saved
post, and the editor preview is the real output rather than an approximation.

### Visibility

*Only show the directory to signed-in users* is **on** by default. Staff names,
job titles and email addresses are personal data; publishing them to anonymous
visitors is a decision that should be made deliberately.

---

## 5.6 Verifying it works

A smoke test covering the schema, repositories, reconciliation, run logging and
the outage-safety guarantee — without calling Graph, so it is safe to run before
the tenant is configured:

```powershell
docker compose run --rm wpcli wp eval-file scripts/selftest.php
```

It inserts synthetic records under a `selftest-` prefix and removes them
afterwards, so it can never touch real synced people.

---

## 5.7 Troubleshooting

| Symptom | Cause |
|---|---|
| `403` from Graph | `User.Read.All` missing, or admin consent not granted. This is the usual first-run failure. |
| `Graph returned no users` | Same as above — treated as a failure so existing data is kept. |
| `AADSTS7000215` | Wrong client secret. You pasted the Secret ID rather than the Value. |
| Never runs on schedule | WP-Cron needs traffic. See §5.4. |
| `A sync is already running` | A previous run is in flight, or died and has not yet aged out. Wait 15 minutes. |
| Memory exhausted | Lower **Records per API request**, or raise PHP's `memory_limit`. |
| Rising `retry_count` | You are approaching the tenant's throttling limits. Sync less often. |
| Records vanished | Only possible after a *successful* fetch. Someone was removed or disabled in Entra — or turn off **Remove departed users**. |
