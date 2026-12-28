# HANDOFF — UI Branding 12.1.0

## Current state

- Candidate version: `12.1.0`.
- Target platform: GLPI 12.x only; PHP 8.3 or newer.
- Branch: `12.1.0-sql-storage`.
- Pull request: https://github.com/monta990/mod/pull/25
- The PR branch is based directly on `main`; keep follow-up fixes focused and preserve the current clean-start behavior.
- Keep the PR open until the exact updated commit passes CI/security review and the installation ZIP has been tested on a staging GLPI 12.x instance.

## 12.1.0 breaking behavior

- The active preferences are stored only in GLPI's `glpi_configs` table under context `mod`.
- Updating to 12.1.0 resets the Page Title and branding feature toggles to built-in defaults. This intentionally requires administrators to re-enter their preferences.
- The former `settings.ini` file is not imported. After the reset marker commits, deletion is attempted on a best-effort basis; failures are logged and activation continues with the inert file left unread.
- The former `modifiers.ini` defaults file is removed; the default values are declared in `ConfigurationStorage`.
- The reset marker is `settings_reset_version=12.1.0-clean-start-uploads`. It is separate from the plugin schema version so reactivation and subsequent updates do not reset preferences again.
- The previous `settings_migrated` marker and INI import routine are removed.

## SQL persistence

- `glpi_configs` (`mod` context) stores the active settings.
- `glpi_plugin_mod_resources` stores active resource selectors, filenames, SHA-256 hashes, sizes and mtimes.
- GLPI's `Migration` API manages schema evolution and plugin-owned configuration keys.
- The SQL selector catalog is authoritative and starts empty during the 12.1.0 reset. No legacy JSON selector is imported or recovered.
- Obsolete `resource-fingerprints.json` files are deleted on a best-effort basis and are never read. If cleanup is blocked by filesystem permissions, they remain inert.
- Existing uploaded bytes remain under `GLPI_PLUGIN_DOC_DIR/mod/uploads/`, but old filenames and selectors are not auto-discovered. Administrators must upload resources again; new uploads are published as immutable SHA-256-addressed files.

## Preserved behavior

- During each plugin install/update, UI Branding removes managed image files that are not selected in the current SQL manifest. The first 12.1.0 reset empties the manifest, so all previous managed images are removed; later updates preserve selected images and prune only obsolete versions. Unrelated files, symlinks and staging directories are preserved. No CronTask or runtime request sweep is used.
- No legacy filename conversion or JSON selector migration/recovery runs during installation.
- The 12.1.0 reset clears any resource-selector rows present in SQL as part of the same transaction as the preference reset.
- Unrelated files in the persistent plugin directory remain untouched.
- Upload validation, staging, immutable publication, locking, SHA-256 verification, ETags, conditional requests and CSP-safe previews remain in place.
- Resource lookups reuse a validated SQL manifest snapshot for the current PHP request. `saveConfiguration()` deliberately reads SQL directly after acquiring `LOCK_EX` and clears request caches after publication.
- No image cleanup task or runtime sweep is registered. The one-time reset removes previously managed uploads; content-addressed files created later are retained to avoid interfering with in-flight asset responses.

## Documentation and release

- `README.md` has a new centered logo, compatibility badges, feature overview and explicit 12.1.0 breaking-change notice.
- `logo.png` is generated from the tracked SVG master by `scripts/generate-assets.py` and included in the install ZIP beside README.md.
- `CHANGELOG.md` documents the preference reset, retired INI files and SQL architecture.
- `TESTING.md` covers the clean-start reset, re-upload requirement, SQL-only selector behavior, transaction rollback, idempotent reactivation, request-local manifest caching and one-time managed-upload cleanup.
- `scripts/package.sh` verifies `mod/logo.png` is present and rejects retired INI files from the ZIP.

## Validation required

- Run PHP syntax, PHPStan/Psalm, Twig, JavaScript, gettext, MariaDB and security workflows on the updated commit.
- Verify the SQL tests prove the first install/update resets all five preference fields, clears selector rows and that a second install/activation preserves settings saved afterward.
- Verify the first 12.1.0 reset deletes all previous plugin-managed uploads, preserves unrelated files and staging directories, and later install/update passes preserve active SQL-selected assets while pruning unselected managed versions.
- Verify the upgrade test proves an undeletable `settings.ini` does not block activation, obsolete JSON manifests are retired, old selectors are ignored, managed upload bytes are removed only on the first reset, unrelated files are retained, and current user uploads are not removed on reactivation.
- Install the exact `mod-12.1.0.zip` on a disposable GLPI 12.0.x instance upgraded from 12.0.x and on a clean GLPI 12.x instance.
- Confirm the administrator can re-enter settings and newly uploaded image previews render correctly.
- Do not merge solely because the ZIP builds; complete the staging acceptance checklist first.
