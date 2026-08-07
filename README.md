# WordPress with Microsoft Entra ID Single Sign-On

A working WordPress site where users sign in with their Microsoft work account
instead of a WordPress username and password. Their WordPress role
(Administrator, Editor, Author, Subscriber) is derived from their Entra ID app
role or security group on every sign-in.

WordPress core lives in this directory; the SSO implementation is a self-contained
plugin in [wp-content/plugins/entra-id-sso/](wp-content/plugins/entra-id-sso/).

---

## What it does

- **OpenID Connect Authorization Code Flow with PKCE** against the Microsoft
  identity platform v2.0 endpoints.
- **Full ID token validation** — RS256 signature checked against the tenant's
  published signing keys, plus issuer, audience, tenant, nonce, and expiry.
  `alg: none` and HMAC-signed tokens are rejected before any key lookup.
- **Automatic user provisioning** — first sign-in creates the WordPress account,
  keyed on the immutable Entra object ID rather than an email address.
- **Role mapping** — Entra app roles, security group object IDs, or email domain
  map to WordPress roles. Re-applied on every login so revoking access in Entra
  takes effect in WordPress.
- **Visible audit trail** — a dashboard widget, a users-list column, and a
  profile section show the exact claims received and how the role was decided.
- **Lockout protection** — SSO-only mode ships with an emergency bypass URL, an
  exclusion list for break-glass accounts, and a hard refusal to demote the last
  remaining administrator.

## Requirements

- Docker Desktop (the stack pulls WordPress + MariaDB images)
- A Microsoft Entra ID tenant you can create an app registration in

Nothing else is installed on the host — no PHP, MySQL or web server needed.

---

## Quick start

```powershell
# 1. Register the app in Entra ID and collect three values.
#    Full walkthrough: docs/01-entra-app-registration.md

# 2. Create your .env and fill in the three values.
Copy-Item .env.example .env
notepad .env

# 3. Bring everything up.
.\scripts\setup.ps1
```

The script starts the containers, installs WordPress, activates the plugin,
configures the role mappings, and creates the demo pages. It prints the site URL,
the local admin credentials, the redirect URI to register in Entra, and your
emergency bypass URL.

Then open <http://localhost:8080/wp-login.php> and click **Sign in with Microsoft**.

### Why `localhost:8080`

Entra ID refuses plain-HTTP redirect URIs for every host except loopback.
`http://localhost:8080/...` is registerable as-is; a LAN IP or hostname would
need real HTTPS. Keep the site on localhost for the demo.

---

## Everyday commands

```powershell
.\scripts\setup.ps1          # start / reconfigure (idempotent)
.\scripts\lint.ps1           # php -l over the plugin, using the container's PHP
.\scripts\reset.ps1          # drop the database for a clean first-login demo

docker compose logs -f wordpress
docker compose run --rm wpcli wp user list
docker compose down          # stop, keep data
```

## Where things are

| Path | What |
|---|---|
| [wp-content/plugins/entra-id-sso/](wp-content/plugins/entra-id-sso/) | The SSO plugin |
| [includes/class-oidc-client.php](wp-content/plugins/entra-id-sso/includes/class-oidc-client.php) | Discovery, PKCE, code exchange, token validation |
| [includes/class-jwt.php](wp-content/plugins/entra-id-sso/includes/class-jwt.php) | JWS parsing, RS256 verification, claim checks |
| [includes/class-role-mapper.php](wp-content/plugins/entra-id-sso/includes/class-role-mapper.php) | Claims → WordPress role |
| [includes/class-login-handler.php](wp-content/plugins/entra-id-sso/includes/class-login-handler.php) | Button, redirect, callback, logout |
| [scripts/configure.php](scripts/configure.php) | Post-install site configuration |
| [docs/](docs/) | Setup, role mapping, recording guide, troubleshooting |

## Documentation

1. [Entra ID app registration](docs/01-entra-app-registration.md) — start here
2. [Role mapping](docs/02-role-mapping.md) — app roles vs. groups, and how to test each role
3. [Recording the demo](docs/03-recording-guide.md) — shot list and capture settings
4. [Troubleshooting](docs/04-troubleshooting.md) — every error the plugin can emit, and its cause

## Security notes

- The client secret belongs in `.env`, which reaches PHP as the
  `ENTRA_SSO_CLIENT_SECRET` constant. It is never written to the database and is
  redacted from the plugin's log.
- `.env` is gitignored. Rotate the secret if it is ever committed or shown on
  screen during a recording.
- The plugin's log stores claim values (object IDs, group IDs, email addresses)
  but never tokens or codes. Turn logging off in production once the flow is
  confirmed working.
