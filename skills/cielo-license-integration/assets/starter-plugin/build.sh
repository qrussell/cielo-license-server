#!/usr/bin/env bash
# Builds dist/acme-widgets.zip, with acme-widgets/ as its only top folder.
# Refuses to build a release that would break licensing or updates.
set -euo pipefail
cd "$(dirname "$0")"
SLUG=acme-widgets
VERSION=$(sed -n 's/^ \* Version: *//p' "$SLUG.php" | tr -d '\r')
fail() { echo "Not built: $1" >&2; exit 1; }

[ -f cielo-license/cielo-license.php ] || fail "cielo-license/ is missing. Download the SDK from Licenses > Integrate."
grep -q '"public_keys"' cielo-license.json || fail "cielo-license.json has no store address and key yet. Download it from Licenses > Integrate."
! grep -q 'REPLACE THIS' readme.txt || fail "readme.txt still needs the External services text from Licenses > Integrate."
grep -q "_VERSION', '$VERSION' );" "$SLUG.php" || fail "the version constant is not $VERSION."
grep -q "^Stable tag: $VERSION" readme.txt || fail "Stable tag in readme.txt is not $VERSION."
[ -z "${TAG:-}" ] || [ "${TAG#v}" = "$VERSION" ] || fail "tag $TAG, but the plugin says $VERSION."

rm -rf dist && mkdir -p "dist/$SLUG"
tar --exclude=./dist --exclude='./.*' --exclude=./build.sh --exclude=./tests --exclude=./cielo-license-probes.php -cf - . | tar -xf - -C "dist/$SLUG"
(cd dist && zip -qrX "$SLUG.zip" "$SLUG")
echo "dist/$SLUG.zip, version $VERSION"
