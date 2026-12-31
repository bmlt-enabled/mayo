# Translations

The Mayo Events Manager plugin is internationalized and ready for translation.

- **Text domain:** `mayo-events-manager`
- **Domain path:** `/languages`

## Translation files

This directory holds:

- `mayo-events-manager.pot` — the translation template (English source strings). **Tracked in git.**
- `mayo-events-manager-{locale}.po` — translator-edited message files per locale (e.g. `mayo-events-manager-es_ES.po`). **Tracked in git** — the single source of truth.
- `mayo-events-manager-{locale}.mo` — compiled message catalogs that WordPress loads at runtime. **Generated; not committed.**
- `mayo-events-manager-{locale}-{handle}.json` — JSON message catalogs for translatable strings used in JavaScript bundles. The `{handle}` matches the registered script handle (`admin-bundle`, `mayo-admin`, `mayo-public`). **Generated; not committed.**

WordPress automatically loads `.mo` files via `load_plugin_textdomain()`, and JavaScript translations via `wp_set_script_translations()`. Both are wired up in `mayo-events-manager.php` and the relevant component initializers.

The `.mo` and per-handle `.json` files are derived artifacts compiled from the `.po` sources. They are produced by `make i18n` (which runs `make translations` for JSON and `make mo` for `.mo`) and are generated automatically during the release/latest CI builds. `make mo` uses `msgfmt` when gettext is installed and otherwise falls back to `scripts/compile-mo.php`, a dependency-free compiler whose output is byte-identical to `msgfmt --no-hash` (force it with `make mo MSGFMT=`). Contributors only need to commit `.po` (and, when source strings change, `.pot`) updates.

## Creating or updating the POT file

From the plugin root:

```bash
make pot
# or
composer make-pot
```

This runs `scripts/generate-pot.php`, which needs only PHP. It walks the PHP and JavaScript sources and extracts the `__()`, `_e()`, `_n()`, `esc_html__()`, etc. calls that use the plugin's text domain.

Commit the regenerated file along with any change that adds, edits or removes a translatable string. CI runs `make pot-check`, which fails and lists the differences when the strings in the template don't match the source. It ignores line references and the creation date, so moving code around doesn't require a regeneration.

## Translating to a new locale

1. Copy `mayo-events-manager.pot` to `mayo-events-manager-{locale}.po` (for example `mayo-events-manager-fr_FR.po`).
2. Open the new file in [Poedit](https://poedit.net/) or your editor of choice and translate the `msgstr` entries.
3. Save it. Poedit will produce a `.mo` automatically; otherwise compile with `msgfmt`:

   ```bash
   msgfmt mayo-events-manager-fr_FR.po -o mayo-events-manager-fr_FR.mo
   ```

4. Generate per-script JSON files for the JavaScript translations (requires WP-CLI):

   ```bash
   wp i18n make-json languages/ --no-purge
   ```

5. Drop the resulting `.po`, `.mo`, and `.json` files in this `languages/` directory.

## Translating on WordPress.org

Once the plugin is hosted on WordPress.org, translations are also coordinated through [translate.wordpress.org](https://translate.wordpress.org/). Locale packages installed by users will live in `wp-content/languages/plugins/` and take precedence over files shipped here.

## Submitting translations

Pull requests adding or updating `.po` / `.mo` files for a locale are welcome. Please regenerate the POT with `make pot` before submitting so the strings and source line references stay current.
