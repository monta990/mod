# Release version and tag policy

This rule applies to UI Branding and is the shared convention for the maintained GLPI plugin repositories.

## Numeric version only

Use the plain semantic version as the Git tag and GitHub Release name:

- Correct: `12.0.4`
- Incorrect: `v12.0.4`

The plugin metadata, release tag, GitHub Release title/version, changelog heading, runtime ZIP name and workflow tag filter must all refer to the same numeric version. Do not add a leading `v` to a plugin release tag.

Examples:

- Git tag: `12.0.4`
- GitHub Release: `12.0.4`
- Runtime package: `mod-12.0.4.zip`

This policy concerns plugin release versions. It does not prohibit the `v` text in third-party action version comments or in version identifiers belonging to external tools.

## Automation

The workflow derives the release version from the root `mod.xml` file and verifies that a pushed numeric tag exactly matches it. For this GLPI 12.0.x plugin, tag triggers use the `12.0.*` pattern; do not hardcode the current patch version in workflow or packaging scripts.

Build the installation ZIP exactly once, after every stable PHP matrix job succeeds. The packager stages runtime files in an isolated temporary directory, builds to a temporary archive, validates its GLPI entry points and resources, and atomically promotes it to `mod-<version>.zip` only after every check passes.

Upload only that final ZIP as the single file in the Actions artifact named `ui-branding-installation-zip`. The artifact name is intentionally stable, while the ZIP inside it remains version-derived. The workflow passes the exact archive path and SHA-256 from the packaging step; the release job downloads the artifact, verifies the SHA-256 is unchanged, and publishes that same ZIP as the GitHub Release asset. GitHub Actions wraps uploaded files in its own artifact download archive; the installable deliverable is the single `mod-<version>.zip` file inside it.

Validate the ZIP before uploading it. Publishing must be idempotent: create a GitHub Release when the tag has no release; when the release already exists, replace only the matching ZIP asset with `gh release upload --clobber` rather than failing on a duplicate release.
