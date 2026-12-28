#!/usr/bin/env bash
set -euo pipefail

export LC_ALL=C
export TZ=UTC

SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
ROOT="$(cd "$SCRIPT_DIR/.." && pwd)"
OUTPUT_DIR="$ROOT/../dist"
if [[ $# -ge 1 ]]; then
    OUTPUT_DIR="$1"
fi
mkdir -p "$OUTPUT_DIR"
OUTPUT_DIR="$(cd "$OUTPUT_DIR" && pwd)"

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

# Use an isolated staging directory so no build-only files can leak into the
# installation package and failed builds cannot leave a partial deliverable.
WORK="$(mktemp -d "$OUTPUT_DIR/.mod-package.XXXXXX")"
ARCHIVE="$OUTPUT_DIR/mod-$PLUGIN_VERSION.zip"
TEMP_ARCHIVE="$OUTPUT_DIR/.mod-$PLUGIN_VERSION.$$.zip"
trap 'rm -rf "$WORK"; rm -f "$TEMP_ARCHIVE"' EXIT
PACKAGE_ROOT="$WORK/mod"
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

# Normalize permissions and timestamps so candidate and tag builds produce
# identical ZIP bytes from identical staged content.
find "$PACKAGE_ROOT" -type d -exec chmod 755 {} +
find "$PACKAGE_ROOT" -type f -exec chmod 644 {} +
find "$PACKAGE_ROOT" -exec touch -h -t 198001010000 {} +

# Build entries in a stable bytewise order and omit host-specific extra fields.
# The fixed UTC timestamp and normalized modes make the ZIP reproducible.
rm -f "$TEMP_ARCHIVE"
(
    cd "$WORK"
    mapfile -d '' package_entries < <(find mod -print0 | LC_ALL=C sort -z)
    TZ=UTC zip -X -q -9 "$TEMP_ARCHIVE" "${package_entries[@]}"
)

unzip -tqq "$TEMP_ARCHIVE"
if unzip -Z1 "$TEMP_ARCHIVE" | grep -qv '^mod/'; then
    echo "Unexpected archive entry outside mod/." >&2
    exit 1
fi
if [[ "$(unzip -Z1 "$TEMP_ARCHIVE" | grep -c '^mod/')" -eq 0 ]]; then
    echo "The release archive is empty." >&2
    exit 1
fi
if [[ "$(unzip -Z1 "$TEMP_ARCHIVE" | grep -cx 'mod/LICENSE.txt')" -ne 1 ]]; then
    echo "The release archive must contain exactly one mod/LICENSE.txt." >&2
    exit 1
fi
if unzip -Z1 "$TEMP_ARCHIVE" | grep -Eq '(^|/)(settings|modifiers)\.ini$'; then
    echo "Retired INI configuration files must not be included in the installation ZIP." >&2
    exit 1
fi
if unzip -Z1 "$TEMP_ARCHIVE" | grep -Eq '^mod/(scripts|tests|\.github|\.git|vendor)/'; then
    echo "Development tooling must not be included in the plugin ZIP." >&2
    exit 1
fi
if unzip -Z1 "$TEMP_ARCHIVE" | grep -Eiq '\.(svg|py|sh)$'; then
    echo "Source artwork and build scripts must not be included in the plugin ZIP." >&2
    exit 1
fi
if unzip -Z1 "$TEMP_ARCHIVE" | grep -Ei '\.md$' | grep -Evq '^mod/(README|TESTING)\.md$'; then
    echo "Unexpected development Markdown found in the release archive." >&2
    exit 1
fi

# Validate the actual ZIP's required GLPI plugin entry points and resources.
for required in \
    mod/mod.xml \
    mod/setup.php \
    mod/hook.php \
    mod/src/BrandingHooks.php \
    mod/public/uibranding.js \
    mod/templates/uibranding.html.twig \
    mod/resources/images/sample-logo-login.png \
    mod/locales/es_MX.mo \
    mod/README.md \
    mod/TESTING.md \
    mod/logo.png; do
    if ! unzip -Z1 "$TEMP_ARCHIVE" | grep -Fqx "$required"; then
        echo "Generated ZIP is missing required file: $required" >&2
        exit 1
    fi
done

if unzip -Z1 "$TEMP_ARCHIVE" | grep -Eiq 'logo-(GLPI|G-100)'; then
    echo "Third-party GLPI branding files found in the release archive." >&2
    exit 1
fi

unzip -p "$TEMP_ARCHIVE" mod/README.md > "$WORK/packaged-readme.md"
grep -Fq '[License](LICENSE.txt)' "$WORK/packaged-readme.md"
if grep -Eq '\[License\]\(LICENSE\)([[:space:]]|$)' "$WORK/packaged-readme.md"; then
    echo "Packaged README contains an invalid LICENSE link." >&2
    exit 1
fi

mv -f "$TEMP_ARCHIVE" "$ARCHIVE"
echo "Created and validated $ARCHIVE"
