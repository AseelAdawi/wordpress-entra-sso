# 6. Recording the sync demo

A shot list for a screen recording covering scheduler setup, sync execution and
logs, synced data on the front end, and — the part most demos skip — what
happens when the API is unavailable.

Target length **2–3 minutes**. Longer than the SSO clip because there are four
distinct things to show and the failure scenario needs a beat to land.

---

## Why this is recordable without a tenant

Everything below runs against a **mock Graph API** that ships with the project
([docker/mock-graph/router.php](../docker/mock-graph/router.php)). It speaks the
real protocol — client-credentials token grant, `/v1.0/users` with `$select` and
`$top`, `@odata.nextLink` paging — so the plugin runs against it completely
unmodified. Nothing is stubbed inside the plugin itself; it genuinely issues
HTTP requests, pages through results and writes rows.

Two reasons this matters more than convenience:

1. You do not need an Entra tenant, Graph permissions or admin consent to record.
2. **You can take the API down on cue.** You cannot switch off Microsoft Graph
   to prove your retry logic works, and an outage you cannot reproduce is one
   you cannot demonstrate — or test.

Be upfront in the recording that this is a local stand-in. Claiming a mock is
production Graph is the kind of thing that unravels badly in a follow-up
question. "I'm pointing this at a local mock so I can take it offline on
demand" is a stronger line than pretending.

---

## Setup before recording

```powershell
# 1. Start everything, including the mock API
docker compose --profile demo up -d

# 2. Confirm the mock is healthy and serving a full directory
.\scripts\demo-api.ps1 ok -Users 57

# 3. Populate the directory so there is data to show
docker compose run --rm wpcli wp eval-file scripts/sync.php

# 4. Sanity check
.\scripts\demo-api.ps1 status
```

Open two windows and size them so both are readable:

- **Browser** at `http://localhost:8080/wp-admin/options-general.php?page=entra-id-sso-sync`
- **PowerShell** in the project directory, font size up (`Ctrl` + scroll)

Log in as `alaa_najjar`. Zoom the browser to 110–125%.

### Before you hit record

- [ ] Close anything showing `.env` or a real client secret
- [ ] Windows **Focus assist → Alarms only**
- [ ] Bookmarks bar hidden (`Ctrl+Shift+B`)
- [ ] `.\scripts\demo-api.ps1 ok -Users 57` has been run, so you start healthy

---

## The shot list

### Shot 1 — the scheduler (0:00–0:30)

**Settings → Directory Sync.**

Let the four status cards sit for a beat: records in directory, last successful
sync, next scheduled run, schedule.

Then scroll to **Settings** and talk through:

- **Scheduled sync** on
- **Frequency** — open the dropdown to show the range (15 min → daily). The two
  sub-hourly options are registered by the plugin through the `cron_schedules`
  filter; WordPress ships only hourly, twicedaily and daily.
- **Departed users** — mention that removal only ever happens after a completely
  successful fetch. This sets up Shot 4.

Optionally cut to the terminal to prove the job is genuinely on the schedule:

```powershell
docker compose run --rm wpcli wp cron event list
```

`entra_sso_run_directory_sync` appears with its next run time.

> Worth saying out loud: WP-Cron only fires when the site gets traffic, so in
> production you disable it and drive `wp cron event run --due-now` from a real
> system cron. It shows you know the difference.

### Shot 2 — running a sync, and the log (0:30–1:10)

Click **Run Sync Now**.

The page reloads with a success notice giving records processed, created,
updated, removed and the API request count.

Scroll to **Sync history**. This is the shot that earns the "logs" requirement —
one row per run with started, status, trigger, duration, processed/new/updated/
removed, requests, retries, and error.

Point out that the row is opened *before* the first API call and closed at the
end, so a run killed by a PHP timeout leaves a visible `running` row rather than
vanishing without trace.

Run it a second time and let the viewer see **0 created, 57 updated** — the sync
is idempotent, keyed on the Entra object ID rather than email.

### Shot 3 — the data on the front end (1:10–1:40)

Navigate to **http://localhost:8080/staff-directory/**.

Show:
- The card grid of synced people
- The **count** — "57 people"
- **Search** — type `Hopper`, submit, one result
- **Department filter** — pick Engineering, show it narrow
- **Pagination** at 24 per page

Mention it is rendered from the custom table, not by calling Graph on page load —
which is the entire point of syncing.

If you want to show the block rather than the shortcode: edit any page, insert
**Employee Directory** from the block inserter, and note the preview is
server-rendered by the same PHP as the front end, so it cannot drift.

