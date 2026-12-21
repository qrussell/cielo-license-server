#!/usr/bin/env bash
# Builds languages/cielo-license-server.pot, the translation template, with WP-CLI.
#   bin/make-pot.sh          # write the template
#   bin/make-pot.sh --check  # fail when the template is out of date (CI)
# WP_CLI=/path/wp-cli.phar picks the WP-CLI to use (default: "wp" on the PATH).
set -euo pipefail
REPO="$(cd "$(dirname "$0")/.." && pwd)"
PLUGIN="$REPO/cielo-license-server"
POT="$PLUGIN/languages/cielo-license-server.pot"
WP=(wp)
if [ -n "${WP_CLI:-}" ]; then WP=(php "$WP_CLI"); fi
OUT="$(mktemp)"
"${WP[@]}" i18n make-pot "$PLUGIN" "$OUT" --slug=cielo-license-server --domain=cielo-license-server \
  --exclude=sdk,assets --no-location --headers='{"Report-Msgid-Bugs-To":"https://github.com/qrussell/cielo-license-server/issues"}' --allow-root --quiet
# The creation date changes on every run; compare and keep without it.
sed -i '/^"POT-Creation-Date:/d' "$OUT"
if [ "${1:-}" = "--check" ]; then
  if ! diff -q <(sed '/^"POT-Creation-Date:/d' "$POT") "$OUT" > /dev/null; then
    echo "languages/cielo-license-server.pot is out of date: run bin/make-pot.sh and commit it." >&2
    diff <(sed '/^"POT-Creation-Date:/d' "$POT") "$OUT" | head -20 >&2
    exit 1
  fi
  echo "translation template is current"
else
  mv "$OUT" "$POT"
  echo "wrote $POT"
fi
