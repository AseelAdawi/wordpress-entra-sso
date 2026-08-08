# Enterprise Intranet: Entra ID SSO & Directory Sync

A WordPress intranet where staff sign in with their Microsoft work account, their
WordPress role is derived from their directory role, and the company staff
directory is synced from Microsoft Graph into custom database tables on a
schedule.

WordPress core lives in this directory; everything the project adds is a
self-contained plugin in [wp-content/plugins/entra-id-sso/](wp-content/plugins/entra-id-sso/).

---

## Architecture

Three decoupled subsystems, so each can be reasoned about and changed on its own.

```
┌─ Authentication ──────────────────────────────────────────────┐
│  class-oidc-client   OIDC discovery, PKCE, code exchange      │
│  class-jwt           RS256 verification, claim validation     │
│  class-login-handler button, redirect, callback, logout       │
│  class-role-mapper   claims  ->  WordPress role               │
│  class-user-manager  provisioning, role sync, guardrails      │
└───────────────────────────────────────────────────────────────┘
┌─ Data ────────────────────────────────────────────────────────┐
│  class-schema                dbDelta, versioning, upgrades    │
│  class-directory-repository  the synced directory             │
│  class-sync-log-repository   one row per sync run             │
│  class-logger                auth + sync events               │
└───────────────────────────────────────────────────────────────┘
┌─ Synchronisation ─────────────────────────────────────────────┐
│  class-graph-client   app-only token, paging, backoff         │
│  class-sync-service   fetch-then-commit, run logging          │
│  class-scheduler      wp_schedule_event, custom intervals     │
└───────────────────────────────────────────────────────────────┘
        │
        └─> class-directory-display  shortcode + dynamic block
```

### Decisions worth knowing

**Custom tables, not post meta.** The directory is relational, filtered by
department and sorted by name. As post meta each attribute would need its own
JOIN, and sorting past a few hundred rows becomes impractical. Three tables are
created with `dbDelta()` and versioned through an upgrade routine.

**Identity is keyed on the Entra object ID**, never on email. Addresses change;
object IDs do not.

**Fetch-then-commit.** A sync retrieves the entire directory into memory before
writing a single row. If Graph is unavailable or throttled past the retry
budget, nothing is written and the last good data survives untouched. Streaming
rows in as they arrive would leave the directory half-updated, and the
reconciliation pass would then delete everyone on a page that never arrived.

**Zero users is a failure, not an empty directory.** In practice it means a
missing Graph permission. Deleting every record on a `403` would be a nasty
surprise.

**The block is dynamic.** It shares the shortcode's PHP renderer, so the editor
preview and the published page cannot drift, and synced data can never go stale
inside saved post content.

---

## Features

### Single sign-on
- OpenID Connect Authorization Code Flow with PKCE against Entra ID v2.0.
- Full ID token validation: RS256 signature against the tenant's published JWKS,
  plus issuer, audience, tenant, nonce and expiry. `alg: none` and HMAC-signed
  tokens are rejected before any key lookup.
- Users provisioned automatically on first sign-in.
- Entra app roles, security groups or email domain map to WordPress roles,
  re-applied on every login so revoking access in Entra takes effect here.

### Directory sync
- Scheduled via `wp_schedule_event()` — 15 min, 30 min, hourly, twice daily or daily.
- Microsoft Graph `/users` with app-only credentials and `@odata.nextLink` paging.
- Exponential backoff with full jitter, honouring `Retry-After`; one token
  refresh on `401`; immediate failure on non-retryable `4xx`.
- Every run logged: start, end, duration, records processed/created/updated/removed,
  API requests, retries, and the error.

### Admin
- **Settings → Entra ID SSO** — connection, role mapping, login behaviour, sign-in log.
- **Settings → Directory Sync** — last sync, record count, next run, run history,
  and a **Run Sync Now** button.

### Front end
- `[entra_sso_directory]` shortcode and an **Employee Directory** Gutenberg block,
  with search, department filter and pagination.
- `[entra_sso_login_button]`, `[entra_sso_logout_button]`, `[entra_sso_userinfo]`.

---

## Requirements

- Docker Desktop
- A Microsoft Entra ID tenant you can create an app registration in

Nothing else on the host — no PHP, MySQL or web server needed.

## Quick start

```powershell
Copy-Item .env.example .env
notepad .env            # tenant ID, client ID, client secret
.\scripts\setup.ps1
```

Then open <http://localhost:8080/wp-login.php>.

Start with [docs/01-entra-app-registration.md](docs/01-entra-app-registration.md) —
it takes about ten minutes and produces the three values `.env` needs.

