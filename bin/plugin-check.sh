#!/usr/bin/env bash
# Runs WordPress's Plugin Check on the release zip, in the throwaway test site:
#   WP_CLI=/path/wp-cli.phar bin/plugin-check.sh
# Fails only on errors (warnings are printed). Needs tests/setup-site.sh first.
set -euo pipefail
REPO="$(cd "$(dirname "$0")/.." && pwd)"
SITE="${SITE_ROOT:-/tmp/cls-site}/site"
WP="php ${WP_CLI:?set WP_CLI to wp-cli.phar} --path=$SITE --allow-root --url=http://localhost:8098"
ZIP="$("$REPO/bin/build-zip.sh" | tail -1)"
# The checked copy is exactly the release zip.
rm -rf "$SITE/wp-content/plugins/cielo-license-server"
unzip -q "$ZIP" -d "$SITE/wp-content/plugins"
if [ ! -d "$SITE/wp-content/plugins/plugin-check" ]; then
  curl -sSfL -o /tmp/plugin-check.zip https://downloads.wordpress.org/plugin/plugin-check.latest-stable.zip
  unzip -q /tmp/plugin-check.zip -d "$SITE/wp-content/plugins"
fi
$WP plugin activate plugin-check >/dev/null
$WP plugin check cielo-license-server --format=csv --fields=file,line,type,code,message > /tmp/plugin-check.csv || true
cat /tmp/plugin-check.csv
ERRORS="$(grep -c ',ERROR,' /tmp/plugin-check.csv || true)"
WARNINGS="$(grep -c ',WARNING,' /tmp/plugin-check.csv || true)"
echo "Plugin Check: $ERRORS errors, $WARNINGS warnings"
test "$ERRORS" = "0"
