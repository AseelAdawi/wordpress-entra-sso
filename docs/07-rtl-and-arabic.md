# 7. RTL and Arabic

The plugin's UI strings are translated into Arabic and its stylesheets mirror
under `dir="rtl"`. Verified on this stack: `<html dir="rtl" lang="ar">`, every
plugin string in Arabic, 24 directory cards rendering correctly.

---

## Switching the site to Arabic

```powershell
docker compose run --rm wpcli wp language core install ar
docker compose run --rm wpcli wp site switch-language ar
```

Back to English:

```powershell
docker compose run --rm wpcli wp site switch-language en_US
```

The site ships in English. Arabic is installed and ready, one command away.

## How RTL is handled

**No separate RTL stylesheet.** The CSS uses logical properties, so the same
file works in both directions:

| Instead of | Use | Why |
|---|---|---|
| `border-left` | `border-inline-start` | Becomes the right edge in RTL |
| `text-align: left` | `text-align: start` | Follows document direction |
| `margin-left` | `margin-inline-start` | Mirrors automatically |

Flexbox and Grid already mirror themselves under `dir="rtl"`, so the directory's
card grid, filter bar and pagination needed no changes.

This is worth preferring over WordPress's traditional `-rtl.css` convention: one
file cannot drift out of sync with its mirror, and logical properties have been
supported by every browser in WordPress's support matrix for years.

## Translations

| File | Purpose |
|---|---|
| `languages/entra-id-sso-ar.po` | Editable source, 25 strings |
| `languages/entra-id-sso-ar.mo` | Compiled binary WordPress loads |

Recompile after editing the `.po`:

```powershell
docker compose run --rm wpcli wp eval-file scripts/make-mo.php
```

Verify WordPress can actually load the result:

```powershell
docker compose run --rm wpcli wp eval-file scripts/check-mo.php
```

### Why there is a custom .mo compiler

Neither the WordPress nor the WP-CLI image ships gettext, so `msgfmt` is
unavailable. [scripts/make-mo.php](../scripts/make-mo.php) compiles the format
directly rather than adding a build dependency to a plugin that otherwise has
none. It handles multi-line strings, the header entry, and plural entries with
any number of forms.

### Arabic plurals

Arabic has **six** plural forms, not two. The `.po` declares:

```
Plural-Forms: nplurals=6; plural=(n==0 ? 0 : n==1 ? 1 : n==2 ? 2 : n%100>=3 && n%100<=10 ? 3 : n%100>=11 ? 4 : 5);
```

So `%s person / %s people` carries six translations — zero, one, two, few, many,
other. Shipping the English two-form header would render "2 أشخاص" where Arabic
requires the dual "شخصان".

---

## Two failures worth knowing about

Both were silent. Translations simply did not appear, with no error anywhere.

### 1. `hash_addr = 0` in the .mo header

WordPress's MO reader derives the translations-table length as
`hash_addr - translations_addr` and rejects the file unless that equals
`total * 8`. Writing `0` there makes the subtraction negative, so
`import_from_file()` returns `false`.

The spec permits *no hash table* (length 0); it does not permit a meaningless
offset. `hash_addr` must point at the end of the translations table.

### 2. Missing `Domain Path` header

More insidious. The plugin declared:

```php
 * Text Domain: entra-id-sso
```

…but not `Domain Path: /languages`. WordPress's just-in-time loader only consults
`WP_LANG_DIR/plugins/` unless that header tells it there is a bundled directory
to look in.

The symptoms are actively misleading:

- `load_plugin_textdomain()` returns **`true`**
- The `.mo` is present, valid, and parses correctly when read directly
- `is_textdomain_loaded()` returns **`false`**
- `__()` returns the original English

Both are why `scripts/check-mo.php` exists: it validates the file against
WordPress's own reader and prints the plugin headers, so the next person gets an
answer in one command instead of bisecting.

---

## What is not covered

**Page content is not translated.** Gettext translates plugin UI strings, not
post content. The demo pages' body text stays English in Arabic mode — a real
multilingual site needs Polylang, WPML or WordPress multisite for that.

**The block editor panel is not translated at runtime.** The strings in
`blocks/employee-directory/index.js` are wrapped in `wp.i18n.__` and present in
the `.po`, but JavaScript translations need a JED-format JSON file registered via
`wp_set_script_translations()`. The PHP-rendered output the block previews *is*
translated, since it comes from the same server-side renderer as the front end.

**No live Arabic URL.** Everything above is verified on `localhost:8080`. A public
RTL URL needs hosting.
