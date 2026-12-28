# UI Branding — Testing Guide

This document describes the checks for UI Branding 12.1.0 on GLPI 12.x. Run installation, upgrade and visual checks on a disposable or staging instance before deploying to production.

## 1. Test environment

Required target platform:

- GLPI 12.x.
- PHP 8.3 or newer.
- A web server/PHP configuration supported by the tested GLPI installation.
- An administrator account with GLPI's configuration update permission.

The required stable CI matrix is PHP 8.3, 8.4, 8.5 and 8.6. PHP 8.6 is part of the stable, blocking CI matrix. The PHP 8.6 job installs stable packages from packages.sury.org on Ubuntu 24.04; it does not use the pinned setup-php action's `8.6` selector, which currently resolves to a nightly build.

Before testing an update, back up the database and `GLPI_PLUGIN_DOC_DIR/mod/`. Record the active page title, enabled branding options, and the names of existing files under `uploads/`. The 12.1.0 upgrade intentionally resets preference values; do not expect them to be migrated.

## 2. Installation and access

- [ ] Extract the ZIP and confirm it contains exactly one top-level directory: `mod/`.
- [ ] Install and enable UI Branding through **Setup → Plugins**.
- [ ] Confirm GLPI reports the plugin as compatible on the target GLPI 12.x minor release.
- [ ] Open the configuration page as a user with configuration update permission.
- [ ] Open the configuration page as a user without that permission and confirm access is denied.
- [ ] Confirm the page renders without PHP/Twig errors and the installed version is shown.

## 3. Configuration and visual behavior

### General settings

- [ ] Change the Page Title, save, and confirm the application name changes.
- [ ] Disable custom logos and confirm the plugin does not apply its logo stylesheet.
- [ ] Enable custom logos and confirm the selected logo set is displayed.
- [ ] Enable custom favicon and verify it is applied on both authenticated and public login pages.
- [ ] Enable the login background and verify it appears on the public login page.
- [ ] Disable each option and verify the corresponding customization is no longer applied.
- [ ] Save settings without selecting replacement files and confirm existing uploads are retained.

### Standard logos

- [ ] Upload a valid PNG at or above each minimum: small 40×40, medium 100×55, and large/login 220×130.
- [ ] Upload a larger-than-minimum PNG and confirm it is accepted.
- [ ] Enable standard logos and inspect the collapsed sidebar, expanded navigation and login page.

### Theme-based logos

- [ ] Enable theme-based logos and verify the standard-logo upload section is hidden while the theme-specific section is available.
- [ ] Upload the white small/medium/large assets and the black small/medium/large assets.
- [ ] Test a light GLPI theme and confirm black variants are selected.
- [ ] Test a dark GLPI theme and confirm white variants are selected.
- [ ] Verify the small collapsed-sidebar mark remains legible against the dark sidebar.

### Background and favicon

- [ ] Confirm the saved background preview appears when the page opens; select a valid JPG/JPEG background and verify its canvas preview before saving.
- [ ] Confirm the saved favicon preview appears; select a valid ICO and verify its canvas preview or safe filename fallback, then verify the browser tab/favicon after saving.
- [ ] Replace each saved background, favicon, standard logo and theme logo; confirm the preview URL's `v` fingerprint changes and the new image is loaded despite the one-year immutable cache.
- [ ] Confirm uploaded resources use SHA-256-derived immutable filenames and the manifest stores the matching filename, hash, size and modification time in one entry.
- [ ] Replace a resource while an earlier response is still using it; confirm the old immutable file remains available and the new manifest entry selects the new file and hash together.
- [ ] When the plugin data directory is readable but not writable and no lock file exists, confirm existing branding assets remain available and no migration or manifest write is attempted.
- [ ] Cache settings, update the `mod` context from a second PHP worker, then save only one option; confirm the omitted settings retain the latest values from SQL.
- [ ] Confirm selecting a supported image displays a canvas preview, clearing the selection restores the saved image, and unsupported formats use literal filename text. Confirm no upload-derived value is assigned to a DOM URL attribute.

## 4. Upload validation and failure handling

Perform these checks with disposable test files:

