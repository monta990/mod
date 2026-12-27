# HANDOFF — UI Branding 12.0.5

## Current state

- Candidate version: `12.0.5`.
- Base version: `12.0.4`.
- Target platform: GLPI 12.0.x and PHP 8.3 or newer.
- Branch: `fix/csp-idempotent-release-12.0.5`.
- Status: release-candidate PR for GLPI CSP compatibility, final installation-package generation and the `12.0.5` version bump. Keep the PR open until the complete CI/security matrix and the exact `mod-12.0.5.zip` artifact are validated.

## Changes in this candidate

- Publish administrator uploads under SHA-256-derived immutable filenames and store the selected filename, content hash, size and modification time in one atomic manifest entry. Old upload files are retained so in-flight responses remain readable after a replacement.
- Serialize asset-manifest reads, lazy legacy migration and upload/configuration commits with one file lock. Lazy readers reread the manifest after obtaining the exclusive migration lock; an interrupted Windows-safe manifest replacement is recovered from its backup.
- Cache the selected file and matching fingerprint as one request-scoped snapshot. Bundled defaults remain keyed by plugin version, so normal page requests do not reread image bytes.
- Restore server-rendered previews for the saved background, favicon and all standard/theme logos.
- Render newly selected images on existing canvas elements using `createImageBitmap`; upload data is never assigned to `src` or `href`.
- Fall back to the selected filename rendered with `textContent` when the browser cannot decode a format.
- Restore saved images when file selections are cleared and ignore stale asynchronous image decodes.
- Invalidate the GitHub latest-release cache when the installed plugin version changes; retain the six-hour success and five-minute failure TTLs.
- Add JavaScript and PHP regression tests for preview restoration, canvas rendering, safe filename fallback, selection clearing and cache invalidation.

## 12.0.5 release changes

- Remove the inline configuration script from Twig and register the configuration behavior through GLPI's external JavaScript hook for CSP compatibility without raising the GLPI 12.0.0 minimum.
- Expand CSP regression checks to detect nonce-less script tags, inline handlers, `javascript:` URLs and deprecated GLPI APIs, including quoted PHP option keys.
- Build the installable ZIP after the PHP 8.3–8.6 matrix with normalized file permissions, fixed UTC timestamps, sorted archive entries and ZIP extra fields removed. The package job builds it twice and requires a byte-for-byte match, then uploads `mod-<version>.zip` directly with `archive: false` plus a separate SHA-256 file. The Actions download is the final installer itself, not a ZIP wrapper.
- Build and validate the final ZIP independently on candidate and tag runs. Before release, require the tag-run ZIP SHA-256 to match the staging-tested candidate ZIP digest recorded in the approved release handoff. Reproducible packaging keeps both builds byte-identical. The release job downloads the direct raw-file artifact with `skip-decompress: true` so the installer remains `dist/mod-<version>.zip`, verifies the SHA-256, uploads a local ZIP copy under a unique name containing both `GITHUB_RUN_ID` and `GITHUB_RUN_ATTEMPT`, verifies the downloaded release asset bytes, obtains numeric asset IDs from the REST API, and renames the old stable asset to a run-specific backup before promoting the verified asset. If promotion fails, it restores the old stable name; the backup is deleted only after successful promotion.
- Update plugin metadata, version-checker fixtures, all six PO catalog headers and release documentation for version `12.0.5`.


## Architecture and compatibility

- GitHub release lookup uses GLPI's native `Glpi\\Toolbox\\HttpClient`, honoring GLPI proxy/TLS settings with a 10-second request timeout.
- Settings remain in `GLPI_PLUGIN_DOC_DIR/mod/settings.ini`; uploaded assets are kept under `uploads/` using SHA-256-derived immutable filenames. The `resource-fingerprints.json` manifest atomically selects the active file and stores its hash, size and modification time. The adjacent lock serializes readers, lazy migrations and upload transactions; a transient backup recovers interrupted Windows-safe replacement, while a separate last-known-good checkpoint supports recovery after an invalid or missing selector. Older fixed-name uploads are copied to immutable names the first time they are requested.
- Public branding assets continue to be served by the existing allowlisted GLPI Controllers.
- GitHub release lookup continues to use the public `releases/latest` endpoint.
- Server-side MIME, file-structure, dimension and size validation remains authoritative. Upload caps are 5 MiB for the background JPEG, 1 MiB per PNG logo and 512 KiB for the ICO favicon.
- The version cache remains a file under the plugin data directory and stores the version that was checked.

## Validation status

- Source comparison confirmed that 12.0.1 replaced saved image elements with empty status containers; this candidate restores them.
- The GitHub version checker and controller were unchanged since 12.0.0; cache invalidation now covers a plugin upgrade.
- The previous published stable release is `12.0.4`; the `12.0.5` candidate must be reported as newer until its release is published.
- Automated validation must complete on this candidate: PHP 8.3/8.4/8.5 through setup-php and stable PHP 8.6 from packages.sury.org on Ubuntu 24.04, plus Node tests, cache tests, upgrade preservation, gettext, package build and security workflows.

## Manual validation required

- Test on a real GLPI 12.0.x staging instance with saved assets and every upload type.
- Test plugin configuration under both `/plugins/` and `/marketplace/`, including when GLPI is installed below a subdirectory such as `/glpi`.
- Confirm previews of saved background, favicon and standard/theme logos render from fingerprinted controller URLs; after replacing each resource, verify its `?v=` value changes and the browser requests the new image.
- Select/clear valid JPEG and PNG files; verify canvas preview and restoration.
- Test ICO decoding in the target browser; if unsupported, confirm the safe filename fallback.
- Confirm version check reports the latest stable release after an upgrade and does not reuse a cache from the previous plugin version.
- Test the exact candidate ZIP on staging, record its SHA-256 in repository variable `UI_BRANDING_STAGING_TESTED_SHA256`, and publish only when the deterministic tag-run ZIP has the same SHA-256.

## Repository layout standardization

- The plugin runtime now lives directly at the repository root, matching the layout used by the maintained MailBlast, Credentials and GDMS Integration repositories.
- Regression and release-validation runners live under `tests/`; asset generation and package tooling live under `scripts/`.
- GitHub workflows and static-analysis configuration remain under `.github/` and now reference the root-level source tree.
- The release ZIP continues to contain exactly one top-level `mod/` directory. This preserves GLPI's installation path and the persistent-data directory `GLPI_PLUGIN_DOC_DIR/mod/`.
- The plugin identifier, namespace, setup hooks, compatibility range and database/persistent-data behavior remain unchanged; the runtime plugin version is `12.0.5`.

## Next steps

1. Review the draft PR and resolve any review findings.
2. Confirm all required CI and Security Analysis jobs pass on its exact head commit.
3. Install and test the exact build artifact on GLPI 12.0.x staging.
4. Merge only after review and functional verification.
5. Record the staging-tested candidate ZIP SHA-256 in the repository variable `UI_BRANDING_STAGING_TESTED_SHA256`, create numeric tag `12.0.5`, and require the tag-run ZIP to match that digest before publication.