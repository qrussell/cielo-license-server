#!/usr/bin/env bash
# Builds the server plugin's release zip, dist/cielo-license-server.zip, with the
# SDK for client plugins inside (cielo-license-server/sdk/), so Licenses > Integrate
# can hand it out and the plugin can update itself. Also writes
# dist/release-notes.md (this version's CHANGELOG section). Run from anywhere:
#   bin/build-zip.sh
# With RELEASE_TAG=vX.Y.Z (set by GitLab CI and the GitHub release workflow) it
# fails unless the plugin header, CLS_VERSION and the tag all say X.Y.Z.
set -euo pipefail
REPO="$(cd "$(dirname "$0")/.." && pwd)"
MAIN="$REPO/cielo-license-server/cielo_license_server.php"
VERSION="$(sed -n 's/^ \* Version: *//p' "$MAIN" | head -1 | tr -d '\r')"
CONST="$(grep -o "CLS_VERSION', '[^']*'" "$MAIN" | cut -d"'" -f3)"
if [ "$VERSION" != "$CONST" ]; then
	echo "Version mismatch: header says $VERSION, CLS_VERSION says $CONST." >&2; exit 1
fi
if [ -n "${RELEASE_TAG:-}" ] && [ "${RELEASE_TAG#v}" != "$VERSION" ]; then
	echo "Tag $RELEASE_TAG does not match plugin version $VERSION." >&2; exit 1
fi
OUT="$REPO/dist"; STAGE="$(mktemp -d)"
cp -R "$REPO/cielo-license-server" "$STAGE/"
"$REPO/bin/copy-sdk.sh" "$STAGE/cielo-license-server/sdk"
mkdir -p "$OUT"; rm -f "$OUT/cielo-license-server.zip"
( cd "$STAGE" && zip -qr "$OUT/cielo-license-server.zip" cielo-license-server )
rm -rf "$STAGE"
"$REPO/bin/release-notes.sh" "$VERSION" > "$OUT/release-notes.md"
echo "$OUT/cielo-license-server.zip"
