<p align="center">
  <img src="logo.png" alt="UI Branding logo" width="104">
</p>
<h1 align="center">UI Branding</h1>
<p align="center">
  <strong>GLPI plugin — Customize the application title, logos, login background and favicon without modifying GLPI core files.</strong>
</p>
<p align="center">
  <a href="https://github.com/glpi-project/glpi"><img src="https://img.shields.io/badge/GLPI-12.x-blue" alt="GLPI 12.x"></a>
  <a href="https://www.php.net/"><img src="https://img.shields.io/badge/PHP-%3E%3D8.3-purple" alt="PHP 8.3 or newer"></a>
  <a href="https://www.gnu.org/licenses/gpl-3.0.html"><img src="https://img.shields.io/badge/License-GPL%20v3%2B-green" alt="GPL v3 or later"></a>
  <a href="https://github.com/monta990/mod/releases"><img src="https://img.shields.io/github/downloads/monta990/mod/total" alt="GitHub downloads"></a>
</p>

---

## Overview

UI Branding gives GLPI administrators a supported way to personalize the interface. It provides a central configuration page for application identity and visual assets, while keeping GLPI core files untouched.

The plugin targets **GLPI 12.x** and uses GLPI's native plugin autoloader, Symfony Controllers, Twig, SQL configuration storage and a plugin-owned resource table.

> [!CAUTION]
> ## BREAKING CHANGE — UI Branding 12.1.0
>
> Updating from 12.0.x to 12.1.0 **resets all UI Branding preferences to their default values**. Existing values from `settings.ini` are not imported. The plugin attempts to delete the obsolete file after the SQL reset succeeds; if filesystem permissions prevent deletion, the update continues and the leftover file remains inert because this release never reads it.
>
> After updating, open UI Branding configuration and enter the application title and enable the logo, background and favicon options again. Previously uploaded image files remain on disk, but their saved selectors are discarded and old filenames are not auto-selected. Re-upload the custom images you want to use after updating.
>
> Back up the GLPI database and `GLPI_PLUGIN_DOC_DIR/mod/` before updating. This reset is intentional and is not reversed by reinstalling or reactivating the plugin.

## Features

- 🏷️ Customize the GLPI application title.
- 🖼️ Replace standard navigation and login logos.
- 🌗 Use separate black and white logos for GLPI light and dark themes.
- 🌄 Customize the public login-page background.
- 🌐 Replace the browser favicon.
- 👁️ Preview saved and newly selected assets before saving.
- 🔒 Validate file format, MIME type, image structure, dimensions and upload size.
- ⚡ Publish immutable SHA-256-addressed assets with matching ETags and conditional HTTP caching.
- 💾 Store active preferences and resource metadata in SQL.
- 🧰 Preserve uploaded image files across plugin updates.
- 🔎 Check the latest stable GitHub release without blocking the configuration page when GitHub is unavailable.
- 🛡️ Serve public resources through allowlisted GLPI Controllers; upload data is never assigned directly to DOM URL attributes.

## Requirements

| Component | Supported version |
|---|---|
| GLPI | 12.x (`>=12.0.0 <13.0.0`) |
| PHP | 8.3 or newer |
| CI runtimes | PHP 8.3, 8.4, 8.5 and 8.6 |
| Database | MySQL/MariaDB supported by the GLPI installation |

The plugin uses GLPI's native PSR-4 autoloader. A plugin-local Composer installation, private `vendor/` directory or npm runtime dependency is not required.

## Installation

