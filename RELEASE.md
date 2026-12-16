# Release version and tag policy

This rule applies to UI Branding and is the shared convention for the maintained GLPI plugin repositories.

## Numeric version only

Use the plain semantic version as the Git tag and GitHub Release name:

- Correct: `12.0.5`
- Incorrect: `v12.0.5`

The plugin metadata, release tag, GitHub Release title/version, changelog heading and runtime ZIP name must all refer to the same numeric version. The workflow tag filter must remain version-agnostic and must not hardcode a plugin version. Do not add a leading `v` to a plugin release tag.

Examples:

- Git tag: `12.0.5`
- GitHub Release: `12.0.5`
- Runtime package: `mod-12.0.5.zip`

This policy concerns plugin release versions. It does not prohibit the `v` text in third-party action version comments or in version identifiers belonging to external tools.

## Automation

The workflow derives the release version from the root `mod.xml` file and verifies that a pushed numeric tag exactly matches it. Tag triggers must be version-agnostic (`*`): do not tie workflow execution to a specific plugin major, minor or patch version. The release workflow reads the plugin version from `mod.xml` and dynamically verifies that a release tag matches that metadata; do not hardcode a plugin version in workflow or packaging scripts.

Build the installation ZIP after every stable PHP matrix job succeeds. The packager stages runtime files in an isolated temporary directory, normalizes file and directory permissions, fixes every ZIP entry timestamp to 1980-01-01 00:00 UTC, sorts archive paths in bytewise order and removes host-specific ZIP extra fields. It builds to a temporary archive, validates its GLPI entry points and resources, and atomically promotes it to `mod-<version>.zip` only after every check passes. CI builds the package a second time and requires a byte-for-byte match before uploading the candidate artifact.

Upload the final `mod-<version>.zip` as a direct, unarchived Actions artifact (`archive: false`), so the artifact download is the installable ZIP itself with no additional transport ZIP. Upload the SHA-256 checksum as a separate direct file artifact and publish both download links in the workflow summary. Retain both files for 90 days. The workflow passes the exact archive name and SHA-256 from the package job; on a release-tag run, `actions/download-artifact@v8` retrieves the raw ZIP by its filename with `skip-decompress: true`, preserving `dist/mod-<version>.zip` for the release job's archive and checksum verification before publication. Require the tag-run digest to match the staging-tested candidate ZIP digest recorded in repository variable `UI_BRANDING_STAGING_TESTED_SHA256`; the workflow fails closed when the variable is missing or differs.

Validate the ZIP before uploading it. When updating an existing release, first upload a unique temporary asset and download it again to verify its SHA-256. After verification, obtain numeric asset IDs from the Releases REST API, rename the existing stable asset to a run-specific backup name, then promote the verified temporary asset to the stable filename through the Releases API. Upload the temporary asset from a local file whose basename already equals the target temporary name; `gh release upload` does not support an `--asset-name` option. Include both `GITHUB_RUN_ID` and `GITHUB_RUN_ATTEMPT` in temporary and backup names so reruns cannot collide. If promotion fails, restore the previous asset name; delete the backup only after promotion succeeds. This avoids a second upload after removing the stable name and preserves the previous installer when upload or integrity verification fails.
