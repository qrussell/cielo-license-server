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
# Every release must carry the "Check for updates" link on the Plugins page
# (Quentin, 2026-12-22): the bundled client must add it, the plugin must load
# the SDK, and its admin-post handler must be there.
CLIENT="$STAGE/cielo-license-server/sdk/class-cielo-license-client.php"
for needle in "add_filter( 'plugin_row_meta', array( \$this, 'row_meta' )" "'Check for updates'" "'_updates', array( \$this, 'check_updates' )"; do
	if ! grep -qF "$needle" "$CLIENT"; then
		echo "Release check failed: the Check for updates link is missing ($needle not in the bundled client)." >&2; rm -rf "$STAGE"; exit 1
	fi
done
if ! grep -q "cielo_license_register" "$STAGE/cielo-license-server/cielo_license_server.php"; then
	echo "Release check failed: the plugin no longer registers with its SDK copy, so it has no Check for updates link." >&2; rm -rf "$STAGE"; exit 1
fi
mkdir -p "$OUT"; rm -f "$OUT/cielo-license-server.zip"
( cd "$STAGE" && zip -qr "$OUT/cielo-license-server.zip" cielo-license-server )
rm -rf "$STAGE"
"$REPO/bin/release-notes.sh" "$VERSION" > "$OUT/release-notes.md"
echo "$OUT/cielo-license-server.zip"
