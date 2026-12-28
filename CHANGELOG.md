# Changelog — UI Branding

All notable changes to UI Branding are documented in this file.
The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/).
Versioning follows [Semantic Versioning](https://semver.org/).

---

## [Unreleased]

### Added

- **Opportunistic retired-image cleanup** — check during normal GLPI requests, at most once every 24 hours, and delete unselected plugin-managed uploads only after 372 days from retirement (one-year immutable-cache lifetime plus a seven-day grace period). No CronTask or scheduler configuration is required. Active selectors, legacy files during their grace period, symlinks, staging folders and unrelated files are preserved; filemtime does not determine expiry.

### Changed

- **Request-local manifest cache** — reuse one validated SQL resource-manifest snapshot across asset lookups in a PHP request, and invalidate it after writes; upload transactions continue to read SQL directly under the exclusive lock.

## [12.1.0] — 2026-12-28

### Breaking changes

- **Preference reset** — upgrading to 12.1.0 resets the Page Title and all branding feature toggles to their defaults. Administrators must configure those settings again after updating.
- **Retire settings.ini** — values from the former INI file are deliberately not imported. After the SQL defaults and one-time reset marker are committed, deletion of `GLPI_PLUGIN_DOC_DIR/mod/settings.ini` is attempted on a best-effort basis. A deletion failure is logged but does not block activation; the leftover file is never read. The plugin no longer creates or writes settings.ini.
- **Remove modifiers.ini** — built-in defaults now live in the SQL storage component; no INI defaults file is shipped or read. Legacy JSON selector manifests are also retired and never imported or used for recovery.

### Added

- **SQL-backed configuration** — store active preferences in GLPI's native `glpi_configs` table under the isolated `mod` context.
- **SQL resource catalog** — add `glpi_plugin_mod_resources` for active filenames, SHA-256 hashes, file sizes and modification times.
- **One-time reset marker** — record the 12.1.0 preference reset separately from the plugin schema version so plugin reactivation and later updates never erase new settings.
- **Database regression coverage** — exercise the breaking reset, selector clearing, reactivation idempotency, transactional preference writes and SQL metadata validation against MariaDB in CI.
- **README identity** — add the generated `logo.png`, badges and a refreshed project/installation guide.

### Changed

- **Fresh selector state** — do not import or recover legacy JSON selectors. The SQL resource catalog starts empty; existing uploaded bytes remain on disk but must be uploaded again to become selected.
- **GLPI compatibility** — support GLPI 12.x only, while keeping PHP 8.3 or newer.

### Removed

- Runtime dependency on `settings.ini` and `modifiers.ini`.
- The former settings-INI import marker and import routine.

## [12.0.7] — 2026-12-27

### Fixed

- **Page title escaping** — quotes and backslashes are no longer multiplied each time the settings are saved. Titles already affected must be typed again once.
- **Resource cache invalidation** — publish uploads under SHA-256-derived immutable filenames and atomically switch the manifest pointer, keeping file bytes and ETags paired even for in-flight responses.
- **Concurrent fingerprint migration** — serialize legacy hashing and upload commits with a shared lock, reread the manifest after acquiring it, and recover interrupted Windows-safe manifest replacements.
- **Upload size limits** — cap the JPEG background at 5 MiB, each PNG logo at 1 MiB and the ICO favicon at 512 KiB; retain the existing image format and dimension checks.
- **Read-only asset availability** — continue serving verified uploaded or bundled images when the persistent data directory cannot create a lock file; defer all migration and publication writes until an exclusive lock is available.
- **Interrupted legacy migration** — stage content-addressed copies in a same-directory temporary file, verify the SHA-256 and permissions, then atomically rename; discard failed temporary copies and recover stale partial destinations.
- **Concurrent settings saves** — reload persisted settings inside the exclusive transaction lock before merging partial updates, avoiding stale in-process configuration values.

### Changed

- **Request snapshots** — cache the selected immutable file and its matching fingerprint together for the duration of each request.
- **Controller cleanup** — remove duplicated return branches in the asset and stylesheet controllers.

## [12.0.6] — 2026-12-15

### Changed

- **Remove unused configuration mutators** — delete the unreferenced public setters and their single-use configuration-write helpers from BrandManager. The configuration controller already uses the validated, staged saveConfiguration() path as the single write path.
- **Keep supported GLPI APIs** — retain core methods such as Plugin::getPhpDir(), Html::getPrefixedUrl(), Session::haveRight(), Session::addMessageAfterRedirect() and Toolbox helpers because they remain present and actively used by GLPI 12/13; no deprecated replacement is needed.
- **CI runtime and tag filters** — run JavaScript checks with the latest stable Node.js on every CI execution, and keep both CI and security workflow tag triggers independent of the plugin version.

---

## [12.0.5] — 2026-12-08

### Security and compatibility

- **GLPI Content Security Policy** — remove the inline configuration-page script and register the required behavior through GLPI's JavaScript hook. This lets GLPI apply its CSP nonce to the external asset while retaining compatibility with the declared GLPI 12.0.0 minimum version.
- **CSP regression coverage** — detect nonce-less script elements, inline event handlers, `javascript:` URLs and deprecated GLPI APIs that generate inline handlers. Include regression fixtures for quoted and unquoted PHP option keys.

### Changed

- **Installation package generation** — build the runtime package from an isolated staging directory, compile translation catalogs and generate the required raster resources before creating the archive.
- **Package validation** — verify the generated archive's GLPI entry points, runtime resources and directory structure, and exclude tests, development scripts and other repository-only files.
- **Release consistency** — use the same validated installation ZIP for CI delivery and GitHub Releases, verifying the archive after download instead of rebuilding it during publication.
- **Release recovery** — allow an existing GitHub Release to receive an updated matching ZIP asset when publication is retried.

### Validation

- Extend automated checks for CSP compliance, release metadata and installation-package contents.
- Run the blocking PHP compatibility matrix on PHP 8.3, 8.4, 8.5 and 8.6.

---

## [12.0.4] — 2026-12-01

### Changed

- **Repository structure** — align the source repository with the root-level layout used by the maintained GLPI plugins. Keep regression tests in `tests/` and asset generation and release packaging in `scripts/`, while preserving the single-folder `mod/` installation ZIP.
- **PHP compatibility** — add stable PHP 8.6 to the blocking CI matrix and install it from packages.sury.org.
- **Release packaging** — correct the packaged README license link to `LICENSE.txt` and validate it against the generated installation ZIP.
- **Security tooling** — synchronize CodeQL init/analyze action versions, update the zizmor workflow audit action and group CodeQL action updates in Dependabot.

### Fixed

- **Preview cache invalidation** — add SHA-256 resource fingerprints to saved-preview URLs for the background, favicon, standard logos and theme logos, preventing stale images under the immutable asset cache.
- **GitHub version checks** — use GLPI's native HTTP client so requests honor the configured proxy and trusted TLS settings. Increase the request timeout, retain explicit transport diagnostics and remove the direct PHP cURL extension dependency.

### Validation

- Add regression checks for fingerprinted preview URLs and the GLPI HTTP client's headers, timeout and response handling.
- Correct the negative license-link assertion so it distinguishes `LICENSE` from the valid `LICENSE.txt` target.

---

## [12.0.2] — 2026-11-07

### Fixed

- **Saved previews** — restore server-rendered previews for the background, favicon and standard and theme logos.
- **Image selection** — render selected images on existing canvas elements without assigning upload-derived values to DOM URL attributes.
- **Preview restoration** — restore saved previews when file selections are cleared and display unsupported filenames as literal text.
- **Version cache** — refresh the GitHub latest-release cache whenever the installed plugin version changes.

### Validation

- Add regression coverage for saved previews, canvas rendering, clearing selections, safe filename handling and version-cache invalidation.

---

## [12.0.1] — 2026-11-02

### Security

- **Upload previews** — remove upload-driven DOM URL sinks. File data is not assigned to DOM URL attributes, and the favicon script reuses the trusted server-rendered link instead of copying a DOM-derived URL.

### Fixed

- **Image previews** — replace dynamic image preview elements with inert upload-status containers and add regression checks against dynamic URL and HTML insertion sinks.

### Changed

- Update plugin metadata, translation catalog metadata, package validation and release automation for numeric version and tag `12.0.1`.

---

## [12.0.0] — 2026-11-01

Initial release of UI Branding for GLPI 12.

### Added

- **Application branding** — customize the GLPI application title, login background, standard logos, theme-aware logos and favicon.
- **Administration** — configure branding through a native GLPI administration page with image previews.
- **Asset delivery** — provide allowlisted asset and dynamic CSS controllers, content-fingerprinted URLs and conditional HTTP caching.
- **Version information** — check the latest stable GitHub release from the configuration page, with a six-hour success cache and a five-minute retry after unavailable responses.
- **Upgrade preservation** — migrate existing settings and copy previous administrator logo and favicon uploads to current neutral filenames without deleting the originals.
- **Artwork generation** — include an editable SVG master and a reproducible generator for the plugin logo, light and dark logo variants, multi-resolution sample ICO and neutral 1920×1080 login background.

### Changed

- Standardize the plugin version to `12.0.0` and declare compatibility with GLPI 12.0.x and PHP 8.3 or newer.
- Use GLPI's native PSR-4 plugin autoloader, native light/dark logo variables and URL-prefix helper, including installations hosted in a subdirectory.
- Keep generated raster artwork in `resources/images/` and exclude editable artwork, documentation notes and build scripts from the runtime ZIP.
- Use fixed reference canvases for bundled sample logos (53×53, 100×55 and 250×138 pixels); validate uploaded logos against minimum dimensions rather than exact-size equality.
- Follow GLPI's recommended minimum logo dimensions: 40×40 for collapsed navigation, 100×55 for the main navigation logo and 220×130 for the login logo. Accept larger images.
- Load the branding stylesheet only when logo or login-background customization is enabled.
- Remove obsolete token-based CSRF markup; GLPI 12 validates unsafe controller requests using request-origin headers.

### Fixed

- Preserve existing configuration values when optional POST fields are omitted.
- Validate image MIME type, structure, dimensions and size before replacing existing files.
- Retain older uploads that do not meet the minimum dimensions and serve the correctly sized bundled image until a compliant logo is uploaded.
- Select dark artwork on light GLPI themes and a high-contrast light mark on dark themes.
- Validate ICO directory entries and embedded image data before accepting a favicon.
- Stage multi-file uploads and restore previous files if a replacement or settings write fails.
- Use explicit MIME types and ETag/Last-Modified validation for public assets.
- Log controller exceptions through GLPI's error handler.