- [ ] Reject a non-PNG file in a logo field.
- [ ] Submit a PNG below the corresponding minimum dimensions through its configuration form field; confirm validation rejects it and no previously selected resource is replaced.
- [ ] Reject a non-JPEG file in the background field.
- [ ] Reject a background below 1920×1080.
- [ ] Reject a malformed ICO or one without a valid embedded image.
- [ ] Accept an optimized 4K JPEG background at or below 5 MiB.
- [ ] Reject a background JPEG larger than 5 MiB, a logo PNG larger than 1 MiB and a favicon larger than 512 KiB.
- [ ] Submit multiple uploads where one is invalid and confirm no previously installed resource is partially replaced.
- [ ] Cause a settings save to fail after at least one key has been written and confirm every preference change is rolled back.
- [ ] Confirm errors are logged and the configuration page remains usable.


## 5. Upgrade and data preservation

Use a disposable test copy of a previous 12.0.x installation containing `settings.ini`, all three legacy JSON selector files, old administrator uploads, pre-existing SQL preferences and unrelated files.

- [ ] Update the plugin without uninstalling it.
- [ ] Confirm all UI Branding preferences are reset to the built-in defaults.
- [ ] Confirm `settings.ini` values are not imported into `glpi_configs`.
- [ ] Confirm the plugin attempts to delete `settings.ini` after the SQL reset commits. Simulate a deletion failure and verify activation/update still succeeds, a warning is logged, and the leftover file is never read.
- [ ] Confirm the `settings_reset_version` marker is set to `12.1.0-clean-start`
- [ ] Confirm the former `settings_migrated` and `resource_manifest_migrated` markers are removed.
- [ ] Confirm `glpi_plugin_mod_resources` exists and contains no selectors after the 12.1.0 reset, even when legacy JSON files contain valid entries.
- [ ] Confirm active, backup and previous JSON manifests are never read or imported and are removed when filesystem permissions allow.
- [ ] Confirm previous upload filenames and unversioned current filenames are not copied, discovered or selected automatically; managed legacy images enter the retirement queue after the clean reset and remain for at least 372 days.
- [ ] Confirm ordinary GLPI requests trigger opportunistic cleanup at most once every 24 hours, queue unselected managed images and delete them only after 372 days from retirement (one-year immutable-cache lifetime plus a seven-day grace period); no `CronTask` is registered or required.
- [ ] Confirm replacing an active upload starts its retirement timer when its SQL selector changes; old or new filemtime values must not shorten or extend the grace period.
- [ ] Confirm selected files remain protected even with expired queue timestamps, and symlinks, staging folders and unrelated files are never deleted.
- [ ] Confirm unrelated files and old grey-logo files remain untouched.
- [ ] Re-enter a custom Page Title and enable selected branding options, then run the plugin activation/update hook again; confirm the 12.1.0 reset does not erase the new preferences.
- [ ] Confirm bundled defaults are selected after the update and the administrator must upload again any custom image they want to use.
- [ ] Confirm `modifiers.ini` is absent from the source and installation package; PHP defaults are used on a clean installation.

The automated regression suite runs against MariaDB in CI. It verifies the one-time breaking reset, rollback after an injected mid-reset failure, transactional settings writes, SQL selector clearing, JSON non-import, best-effort INI cleanup, reactivation idempotency, SQL resource-selector round-trips, rejection of unsafe metadata and preservation-without-auto-selection of old upload files.

## 6. HTTP, caching and version-check behavior

- [ ] Confirm asset and stylesheet URLs are generated through GLPI's plugin URL prefix and work when GLPI is installed in a subdirectory.
- [ ] Confirm public asset Controllers serve only supported resource keys.
- [ ] Confirm asset responses have appropriate MIME types, ETag and Last-Modified headers.
- [ ] Repeat a request with matching conditional headers and verify a not-modified response where applicable.
- [ ] Change an uploaded asset and confirm the fingerprinted URL changes.
- [ ] Confirm the GitHub version check reports the latest stable release and ignores drafts/pre-releases. After upgrading the plugin, confirm the old version-check cache is bypassed and GitHub is queried again.
- [ ] Simulate GitHub/network unavailability and confirm the configuration page still loads and saved settings are unchanged.
- [ ] Confirm the successful version-check cache and failed-check retry behavior (six hours and five minutes respectively).

