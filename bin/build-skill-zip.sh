#!/usr/bin/env bash
# Builds docs/assets/cielo-license-integration-skill.zip (the Claude skill offered on
# the website) from skills/cielo-license-integration/. With --check, fails when the
# committed zip's files differ from the folder instead of writing it.
set -euo pipefail
cd "$(dirname "$0")/.."
NAME=cielo-license-integration
OUT=docs/assets/$NAME-skill.zip
if [ "${1:-}" = "--check" ]; then
	tmp=$(mktemp -d)
	trap 'rm -rf "$tmp"' EXIT
	unzip -q "$OUT" -d "$tmp"
	diff -r "skills/$NAME" "$tmp/$NAME" && echo "$OUT matches skills/$NAME"
	exit
fi
rm -f "$OUT"
(cd skills && zip -qrX "../$OUT" "$NAME" -x '*/__pycache__/*' '*.pyc')
echo "Wrote $OUT"
