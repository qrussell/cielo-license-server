#!/usr/bin/env bash
# Builds the server plugin's release zip, dist/cielo-license-server.zip, with the
# SDK for client plugins inside (cielo-license-server/sdk/), so Licenses > Integrate
# can hand it out. Run from anywhere: bin/build-zip.sh
set -euo pipefail
REPO="$(cd "$(dirname "$0")/.." && pwd)"
OUT="$REPO/dist"; STAGE="$(mktemp -d)"
cp -R "$REPO/cielo-license-server" "$STAGE/"
"$REPO/bin/copy-sdk.sh" "$STAGE/cielo-license-server/sdk"
mkdir -p "$OUT"; rm -f "$OUT/cielo-license-server.zip"
( cd "$STAGE" && zip -qr "$OUT/cielo-license-server.zip" cielo-license-server )
rm -rf "$STAGE"
echo "$OUT/cielo-license-server.zip"
