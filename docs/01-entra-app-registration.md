# 1. Registering the application in Microsoft Entra ID

You need three values out of this document: **Directory (tenant) ID**,
**Application (client) ID**, and a **client secret**. Everything else is
configuration inside Entra that makes the role claims show up in the token.

Do this in the [Microsoft Entra admin center](https://entra.microsoft.com).
You need at least the **Application Administrator** role, or **Cloud Application
Administrator**, to create the registration and assign app roles.

---

## 1.1 Create the registration

1. **Identity → Applications → App registrations → New registration**
2. **Name**: `WordPress SSO Demo`
3. **Supported account types**: *Accounts in this organizational directory only
   (single tenant)*.
   Pick a multi-tenant option only if you genuinely need external orgs — it
   widens who can obtain a token, and the plugin then relies solely on the `tid`
   check to keep other directories out.
4. **Redirect URI**: choose platform **Web**, then enter exactly:

   ```
   http://localhost:8080/entra-sso/callback/
   ```

   The trailing slash matters. Entra matches redirect URIs literally.
5. Add a **second** redirect URI for the return trip after signing out:

   ```
   http://localhost:8080/
   ```

   Entra only honours a `post_logout_redirect_uri` that is itself registered as
   a redirect URI. Omit this and signing out dead-ends on a Microsoft
   "You have signed out" page instead of returning to your site — which looks
   like a broken flow on a recording.
6. **Register**.

> The exact URI your site will send is shown at the top of
> **Settings → Entra ID SSO** in WordPress. If you change the site URL or switch
> to plain permalinks, copy the new value from there and update it here.

### Why plain HTTP is allowed here

Entra rejects `http://` redirect URIs in general, but makes an exception for
loopback addresses. `http://localhost:8080/...` is accepted; `http://10.0.0.5/...`
or `http://mysite.local/...` are not. For any real deployment, use HTTPS.

## 1.2 Copy the IDs

On the registration's **Overview** page, copy into `.env`:

| Entra field | `.env` key |
|---|---|
| Directory (tenant) ID | `ENTRA_SSO_TENANT_ID` |
| Application (client) ID | `ENTRA_SSO_CLIENT_ID` |

## 1.3 Create a client secret

1. **Certificates & secrets → Client secrets → New client secret**
2. Description `wordpress-sso`, expiry 6 months (shorter is better; put the
   renewal in a calendar).
3. **Add**, then immediately copy the **Value** column into
   `ENTRA_SSO_CLIENT_SECRET` in `.env`.

> Copy the **Value**, not the **Secret ID**. The Value is shown exactly once —
> navigate away and it is gone forever, and you will have to create a new one.
> Pasting the Secret ID by mistake produces `AADSTS7000215: Invalid client secret`
> at the token-exchange step.

## 1.4 Add the optional claims the plugin uses

**Token configuration → Add optional claim → ID token**, then tick:

- `email`
- `upn`
- `family_name`
- `given_name`

Accept the prompt to add the required Microsoft Graph `profile` permission if it
appears.

Without `email`, users whose directory record has no mail attribute cannot be
provisioned, and you will see *"Entra ID did not return an email address for this
user"*.

## 1.5 Define the app roles

This is what drives the WordPress role assignment.

**App roles → Create app role**, once per role:

| Display name | Allowed member types | Value | Description |
|---|---|---|---|
| WordPress Administrator | Users/Groups | `WordPress.Administrator` | Full control of the WordPress site |
| WordPress Editor | Users/Groups | `WordPress.Editor` | Publish and manage all posts and pages |
| WordPress Author | Users/Groups | `WordPress.Author` | Publish and manage their own posts |
| WordPress Subscriber | Users/Groups | `WordPress.Subscriber` | Read-only access |

The **Value** column is what lands in the token's `roles` claim and what the
plugin's mapping table matches on. It must match character for character —
`scripts/configure.php` pre-loads exactly these four values.

## 1.6 Assign people to roles

App roles only appear in a token once the user is actually assigned. This is done
on the *enterprise application*, not the registration:

1. **Identity → Applications → Enterprise applications → WordPress SSO Demo**
2. **Users and groups → Add user/group**
3. Pick the user, pick the role, **Assign**.
4. Repeat for each test user you want to demo — one per WordPress role is ideal.

> **Assignment is not instant.** Allow a minute or two, and note that a user
> already holding a valid Entra session may keep their old `roles` claim until it
> refreshes. During the demo, sign out fully between users.

### Optional: require assignment

**Enterprise applications → WordPress SSO Demo → Properties →
Assignment required? = Yes** makes Entra refuse tokens to anyone not explicitly
assigned. That is a cleaner control than relying on the plugin's *"refuse
sign-in for unmatched users"* option, because it stops the request at the IdP.

## 1.7 Grant consent

**API permissions** should list `openid`, `profile`, `email` (delegated,
Microsoft Graph). If your tenant has user consent disabled, click
**Grant admin consent for \<tenant\>** so users are not blocked by a consent
prompt they cannot approve.

---

## Using security groups instead of app roles

App roles are the better fit for this job: the value is a stable string you can
read, and assignment is scoped to this one application. Use groups when you need
to reuse directory groups that already exist.

1. **Token configuration → Add groups claim**
2. Select **Security groups**
3. Under **ID**, set the format to **Group ID**
4. In WordPress, add mapping rules with **Match on = Entra group object ID** and
   paste each group's Object ID as the value.

Two caveats:

- The claim carries **object IDs (GUIDs), not group names**, so the mapping table
  will not be self-documenting. Note which GUID is which.
- A user in more than ~150 groups gets an overage claim instead of the group list,
  and the `groups` claim will be absent. App roles have no such limit.

---

## Checklist before you move on

- [ ] Redirect URI registered exactly as WordPress reports it
- [ ] Tenant ID, client ID and secret **Value** in `.env`
- [ ] `email` and `upn` optional claims added to the ID token
- [ ] Four app roles created with the `WordPress.*` values
- [ ] At least one test user assigned to each role you plan to demonstrate
- [ ] Admin consent granted if user consent is disabled

Next: [role mapping and testing each role](02-role-mapping.md).
