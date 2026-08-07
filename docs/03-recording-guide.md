# 3. Recording the demo

A shot list for the screen recording: login button → redirect to Entra ID →
sign in → back in WordPress with the right role applied.

Target length is **60–90 seconds**. Reviewers watch for four specific moments —
the redirect leaving your site, the Microsoft-hosted sign-in, the return, and the
role visibly assigned — so the recording only needs to make those four
unmistakable.

---

## Before you hit record

### Prepare the site

```powershell
# Optional but recommended: wipe the database so the recording shows a genuine
# first-time provisioning, with the account being created on the fly.
.\scripts\reset.ps1
.\scripts\setup.ps1
```

### Prepare the browser

- Use a **private / incognito window**. No Entra session means you get the full
  account picker rather than a silent one-click sign-in — the redirect is much
  more visible, and it avoids showing your own account in the picker.
- Zoom to **110–125%** (`Ctrl` + `+`). Text in a 1080p recording is small.
- Close other tabs. The tab strip is in frame the whole time.
- Turn off any password-manager or extension popups.

### Check what is on screen

Anything visible is in the deliverable. Before recording:

- [ ] Close the terminal if `.env` or the client secret was ever echoed there.
- [ ] Do not open **Settings → Entra ID SSO** with the secret field focused.
- [ ] Do not open the `.env` file.
- [ ] Bookmarks bar hidden (`Ctrl+Shift+B`) if it holds anything personal.
- [ ] Use the demo accounts, not your own work account.
- [ ] Desktop notifications silenced — Windows **Focus assist → Alarms only**.

Tenant IDs and object IDs appearing on screen are not secrets, but if this is
going to a public audience, `reset.ps1` plus a throwaway trial tenant is the
cleaner path.

### Have these ready in tabs

1. `http://localhost:8080/` — the demo site, signed out
2. `http://localhost:8080/wp-admin/options-general.php?page=entra-id-sso` — only
   if you want to show the log at the end

---

## Capture tools on Windows

| Tool | Get it | Good for |
|---|---|---|
| **Xbox Game Bar** | Built in — `Win`+`G`, then `Win`+`Alt`+`R` to start/stop | Fastest option. Records the focused window only. Output: `Videos\Captures\*.mp4` |
| **OBS Studio** | <https://obsproject.com> | Best quality and a visible cursor highlight. Use *Display Capture*, 1920×1080, 30 fps |
| **ScreenToGif** | <https://www.screentogif.com> | Short GIF for embedding in a ticket or PR |
| **PowerPoint** | Insert → Screen Recording | Already installed in most orgs |

Game Bar is enough here. One caveat: it records a single window and stops when
focus changes, so keep everything in one browser window — which this demo does
anyway.

**Settings that matter:** 1920×1080, 30 fps, and make sure the cursor is
captured (OBS: it is on by default; Game Bar: always on).

---

## The shot list

> Move deliberately. Pause about a second before each click so the viewer's eye
> catches up. Dead air while a page loads is fine — do not fill it.

### Shot 1 — the starting point (0:00–0:08)

Open `http://localhost:8080/wp-login.php` in the private window.

Let the login screen sit for a beat. The **Sign in with Microsoft** button is
visible above the standard WordPress password form — that contrast is the point:
both paths exist, and you are about to take the SSO one.

*Optionally* scroll the address bar into focus to show this is your own site on
`localhost:8080`.

### Shot 2 — the redirect out (0:08–0:15)

Click **Sign in with Microsoft**.

Do not move the mouse while the page transitions. The address bar changing from
`localhost:8080` to `login.microsoftonline.com` is the single most important
frame in the recording — it proves the browser genuinely left your site for
Microsoft's identity platform.

### Shot 3 — authenticating at Entra ID (0:15–0:35)

The Microsoft sign-in page appears.

1. Enter the test user's address, e.g. `wp-editor-demo@yourtenant.onmicrosoft.com`
2. **Next**
3. Enter the password
4. **Sign in**
5. Answer the *"Stay signed in?"* prompt — pick **No** so repeat takes behave
   identically

Let the branded Microsoft page be clearly readable. If your tenant enforces MFA,
that step lands here too and is worth showing — it demonstrates the WordPress
site inheriting the directory's security policy for free.

### Shot 4 — back in WordPress, with a role (0:35–1:00)

The browser returns to `localhost:8080` and lands on the dashboard (for users who
can edit content) or the home page (for Subscribers).

This is where you prove the role was assigned. Show **two** of these:

- **The toolbar badge**, top right — the role name with a padlock icon marking
  an Entra-authenticated session. Hover it; the tooltip reads
  *"Signed in through Entra ID"*.
- **Dashboard → Your sign-in** widget — the strongest evidence. It shows the
  UPN, the Entra object ID, the app roles that arrived in the token, and a plain
  sentence explaining the decision: *"Matched app role 'WordPress.Editor' →
  editor"*.
- **The left-hand admin menu** — visibly narrower for an Editor than an
  Administrator. No Plugins, no Settings, no Users.

Scroll slowly. Do not cut away while the widget is still being read.

### Shot 5 — a second role, to prove the mapping (1:00–1:30, optional but worth it)

One user proves SSO works. Two prove the *role mapping* works.

1. Close the private window entirely
2. Open a fresh private window
3. Sign in as the Administrator test user
4. Show the toolbar now reads **Administrator**, and the admin menu has the full
   set of items including Plugins and Users

Cheapest way to make the recording convincing. If you only have time for one
extra shot, make it this one.

### Shot 6 — the audit trail (optional, +10s)

**Settings → Entra ID SSO → Sign-in log** shows the flow's own account of what
happened: redirect issued, ID token validated, role applied. Useful if the
audience is technical.

Do not scroll up into the Connection section while recording — the secret field
lives there.

---

## After recording

- **Trim** the dead time at the start and end. Game Bar output goes to
  `Videos\Captures\`; Windows **Photos** or **Clipchamp** trims without
  re-encoding.
- **Watch it once, muted.** If the four key moments are not obvious without
  narration, re-shoot.
- **Check the file size.** 90 seconds at 1080p30 is typically 15–40 MB. If a
  ticket system caps uploads, export at 720p or convert to GIF for the key 10
  seconds.
- **Scrub for secrets** before sharing — a frame of the settings page or a
  terminal is easy to miss.

## If something goes wrong mid-take

Do not try to recover on camera. Stop, fix it, start over — a clean 60-second
take reads far better than a 3-minute one with a detour. The most common
interruptions:

| What you see | Fix before the next take |
|---|---|
| *"Update your password"* at Microsoft | Sign the test user in once beforehand |
| It signs in instantly with no prompt | You were not in a private window, or the Entra session is still live |
| `AADSTS50011` redirect URI mismatch | [Troubleshooting](04-troubleshooting.md#aadsts50011) |
| Lands on the home page, not the dashboard | Expected for Subscribers — use the Editor or Admin account, or show the `[entra_sso_userinfo]` table on the home page instead |
| Wrong role in the badge | The app role assignment has not propagated yet, or a higher mapping rule matched first |

---

## Narration script (if you want voice-over)

> "This is a WordPress site with no password login for staff. I click *Sign in
> with Microsoft* — and the browser leaves my site entirely for
> login.microsoftonline.com, Microsoft's identity platform. I sign in with my
> work account. Entra authenticates me, and redirects back to WordPress with a
> signed token. WordPress validates that token, finds my directory role, and
> applies it. I'm now signed in as an Editor — I never created a WordPress
> password, and this panel shows exactly which Entra app role produced that
> WordPress role."

About 35 seconds read at a natural pace.
