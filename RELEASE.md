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

The ZIP filename and Actions artifact name must be derived from the same parsed version. Build the deliverable exactly once in a dedicated package job after every stable PHP validation job has passed; do not publish ZIPs produced by individual matrix jobs. Upload only this final validated ZIP as the Actions artifact, and have the release job download and publish the exact same artifact bytes. Validate the ZIP before uploading it. Publishing must be idempotent: create a GitHub Release when the tag has no release; when the release already exists, replace only the matching ZIP asset with `gh release upload --clobber` rather than failing on a duplicate release.
