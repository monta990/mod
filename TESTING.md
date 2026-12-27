# UI Branding — Testing Guide

This document describes the checks for UI Branding 12.0.7 on GLPI 12.0.x. Run installation, upgrade and visual checks on a disposable or staging instance before deploying to production.

## 1. Test environment

Required target platform:

- GLPI 12.0.x.
- PHP 8.3 or newer.
- A web server/PHP configuration supported by the tested GLPI installation.
- An administrator account with GLPI's configuration update permission.

The required stable CI matrix is PHP 8.3, 8.4, 8.5 and 8.6. PHP 8.6 is part of the stable, blocking CI matrix. The PHP 8.6 job installs stable packages from packages.sury.org on Ubuntu 24.04; it does not use the pinned setup-php action's `8.6` selector, which currently resolves to a nightly build.

Before testing an update, back up the database and `GLPI_PLUGIN_DOC_DIR/mod/`. Record the active page title, enabled branding options, and the names of existing files under `uploads/`.

## 2. Installation and access

- [ ] Extract the ZIP and confirm it contains exactly one top-level directory: `mod/`.
- [ ] Install and enable UI Branding through **Setup → Plugins**.
- [ ] Confirm GLPI reports the plugin as compatible on GLPI 12.0.x.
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
- [ ] Confirm a lazy legacy-fingerprint request waits for an upload transaction, rereads the manifest after obtaining the lock, and cannot overwrite a newer upload entry.
- [ ] When the plugin data directory is readable but not writable and no lock file exists, confirm existing branding assets remain available and no migration or manifest write is attempted.
- [ ] Interrupt a legacy copy or leave a partial content-addressed destination; confirm the next migration verifies SHA-256, removes orphaned `.resource-migration-*` files under LOCK_EX and leaves no temporary files.
- [ ] Configure `uploads/` as a symlink; confirm lazy migration accepts a canonical temporary path in the same target directory.
- [ ] Temporarily make a manifest-selected immutable image unavailable while the retained legacy predecessor remains readable; confirm lookups do not rewrite the selector. Restore it and verify it becomes active again.
- [ ] Remove or corrupt the active manifest and transient backup; confirm the last-known-good selector is recovered.
- [ ] Cache settings, externally update `settings.ini`, then save only one option; confirm the omitted settings retain the latest values from disk.
- [ ] Confirm selecting a supported image displays a canvas preview, clearing the selection restores the saved image, and unsupported formats use literal filename text. Confirm no upload-derived value is assigned to a DOM URL attribute.

## 4. Upload validation and failure handling

Perform these checks with disposable test files:

- [ ] Reject a non-PNG file in a logo field.
- [ ] Reject a PNG below the corresponding minimum dimensions.
- [ ] Reject a non-JPEG file in the background field.
- [ ] Reject a background below 1920×1080.
- [ ] Reject a malformed ICO or one without a valid embedded image.
- [ ] Accept an optimized 4K JPEG background at or below 5 MiB.
- [ ] Reject a background JPEG larger than 5 MiB, a logo PNG larger than 1 MiB and a favicon larger than 512 KiB.
- [ ] Submit multiple uploads where one is invalid and confirm no previously installed resource is partially replaced.
- [ ] Cause a save failure in a controlled test environment, where practical, and confirm that previous files/settings remain recoverable.
- [ ] Confirm errors are logged and the configuration page remains usable.

A file below a minimum may also be placed in the persistent upload directory to verify legacy fallback behavior: it must remain on disk, while the bundled default is served.

## 5. Upgrade and data preservation

Use a test copy of a previous installation that contains `settings.ini`, old administrator uploads and unrelated files.

- [ ] Update the plugin without uninstalling it.
- [ ] Confirm `settings.ini` is byte-for-byte unchanged by the install/update hook.
- [ ] Confirm previous upload files are copied to their current neutral filenames.
- [ ] Confirm the original filenames remain in place.
- [ ] Confirm already-existing current-name uploads are not overwritten.
- [ ] Confirm unrelated files and old grey-logo files remain untouched.
- [ ] Run the install/update hook a second time and confirm the migration is idempotent.
- [ ] Confirm the migration marker is created only after successful copying.
- [ ] Confirm branding settings and served images remain correct after the update.

The automated regression test covers the preservation and repeated-update cases in a temporary directory.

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
php tests/test-github-version-checker.php
php tests/test-branding-route.php

for po in locales/*.po; do
    msgfmt --check --check-format -o "${po%.po}.mo" "$po"
done

php tests/validate-release.php

bash scripts/package.sh dist
bash scripts/package.sh dist-repeat
sha256sum dist/mod-12.0.7.zip dist-repeat/mod-12.0.7.zip
cmp --silent dist/mod-12.0.7.zip dist-repeat/mod-12.0.7.zip
unzip -l dist/mod-12.0.7.zip
```

The package check must confirm:

- [ ] Exactly one top-level `mod/` directory.
- [ ] `mod/README.md` and `mod/TESTING.md` are present.
- [ ] Generated runtime assets and compiled translation catalogs are present.
- [ ] Development scripts, source SVG, and development-only Markdown are absent.
- [ ] No obsolete GLPI-branded sample artwork is present.
- [ ] No private `vendor/`, Composer or npm runtime dependencies are included.

## 8. CI and security analysis

The GitHub Actions workflows provide additional automated checks:

- PHP syntax checks and release metadata/layout validation.
- Upgrade-preservation regression test.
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

- [ ] Test installation and update on a GLPI 12.0.x staging instance.
- [ ] Complete the functional, visual, upload, permission and upgrade checks above.
- [ ] Confirm all required CI and Security Analysis jobs pass on the candidate commit.
- [ ] Inspect the final `mod-12.0.7.zip` and test that exact archive.
- [ ] Confirm the plugin version remains `12.0.7` and compatibility remains GLPI 12.0.x.
- [ ] Review all open and newly added pull-request findings.

This guide is a test checklist, not a claim that every manual test has been executed.