### Shot 4 — the API goes down (1:40–2:20) ← the bonus

This is the most valuable 40 seconds in the recording.

**First, establish the baseline.** Back on the Directory Sync screen, point at
**Records in directory: 57**.

**Take the API down**, on camera, in the terminal:

```powershell
.\scripts\demo-api.ps1 down
```

It prints `Mock Graph API is now: down — Returning 503 on both token and users
endpoints.`

**Click Run Sync Now.**

Wait through it — the retries take a few seconds, and that pause is the point.
The client makes 5 attempts with exponential backoff before giving up.

The screen returns a **red error notice**:

> Graph returned HTTP 503 after 5 attempts. Service is temporarily unavailable.

Now land the two things that matter:

1. **Records in directory: still 57.** Nothing was deleted. The sync buffers the
   entire directory in memory and writes nothing until every page has been
   fetched, so a failed run is a complete no-op rather than a half-update.
2. **The sync history row** shows `failed`, the error code, the message, and a
   **retry count of 4** — visible proof the backoff ran rather than failing on
   the first error.

**Bring it back:**

```powershell
.\scripts\demo-api.ps1 ok
```

Run the sync again — green, 57 updated, back to normal.

### Shot 5 — throttling and recovery (2:20–2:50, optional)

Stronger than the outage shot for a technical audience, because it shows
recovery rather than just failure.

```powershell
.\scripts\demo-api.ps1 throttle -Budget 3
```

The API now returns `429` with `Retry-After: 2` for the next three requests,
then serves normally.

Click **Run Sync Now**. It **succeeds** — and the history row shows
**retries: 3**. The client honoured `Retry-After`, backed off, and completed.

Worth mentioning: the backoff uses full jitter, so when several sites share a
tenant they do not all retry in the same instant and re-create the spike.

### Shot 6 — the empty-result guard (optional, +15s)

```powershell
.\scripts\demo-api.ps1 empty
```

The API returns `200` with zero users — the shape of a *successful* response
that has lost its permission.

**Run Sync Now** fails with *"Graph returned no users. Existing data was kept."*
and the record count stays at 57.

A naive implementation would treat that as an empty directory and delete
everyone. In practice a zero-user response almost always means a missing
`User.Read.All` permission or revoked consent, so it is treated as a failure.

Restore with `.\scripts\demo-api.ps1 ok`.

---

## Failure modes reference

| Command | What the API does | What the plugin should do |
|---|---|---|
| `.\scripts\demo-api.ps1 ok` | Normal, 57 users | Success |
| `.\scripts\demo-api.ps1 ok -Users 250` | 250 users | Success, multiple pages |
| `.\scripts\demo-api.ps1 down` | `503` everywhere | 5 attempts, fail, keep data |
| `.\scripts\demo-api.ps1 throttle -Budget 3` | `429` + `Retry-After: 2`, then recovers | Back off, retry, **succeed** |
| `.\scripts\demo-api.ps1 empty` | `200` with zero users | Fail, keep data |
| `.\scripts\demo-api.ps1 slow -LatencyMs 5000` | 5s per request | Success, slowly |
| `.\scripts\demo-api.ps1 status` | — | Prints current mode |

Watch requests arrive at the mock in real time — good picture-in-picture
material:

```powershell
docker compose logs -f mock-graph
```

---

## Running it all from the terminal instead

If you would rather record a terminal than a browser, every step has a CLI
equivalent:

```powershell
docker compose run --rm wpcli wp eval-file scripts/sync.php      # run a sync
docker compose run --rm wpcli wp cron event list                 # show schedule
docker compose run --rm wpcli wp eval-file scripts/selftest.php  # 40 checks
```

`scripts/sync.php` prints status, counts, API calls, retries and elapsed time,
and on failure prints the error alongside **how many records survived** — which
makes the outage guarantee legible in a single frame.

---

## Switching back to real Graph

The mock is opt-in. To point at Microsoft again, comment these out of `.env` and
recreate the container:

```env
# ENTRA_SSO_GRAPH_BASE=http://mock-graph:8081/v1.0
# ENTRA_SSO_LOGIN_BASE=http://mock-graph:8081
```

```powershell
docker compose up -d --force-recreate wordpress
```

With those unset the plugin talks to `graph.microsoft.com` and the mock container
is simply never started. The Directory Sync screen warns whenever a non-Microsoft
endpoint is configured, so you cannot leave it pointed at the mock by accident.
