# 4. Troubleshooting

Two places to look first:

- **Settings → Entra ID SSO → Sign-in log** — the plugin's own trace of the flow.
- `docker compose logs -f wordpress` — PHP errors and HTTP status codes.

---

## Errors from Entra ID

These appear on the WordPress login screen prefixed with *"Entra ID returned…"*,
or in the URL as `AADSTS` codes.

### AADSTS50011

> The redirect URI specified in the request does not match the redirect URIs
> configured for the application.

The URI registered in Entra differs from what the plugin sent — by a trailing
slash, the port, http vs https, or case.

1. Open **Settings → Entra ID SSO**. The exact URI in use is at the top.
2. Copy it verbatim into **App registration → Authentication → Web →
   Redirect URIs**.

Most common cause: permalinks changed. With pretty permalinks the plugin sends
`http://localhost:8080/entra-sso/callback/`; with plain permalinks it sends
`http://localhost:8080/?entra_sso=callback`. Changing the permalink setting
silently changes the redirect URI.

### AADSTS7000215

> Invalid client secret provided.

You pasted the **Secret ID** instead of the secret **Value**, or the secret has
expired. Create a new one under **Certificates & secrets**, copy the *Value*
column, and put it in `.env`. Then:

```powershell
docker compose up -d --force-recreate wordpress
```

The container reads `.env` only at startup, so editing it without recreating the
container changes nothing.

### AADSTS650057 / AADSTS500011

The resource or client ID is wrong. Re-copy the **Application (client) ID** from
the app registration's Overview page.

### AADSTS90094 — admin consent required

The tenant has user consent disabled. In **API permissions**, click
**Grant admin consent for \<tenant\>**.

### AADSTS50105 — user not assigned

**Assignment required** is on for the enterprise application, and this user has
no assignment. Add them under **Enterprise applications → Users and groups**.

---

## Errors from the plugin

### "ID token issuer … did not match the expected issuer"

The `tid` in the token is not the tenant you configured. Usually a stale tenant
ID in `.env`, or a multi-tenant app receiving a token from a different directory.

### "ID token nonce did not match the login request"

The token is not the one this browser asked for — a replayed or stale response.
Almost always benign in practice: an old callback URL was re-opened, or the
browser restored a tab. Start the sign-in fresh.

### "This login request has expired or was already used"

The state transient is gone. Causes, in order of likelihood:

- More than 15 minutes elapsed on the Microsoft sign-in page.
- The callback URL was refreshed or opened twice — state is deliberately
  single-use, so the second attempt fails.
- An object cache was flushed mid-flow.

### "This sign-in could not be verified as originating from your browser"

The state cookie was missing on the way back. Check:

- Cookies are not blocked for `localhost`.
- You did not start the flow in one browser and finish in another.
- `SITE_URL` in `.env` matches the address bar exactly. Starting at
  `127.0.0.1:8080` but having WordPress configured for `localhost:8080` sets the
  cookie on a different origin than the one that returns.

### "No signing key matching kid … was found"

The tenant rotated its signing keys. The plugin refetches automatically once; if
it still fails, click **Test tenant connection** on the settings page to clear
the cache.

### "Entra ID did not return an email address for this user"

The `email` claim is absent. Either add it as an optional claim
([registration guide §1.4](01-entra-app-registration.md#14-add-the-optional-claims-the-plugin-uses)),
or give the directory user a mail attribute. Guest accounts and users without a
mailbox commonly hit this.

### "No role mapping matched and unmatched users are denied access"

Working as configured. Either assign the user an app role in Entra, or turn off
*"Refuse sign-in"* so the fallback role applies. Check
**Dashboard → Your sign-in** on a working account to see what the `roles` claim
actually contains.

---

## The role is wrong

Look at **Dashboard → Your sign-in**, which shows both the claims that arrived
and the rule that matched.

| Symptom | Cause |
|---|---|
| `roles` claim is empty | The user has no app role assignment on the **enterprise application**. Assigning at the registration level does nothing. |
| `roles` has the right value but the wrong WP role was applied | An earlier mapping rule matched first. Rules are first-match-wins, top to bottom. |
| Role never changes between logins | *"Re-apply the mapped role on every sign-in"* is off, or the username is on the exclusion list. |
| Administrator stayed Administrator after being demoted in Entra | The safety net refused to remove the last administrator. Create a second admin, then retry. |
| `groups` claim missing entirely | The groups claim is not configured, or the user is in more than ~150 groups and got an overage claim instead. Use app roles. |

Changes to app role assignments take a minute or two to propagate, and a user
with a live Entra session may carry the old claim until it refreshes. Sign out
fully — or use a private window — when testing a change.

---

## Locked out

You enabled SSO-only mode and cannot sign in. In order of preference:

**1. The emergency bypass URL.** Printed by `setup.ps1` and shown on the settings
page. It re-enables the password form for 30 minutes:

```
http://localhost:8080/wp-login.php?entra_sso_bypass=<key>
```

**2. Recover the key from the database:**

```powershell
docker compose run --rm wpcli wp option get entra_sso_settings --format=json
```

**3. Turn SSO-only off outright:**

```powershell
docker compose run --rm wpcli wp eval "`$s = get_option('entra_sso_settings'); `$s['force_sso'] = 0; update_option('entra_sso_settings', `$s); echo 'done';"
```

**4. Deactivate the plugin entirely:**

```powershell
docker compose run --rm wpcli wp plugin deactivate entra-id-sso
```

The account listed in *"Never touch these logins"* keeps password sign-in at all
times — this is why `setup.ps1` puts your local admin there.

---

## Stack problems

### The site does not respond at localhost:8080

```powershell
docker compose ps
docker compose logs wordpress
```

Port already taken? Change `SITE_PORT` **and** `SITE_URL` in `.env`, update the
redirect URI in Entra to match, then `.\scripts\setup.ps1`.

### Changes to `.env` have no effect

Containers read environment at startup:

```powershell
docker compose up -d --force-recreate wordpress
```

### "Error establishing a database connection"

MariaDB is still initialising on a cold start. Wait ~20 seconds. If it persists,
`docker compose logs db` — a mismatched `DB_PASSWORD` against an existing volume
is the usual cause, and `.\scripts\reset.ps1` clears it.

### PHP fatal error after editing the plugin

```powershell
.\scripts\lint.ps1
```

Runs `php -l` over every plugin file using the container's PHP.

### Starting completely over

```powershell
.\scripts\reset.ps1     # drops the database volume; files are untouched
.\scripts\setup.ps1
```
