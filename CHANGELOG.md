# Changelog

All notable changes to UI Branding are documented here.

## [Unreleased]

### Security
- Load configuration behavior from the existing GLPI `ADD_JAVASCRIPT` hook instead of calling `csp_nonce()` from Twig, preserving compatibility with the declared GLPI 12.0.0 minimum while GLPI adds nonces to hook-loaded assets on CSP-enabled releases.
- Extend CSP regression checks to reject quoted and unquoted deprecated PHP option keys and add scanner fixtures, including `Html::getCheckbox()`.

### Build and release
- Build the installation ZIP exactly once after every PHP matrix job succeeds, using an isolated staging directory and a temporary archive that is promoted atomically only after validation.
- Validate required GLPI entry points and runtime resources inside the generated ZIP and exclude repository-only tooling from the installation package.
- Upload only the generated installable ZIP as the single file in the stable `ui-branding-installation-zip` Actions artifact; derive the ZIP filename from `mod.xml`.
- Pass the packager's exact archive path and SHA-256 through the workflow, then verify the downloaded bytes before publishing the same ZIP as the GitHub Release asset.
- Make Release publication idempotent by replacing the existing versioned ZIP asset with `gh release upload --clobber`.
- Increase Composer's HTTP stall timeout in the GLPI static-analysis job to tolerate slow upstream dependency archives.

## [12.0.4] - 2026-12-01

### Changed
- Align the source repository with the root-level layout used by the other maintained GLPI plugins.
- Separate regression tests into `tests/` and keep asset generation and release packaging in `scripts/`.
- Update CI, security analysis, Dependabot and release validation paths while preserving the single-folder `mod/` installation ZIP.
- Run the stable PHP 8.6 runtime in the blocking CI matrix.
- Install stable PHP 8.6 from packages.sury.org instead of the setup-php nightly alias.
- Rewrite the packaged README license link to `LICENSE.txt` and verify it against the generated installation ZIP.
- Update CodeQL init/analyze together to v4.39.5 to prevent the mixed-version configuration error.
- Update the zizmor workflow audit action to v0.9.2.
- Group future Dependabot updates for all `github/codeql-action/*` steps so their versions stay synchronized.

### Fixed
- Add SHA-256 resource fingerprints to saved-preview URLs for the background, favicon, standard logos and theme logos, preventing stale images under the one-year immutable asset cache.
- Use GLPI's native HTTP client for GitHub version checks so the request honors the proxy configured in GLPI and its trusted TLS settings.
- Increase the GitHub request timeout to ten seconds and retain explicit logging of transport failures.
- Remove the direct dependency on the PHP cURL extension for version checking.

### Tests
- Extend the configuration template regression test to require fingerprinted URLs for every saved preview.
- Add transport regression coverage for the GLPI HTTP client, GitHub API headers, timeout and response parsing.
- Anchor the negative license-link check to the complete `LICENSE` target so it does not match the valid `LICENSE.txt` link.

## [12.0.2] - 2026-11-07

### Fixed
- Restore server-rendered previews for the saved background, favicon and all standard/theme logos.
- Render newly selected images on pre-existing canvas elements without assigning upload-derived values to DOM URL attributes.
- Restore saved previews when file selections are cleared and show unsupported filenames as safe literal text.
- Refresh the GitHub latest-release cache whenever the installed plugin version changes.

### Tests
- Add regression coverage for saved previews, canvas rendering, clearing selections, safe filename handling and GitHub cache invalidation.

## [12.0.1] - 2026-11-02

### Security
- Remove upload-driven DOM URL sinks from preview handling. Upload selection is represented by a safe status container; file data is never assigned to DOM URL attributes. The favicon script reuses the trusted server-rendered link instead of copying a DOM-derived URL.

### Fixed
- Replace dynamic image preview elements with inert upload-status containers and add regression guards against dynamic URL and HTML insertion sinks.

### Changed
- Update plugin metadata, translation catalog metadata, package validation, and release automation for numeric version/tag `12.0.1` (without a `v` prefix).

## [12.0.0] - 2026-11-01

### Added
- Published the GLPI 12 runtime-branding baseline.
- Custom application title, login background, standard logos, theme-aware logos and favicon.
- Administrator configuration page with live image previews.
- Allowlisted asset and dynamic CSS Controllers.
- Content-fingerprinted URLs and conditional HTTP caching.
- GitHub latest-stable-release check on the configuration page, with a six-hour success cache and retry after five minutes when unavailable.
- Upgrade-safe migration that preserves existing settings and copies previous administrator logo/favicon uploads to current neutral filenames without deleting originals.

### Changed
- Standardized the plugin version to `12.0.0` across plugin metadata.
- Declared compatibility with GLPI 12.0.x and PHP 8.3 or newer.
- Reorganized the repository so all plugin files and bundled assets reside under `mod/`; GitHub Actions remains repository infrastructure outside that directory.
- Replaced the previous GLPI-branded sample artwork with an original indigo-and-amber folded-ribbon identity.
- Made the plugin-root `logo.png` an icon-only symbol, with no wordmark, subtitle or version.
- Added an editable SVG master and reproducible generator for `logo.png`, light/dark logo variants, the multi-resolution sample ICO and a neutral 1920×1080 login background.
- Generated raster assets are included in the installation ZIP under `resources/images/`; no external product marks are used.
- Bundled sample logo PNGs use fixed reference canvases of 53×53, 100×55 and 250×138 pixels; uploaded logos are validated using minimum dimensions, not exact-size equality.
- Upload minimums follow GLPI's published recommendations: 40×40 for collapsed navigation, 100×55 for the main navigation logo, and 220×130 for the login logo. Larger images are accepted.
- Keep the editable SVG and asset-generation documentation in the source repository; exclude them, Markdown notes and development scripts from the runtime ZIP.
- Expanded CI to stable PHP 8.3, 8.4 and 8.5, plus a non-blocking PHP 8.6 pre-release/nightly check.
- Use GLPI's native PSR-4 plugin autoloader.
- Use GLPI's native light/dark logo variables rather than overriding internal logo element selectors.
- Generate Controller URLs through GLPI's URL-prefix helper, including installations hosted in a subdirectory.
- Remove obsolete token-based CSRF markup; GLPI 12 validates unsafe Controller requests using request-origin headers.
- Load the branding stylesheet only when logo or login-background customization is enabled.

### Fixed
- Preserve existing configuration values when optional POST fields are omitted.
- Validate image MIME, structure, dimensions and size before replacing existing files.
- Accept logo uploads at or above GLPI's recommended minimum dimensions, including the supplied 53×53, 107×55 and 253×130 CY Alimentos PNGs.
- Retain older uploads that fall below the minimum, but serve the correctly-sized bundled image until a compliant logo is uploaded.
- Select dark artwork on light GLPI themes and a genuinely light, high-contrast mark on dark themes; the generated 53×53 light mark is checked against the dark sidebar background.
- Validate ICO directory entries and embedded image data before accepting a favicon.
- Stage multi-file uploads and restore the previous files if a replacement or settings write fails.
- Use explicit MIME types and ETag/last-modified validation for public assets.
- Log Controller exceptions through GLPI's error handler.
- Support installation paths using the GLPI root-document prefix and the canonical plugin URL.
