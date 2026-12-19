#!/usr/bin/env bash
# Puts the SDK for client plugins (sdk/ + the drop-in client) into a folder:
#   bin/copy-sdk.sh <folder>
# Used by bin/build-zip.sh and tests/setup-site.sh. The client class lives in
# examples/license-client/ only; this is the one place that copies it.
set -euo pipefail
REPO="$(cd "$(dirname "$0")/.." && pwd)"
DEST="${1:?usage: $0 <folder>}"
mkdir -p "$DEST"
cp "$REPO/sdk/cielo-license.php" "$REPO/sdk/class-cielo-license-sdk.php" "$REPO/sdk/README.md" "$DEST/"
cp "$REPO/examples/license-client/class-cielo-license-client.php" "$DEST/"