## 7. Automated checks

Run these from the repository root on a Linux CI-like environment. The asset build requires Python 3.12, the packages in `scripts/requirements-assets.txt`, DejaVu Sans Bold, and `gettext` (`msgfmt`).

```bash
sudo apt-get update
sudo apt-get install -y gettext fonts-dejavu-core
python3 -m pip install -r scripts/requirements-assets.txt

python3 scripts/generate-assets.py .
python3 tests/test-logo-contrast.py

node --check public/uibranding.js
node --check public/favicon.js
node --test tests/test-public-js.cjs

find setup.php hook.php src -type f -name '*.php' -print0 | xargs -0 -n1 php -l
php -l tests/validate-release.php
php -l tests/test-upgrade-preservation.php

php tests/test-upgrade-preservation.php
php tests/test-sql-storage.php
php tests/test-title-roundtrip.php
php tests/test-resource-fingerprint.php
php tests/test-upload-cleanup.php
php tests/test-resource-fingerprint-concurrency.php
php tests/test-upload-size-limits.php
php tests/test-github-version-checker.php
php tests/test-branding-route.php

for po in locales/*.po; do
    msgfmt --check --check-format -o "${po%.po}.mo" "$po"
done

php tests/validate-release.php

bash scripts/package.sh dist
bash scripts/package.sh dist-repeat
sha256sum dist/mod-12.1.0.zip dist-repeat/mod-12.1.0.zip
cmp --silent dist/mod-12.1.0.zip dist-repeat/mod-12.1.0.zip
unzip -l dist/mod-12.1.0.zip
```

The package check must confirm:

- [ ] Exactly one top-level `mod/` directory.
- [ ] `mod/README.md` and `mod/TESTING.md` are present.
- [ ] Generated runtime assets and compiled translation catalogs are present.
- [ ] Development scripts, source SVG, and development-only Markdown are absent.
- [ ] No obsolete GLPI-branded sample artwork is present.
- [ ] No private `vendor/`, Composer or npm runtime dependencies are included.

## 8. CI and security analysis

The SQL regression tests require a disposable MariaDB/MySQL database. In a local environment, set `UIBRANDING_TEST_DSN`, `UIBRANDING_TEST_DB_USER` and `UIBRANDING_TEST_DB_PASSWORD` before running the database-backed scripts. GitHub Actions provisions MariaDB 11.4 for the full PHP matrix.

The GitHub Actions workflows provide additional automated checks:

- PHP syntax checks and release metadata/layout validation.
- Breaking-upgrade and upload-preservation regression tests, including request-local SQL manifest caching and the 24-hour opportunistic trigger for 372-day retired-upload cleanup.
- Gettext catalog validation and release ZIP build; the final `mod-<version>.zip` and its SHA-256 checksum are uploaded as direct files (`archive: false`), so downloading the installer does not add a second ZIP wrapper.
- Stable PHP 8.3, 8.4, 8.5 and 8.6 CI.
- GLPI-aware parallel PHP lint with deprecated-syntax detection.
- TwigCS using GLPI's Twig ruleset.
- PHPStan level 8 with GLPI extensions and Psalm security/taint analysis.
- CodeQL security-extended analysis for JavaScript/TypeScript, Python and GitHub Actions.
- Gitleaks repository-history scanning and zizmor workflow auditing.

Review the results for the exact commit being evaluated; a successful run on an earlier commit does not validate later changes.

## 9. Release acceptance

Do not merge or publish solely because the ZIP builds. Before accepting a release candidate:

- [ ] Test installation and update on GLPI 12.0.x and GLPI 12.1.x staging instances.
- [ ] Complete the functional, visual, upload, permission and upgrade checks above.
- [ ] Confirm all required CI and Security Analysis jobs pass on the candidate commit.
- [ ] Inspect the final `mod-12.1.0.zip` and test that exact archive.
- [ ] Confirm the plugin version is `12.1.0` and compatibility is restricted to GLPI 12.x.
- [ ] Review all open and newly added pull-request findings.

This guide is a test checklist, not a claim that every manual test has been executed.
