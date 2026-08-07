# 2. Role mapping

## How a role is chosen

On every sign-in, after the ID token has been validated, the plugin walks the
mapping rules **top to bottom and stops at the first match**. Order therefore
encodes precedence: put the most privileged rule first, or a user who is both an
Administrator and a Subscriber in Entra will land on whichever rule you listed
higher.

If no rule matches, one of two things happens depending on your settings:

- **Fallback role** (default) — the user is signed in with the role you chose,
  normally Subscriber.
- **Refuse sign-in** — tick *"Unmatched users → Refuse sign-in"*. The user
  authenticates successfully at Entra but never gets a WordPress session.

The decision is recorded verbatim and shown in three places: the dashboard
widget, the user's profile screen, and the plugin's log.

## The three things you can match on

| Match on | Claim | Value to enter | Notes |
|---|---|---|---|
| Entra app role | `roles` | The app role's **Value**, e.g. `WordPress.Editor` | Recommended. Readable, app-scoped, no size limit. |
| Entra group object ID | `groups` | The group's **Object ID** (a GUID) | Reuses existing directory groups. Breaks past ~150 group memberships. |
| Email domain | `email` / `upn` | `contoso.com` | Coarse. Useful for "everyone from a partner org is a Subscriber". |

Matching is case-insensitive and whitespace-trimmed on both sides.

## The default configuration

`scripts/configure.php` installs these rules:

| # | Match on | Value | WordPress role |
|---|---|---|---|
| 1 | App role | `WordPress.Administrator` | Administrator |
| 2 | App role | `WordPress.Editor` | Editor |
| 3 | App role | `WordPress.Author` | Author |
| 4 | App role | `WordPress.Subscriber` | Subscriber |

Fallback role: **Subscriber**. Role sync on every login: **on**.

Edit them at **Settings → Entra ID SSO** in wp-admin, or change the array in
`scripts/configure.php` and re-run `.\scripts\setup.ps1`.

## Role sync

With *"Re-apply the mapped role on every sign-in"* enabled, WordPress is brought
back in line with Entra at each login. Moving someone from Editor to Subscriber
in Entra demotes them in WordPress the next time they sign in — this is what
makes the directory the single source of truth.

Turn it off if you want Entra to decide the *initial* role only and then manage
roles by hand in WordPress.

### The guardrails

Three things stop a mapping mistake from locking you out:

1. **The last administrator is never demoted.** If applying a rule would leave
   the site with zero administrators, the change is refused and the reason is
   logged.
2. **The exclusion list** (*"Never touch these logins"*) holds usernames that SSO
   will never re-role and that keep password sign-in even in SSO-only mode. Your
   local `admin` account is added here by the setup script.
3. **The emergency bypass URL** re-enables the password form for 30 minutes.
   It is printed by `setup.ps1` and shown on the settings screen.

---

## Testing each role

To demonstrate all three roles convincingly you need three test users in Entra,
each assigned to a different app role.

### Creating test users

**Identity → Users → All users → New user → Create new user**. Create, say:

| User | App role assignment | Expected WordPress role |
|---|---|---|
| `wp-admin-demo@yourtenant.onmicrosoft.com` | WordPress Administrator | Administrator |
| `wp-editor-demo@yourtenant.onmicrosoft.com` | WordPress Editor | Editor |
| `wp-sub-demo@yourtenant.onmicrosoft.com` | WordPress Subscriber | Subscriber |

Assign each one under **Enterprise applications → WordPress SSO Demo → Users and
groups**, as described in [the registration guide](01-entra-app-registration.md#16-assign-people-to-roles).

New Entra users are forced to change their password at first sign-in. **Log each
test user in once before recording** so the demo does not detour through a
password-change screen.

### Verifying a mapping worked

After signing in, check any of:

- The **role badge in the WordPress toolbar** (top right) — shows the role, with
  a padlock when the session came from Entra.
- **Dashboard → Your sign-in** — the claims received and the decision made.
- **Users → All Users** — the *Entra SSO* column shows who is linked and when
  they last signed in.
- **Settings → Entra ID SSO → Sign-in log** — the step-by-step trace.

### Switching users cleanly

Entra keeps its own session, so signing out of WordPress alone will silently sign
you straight back in as the same person. To genuinely switch users:

- Leave *"Also end the Entra ID session when logging out"* enabled (the default),
  **or**
- Use a private/incognito window per user, **or**
- Visit <https://login.microsoftonline.com/common/oauth2/v2.0/logout> between users.

The private-window approach is the most reliable for a recording, because each
window starts with no Entra session at all and you always get the full account
picker.

---

## Changing a role live during a demo

A convincing way to show that Entra is the source of truth:

1. Sign in as the Editor test user — the toolbar shows **Editor**.
2. In Entra, change that user's app role assignment to **WordPress Subscriber**.
3. Sign out, sign in again.
4. The toolbar now shows **Subscriber**, and *Dashboard → Your sign-in* explains
   which rule matched.

Allow a minute between step 2 and step 3 for the assignment to propagate.