1. Download the latest `mod-12.1.0.zip` package from [GitHub Releases](https://github.com/monta990/mod/releases).
2. Extract the archive. It contains one top-level directory named `mod/`.
3. Place that directory in the GLPI plugin directory, resulting in `<GLPI_ROOT>/plugins/mod/`.
4. Open **Setup → Plugins**.
5. Install and enable **UI Branding**.
6. Open the UI Branding configuration page and apply the required settings.

Do not install this release on GLPI 10, GLPI 11, GLPI 13 or newer.

## Updating from UI Branding 12.0.x

This release has an intentional configuration reset. Do not uninstall the previous version before updating.

1. Back up the GLPI database and `GLPI_PLUGIN_DOC_DIR/mod/`.
2. Replace the plugin code with the 12.1.0 package, keeping the plugin folder name `mod`.
3. In GLPI, open **Setup → Plugins** and run the plugin **Update** action.
4. Open UI Branding configuration and re-enter the Page Title and enable the desired branding options.
5. Re-upload every custom logo, background and favicon you want to keep using. Previous upload bytes remain on disk, but their SQL selectors are deliberately cleared and the old files are not automatically selected.
6. Clear the GLPI and browser caches if the old branding remains visible.

During the update, the plugin:
- Initializes the settings in GLPI's `glpi_configs` table under context `mod`, using default values.
- Resets prior UI Branding preference values exactly once for 12.1.0. Reactivation and later updates do not repeat the reset.
- Attempts to remove the obsolete `settings.ini` file after the SQL reset marker has been committed. If deletion fails, the plugin logs the failure and continues; the file is never read by this release.
- Does not read or import `resource-fingerprints.json`, `.backup` or `.previous`; the SQL resource-selector table starts empty.
- Does not convert or discover legacy upload filenames. Existing upload bytes remain on disk, but administrators must upload again every custom image they want to use.

**The old preferences are not restored.** The application title and feature toggles must be set again in the configuration page.

## Configuration

The configuration page is available to users with GLPI's configuration update permission.

| Setting | Purpose |
|---|---|
| Page Title | Changes the application name displayed by GLPI. |
| Show custom logos | Enables the configured navigation and login logos. |
| Enable theme-based logo modifications | Uses separate black and white resources according to the active GLPI theme. |
| Show login background | Enables the uploaded public login-page background. |
| Show custom favicon | Enables the uploaded browser favicon. |

When theme-based logos are enabled, upload white variants for dark surfaces and black variants for light surfaces. The plugin selects the appropriate asset using GLPI's active theme.

Saved images are shown when the page opens. Newly selected images are previewed on canvas, and clearing a selection restores the saved preview. The selected image and new settings are applied only after saving.

### Image requirements

Dimensions are minimums; larger images are accepted.

| Resource | Format | Minimum dimensions | Maximum upload size |
|---|---|---:|---:|
| Small navigation mark | PNG | 40 × 40 px | 1 MiB |
| Medium navigation logo | PNG | 100 × 55 px | 1 MiB |
| Large/login logo | PNG | 220 × 130 px | 1 MiB |
| Theme small white/black marks | PNG | 40 × 40 px | 1 MiB |
| Theme medium white/black logos | PNG | 100 × 55 px | 1 MiB |
| Theme large white/black logos | PNG | 220 × 130 px | 1 MiB |
| Login background | JPG/JPEG | 1920 × 1080 px | 5 MiB |
| Favicon | ICO | Valid ICO with a supported embedded image | 512 KiB |

Uploads are validated before publication. If an upload fails validation, the existing resource is not intentionally replaced.

## Upgrade to 12.1.0 — breaking configuration reset

Upgrading to 12.1.0 starts UI Branding configuration as if the plugin were installed for the first time. The Page Title, feature toggles and image selectors return to built-in defaults. Values from `settings.ini` and selectors from `resource-fingerprints.json` (including backup files) are never imported or recovered. Obsolete INI/JSON cleanup is best-effort. A file that cannot be deleted because of filesystem permissions is logged and left inert; the 12.1.0 runtime never reads those files.

During the first 12.1.0 clean-start update, UI Branding removes its own previously uploaded images from `GLPI_PLUGIN_DOC_DIR/mod/uploads/` because their selectors are reset. On later plugin installs/updates, only managed files no longer selected in SQL are removed; selected custom images remain. Unrelated files, symbolic links and staging directories are left untouched. Upload the custom images you want to use again after the 12.1.0 update.

Before upgrading, back up both the GLPI database and `GLPI_PLUGIN_DOC_DIR/mod/`. Rolling back requires restoring plugin code, database and the persistent plugin directory from the same pre-upgrade backup. Reinstalling an older ZIP alone does not restore the previous configuration.

## Storage and architecture

UI Branding uses SQL for all active preferences and resource selectors:

| Storage | Purpose |
|---|---|
| `glpi_configs` (`mod` context) | Active title and feature preferences. |
| `glpi_plugin_mod_resources` | Active resource filename, SHA-256, size and modification time. |
| `GLPI_PLUGIN_DOC_DIR/mod/uploads/` | Uploaded image files, stored under immutable content-addressed filenames. |
| Legacy JSON manifests | Not used by 12.1.0; selectors start empty and only SQL rows select uploaded images. |

There is no `settings.ini` configuration file and no `modifiers.ini` defaults file in 12.1.0. Defaults are defined in the SQL storage component and new settings are written directly to GLPI's database.

Configure PHP with `upload_max_filesize` of at least 5 MiB and `post_max_size` of at least 16 MiB so a form submission containing multiple replacements is not truncated.

## Applying changes and cache

After saving, UI Branding recommends clearing the GLPI and browser caches. Use **Clear cache** on the configuration page to reset GLPI caches. Refresh the browser when an old logo, favicon or background remains visible.

Fingerprint-based asset URLs are updated when resources change. Asset responses include MIME types, ETags and Last-Modified headers and support conditional requests.

## GitHub version check

The configuration page checks the latest stable GitHub Release. Drafts and pre-releases are ignored. Successful checks are cached for six hours; failed checks are retried after five minutes. Network failures do not prevent the configuration page from loading or changing saved settings.

## Uninstall

Uninstalling UI Branding is different from updating it. The uninstall hook removes the plugin-owned SQL table, preference keys and persistent data directory. Back up custom image files before uninstalling.

## Development and validation

The source repository includes:
- `TESTING.md` — installation, upgrade, visual, SQL and release validation checklist.
- `CHANGELOG.md` — release history and compatibility notes.
- `HANDOFF.md` — current implementation and review status.
- `scripts/` and `tests/` — asset generation, packaging and regression tests.

CI validates PHP 8.3–8.6, MariaDB-backed SQL tests, JavaScript, translations, reproducible ZIP generation and security analysis. Manual installation and upgrade testing on a staging GLPI 12.x instance is still required before production deployment.

## Project

- [Source repository](https://github.com/monta990/mod)
- [Pull request #25](https://github.com/monta990/mod/pull/25)
- [Releases](https://github.com/monta990/mod/releases)
- [Changelog](CHANGELOG.md)
- [Testing guide](TESTING.md)
- [License](LICENSE)