### Why `localhost:8080`

Entra refuses plain-HTTP redirect URIs for every host except loopback.
`http://localhost:8080/...` is registerable as-is; a LAN address would need real
HTTPS.

---

## Commands

```powershell
.\scripts\setup.ps1          # start / reconfigure (idempotent)
.\scripts\lint.ps1           # php -l over the plugin
.\scripts\reset.ps1          # drop the database for a clean demo

docker compose run --rm wpcli wp eval-file scripts/selftest.php     # data-layer smoke test
docker compose run --rm wpcli wp cron event list
docker compose run --rm wpcli wp cron event run entra_sso_run_directory_sync
docker compose logs -f wordpress
```

## Documentation

1. [Entra ID app registration](docs/01-entra-app-registration.md) — start here
2. [Role mapping](docs/02-role-mapping.md) — app roles vs. groups, testing each role
3. [Recording the demo](docs/03-recording-guide.md) — shot list and capture settings
4. [Troubleshooting](docs/04-troubleshooting.md) — every error and its cause
5. [Directory sync](docs/05-graph-sync.md) — **database schema, scheduler setup, API flow, Graph permissions**
6. [Recording the sync demo](docs/06-sync-recording-guide.md) — shot list, and how to take the API down on cue
7. [RTL and Arabic](docs/07-rtl-and-arabic.md) — logical-property CSS, Arabic translation, six plural forms

## Gutenberg block

**`entra-sso/employee-directory`** — "Employee Directory", under Widgets.

A dynamic block: `save()` returns `null` and the editor preview uses
`ServerSideRender` against the same PHP renderer the front end uses, so preview
and published output cannot drift. Registered against the `wp.*` globals, so the
plugin needs no npm build step.

Settings panel (`InspectorControls` → "Directory settings"):

| Control | Type | Attribute |
|---|---|---|
| Limit to department | `TextControl` | `department` |
| People per page | `RangeControl` 1–100 | `perPage` |
| Sort by | `SelectControl` — name / department / job title | `orderby` |
| Direction | `SelectControl` — asc / desc | `order` |
| Show search box | `ToggleControl` | `showSearch` |
| Show department filter | `ToggleControl` | `showFilter` |

Source: [block.json](wp-content/plugins/entra-id-sso/blocks/employee-directory/block.json) ·
[index.js](wp-content/plugins/entra-id-sso/blocks/employee-directory/index.js) ·
[renderer](wp-content/plugins/entra-id-sso/includes/class-directory-display.php)

The same renderer backs the `[entra_sso_directory]` shortcode.

## RTL / Arabic

Arabic UI translation ships with the plugin, and the CSS uses logical properties
so it mirrors under `dir="rtl"` without a second stylesheet.

```powershell
docker compose run --rm wpcli wp language core install ar
docker compose run --rm wpcli wp site switch-language ar     # en_US to switch back
```

## Demoing without a tenant

A mock Graph API ships with the project, so the sync can be run — and *broken* —
without an Entra tenant. It speaks the real protocol, so the plugin runs against
it unmodified.

```powershell
docker compose --profile demo up -d
.\scripts\demo-api.ps1 ok -Users 57      # healthy
.\scripts\demo-api.ps1 down              # 503 everywhere
.\scripts\demo-api.ps1 throttle -Budget 3  # 429 + Retry-After, then recovers
.\scripts\demo-api.ps1 empty             # 200 with zero users

docker compose run --rm wpcli wp eval-file scripts/sync.php
```

You cannot switch off Microsoft Graph to prove your retry logic works. This is
how the outage handling is both demonstrated and tested.

## Security

- Nonce **and** capability check on every state-changing admin request; neither
  substitutes for the other.
- Output escaped at the point of echo; input sanitised at the boundary.
- Every query through `$wpdb->prepare()`. `ORDER BY` columns come from an
  allow-list, since identifiers cannot be parameterised. `LIKE` terms go through
  `esc_like()`.
- Credentials read from `wp-config.php` constants in preference to the database,
  and redacted from all logging.
- Directory visibility defaults to signed-in users only — staff names, titles and
  email addresses are personal data.
- SSO-only mode ships with an emergency bypass URL, an exclusion list for
  break-glass accounts, and a hard refusal to demote the last administrator.

## Status

The SSO flow and the sync have not been exercised against a live tenant from this
repository — `.env` ships with placeholders. What *has* been verified: all PHP
parses, the three tables are created correctly by `dbDelta()`, and
`scripts/selftest.php` passes 28 checks covering the repositories, reconciliation,
run logging and the outage-safety guarantee.
