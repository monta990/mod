#!/usr/bin/env bash
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
ROOT="$(cd "$SCRIPT_DIR/.." && pwd)"
DEST="$ROOT/../dist"
if [[ $# -ge 1 ]]; then
    DEST="$1"
fi
mkdir -p "$DEST"
DEST="$(cd "$DEST" && pwd)"
WORK="$DEST/package"
PACKAGE_ROOT="$WORK/mod"

PLUGIN_VERSION="$(python3 - "$ROOT/mod.xml" <<'PY'
import re
import sys
import xml.etree.ElementTree as ET

version = (ET.parse(sys.argv[1]).getroot().findtext("./version") or "").strip()
if not re.fullmatch(r"[0-9]+\.[0-9]+\.[0-9]+", version):
    raise SystemExit(f"Invalid numeric plugin version in mod.xml: {version!r}")
print(version)
PY
)"

if ! command -v msgfmt >/dev/null 2>&1; then
    echo "gettext (msgfmt) is required to build translated plugin catalogs." >&2
    exit 1
fi
if ! command -v zip >/dev/null 2>&1 || ! command -v unzip >/dev/null 2>&1; then
    echo "zip and unzip are required to build and validate the release archive." >&2
    exit 1
fi

rm -rf "$WORK"
mkdir -p "$PACKAGE_ROOT"

# Ship runtime files only. Development tooling remains in the source repository.
cp -a "$ROOT/LICENSE" "$PACKAGE_ROOT/LICENSE.txt"
cp -a "$ROOT/mod.xml" "$ROOT/setup.php" "$ROOT/hook.php" "$PACKAGE_ROOT/"
cp -a "$ROOT/src" "$ROOT/public" "$ROOT/templates" "$ROOT/resources" "$ROOT/locales" "$PACKAGE_ROOT/"

# Compile every translation catalog inside the staged package.
for po in "$PACKAGE_ROOT"/locales/*.po; do
    target="$(dirname "$po")/$(basename "$po" .po).mo"
    msgfmt --check --check-format -o "$target" "$po"
done

# Generate raster artwork from the tracked SVG master, then remove build-only sources.
python3 "$SCRIPT_DIR/generate-assets.py" "$PACKAGE_ROOT"
find "$PACKAGE_ROOT" -type f \( -iname '*.svg' -o -iname '*.md' -o -iname '*.py' -o -iname '*.sh' \) -delete

# Keep only administrator-facing documentation in the installation package.
cp -a "$ROOT/README.md" "$ROOT/TESTING.md" "$PACKAGE_ROOT/"
sed -i 's#\[License\](LICENSE)#[License](LICENSE.txt)#g' "$PACKAGE_ROOT/README.md"
if ! grep -Fq '[License](LICENSE.txt)' "$PACKAGE_ROOT/README.md"; then
    echo "Packaged README must link to the included LICENSE.txt file." >&2
    exit 1
fi

ARCHIVE="$DEST/mod-$PLUGIN_VERSION.zip"
rm -f "$ARCHIVE"
(
    cd "$WORK"
    zip -qr "$ARCHIVE" mod
)

# Validate archive integrity and installation layout before exposing the artifact.
unzip -tqq "$ARCHIVE"
if unzip -Z1 "$ARCHIVE" | grep -qv '^mod/'; then
    echo "Unexpected archive entry outside mod/." >&2
    exit 1
fi
if [[ "$(unzip -Z1 "$ARCHIVE" | grep -c '^mod/')" -eq 0 ]]; then
    echo "The release archive is empty." >&2
    exit 1
fi
if [[ "$(unzip -Z1 "$ARCHIVE" | grep -cx 'mod/LICENSE.txt')" -ne 1 ]]; then
    echo "The release archive must contain exactly one mod/LICENSE.txt." >&2
    exit 1
fi
if unzip -Z1 "$ARCHIVE" | grep -Eq '^mod/(scripts|tests|\.github|\.git|vendor)/'; then
    echo "Development tooling must not be included in the plugin ZIP." >&2
    exit 1
fi
if unzip -Z1 "$ARCHIVE" | grep -Eiq '\.(svg|py|sh)$'; then
    echo "Source artwork and build scripts must not be included in the plugin ZIP." >&2
    exit 1
fi
if unzip -Z1 "$ARCHIVE" | grep -Ei '\.md$' | grep -Evq '^mod/(README|TESTING)\.md$'; then
    echo "Unexpected development Markdown found in the release archive." >&2
    exit 1
fi
unzip -Z1 "$ARCHIVE" | grep -qx 'mod/README.md'
unzip -Z1 "$ARCHIVE" | grep -qx 'mod/TESTING.md'
if unzip -Z1 "$ARCHIVE" | grep -Eiq 'logo-(GLPI|G-100)'; then
    echo "Third-party GLPI branding files found in the release archive." >&2
    exit 1
fi

unzip -p "$ARCHIVE" mod/README.md > "$DEST/packaged-readme.md"
grep -Fq '[License](LICENSE.txt)' "$DEST/packaged-readme.md"
if grep -Eq '\[License\]\(LICENSE\)([[:space:]]|$)' "$DEST/packaged-readme.md"; then
    echo "Packaged README contains an invalid LICENSE link." >&2
    exit 1
fi
rm -f "$DEST/packaged-readme.md"
rm -rf "$WORK"

echo "Created $ARCHIVE"
