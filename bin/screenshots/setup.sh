#!/usr/bin/env bash
# Builds the demo store the documentation's screenshots are taken on: a store
# (shop.example.com) and a customer's site (pat-plans.example.com), with made-up plugins,
# customers and sites. Everything stays on this computer.
#
#   sudo WC_ZIP=/path/woocommerce.zip bin/screenshots/setup.sh
#   node bin/screenshots/shoot.mjs            # all of docs/assets, or: shoot.mjs setup plans
#
# Needs root (port 80, /etc/hosts), PHP 8 with sqlite3, git, and WooCommerce's zip.
set -euo pipefail
HERE="$(cd "$(dirname "$0")" && pwd)"; REPO="$(cd "$HERE/../.." && pwd)"
ROOT="${SITE_ROOT:-/tmp/cls-demo}"
: "${WC_ZIP:?Set WC_ZIP to WooCommerce\'s zip}"
for name in shop.example.com:127.0.0.1 licenses.example.com:127.0.0.1 pat-plans.example.com:127.0.0.2; do
  grep -q " ${name%%:*}\$" /etc/hosts || echo "${name##*:} ${name%%:*}" >> /etc/hosts
done
for n in 1 2; do [ -f "/tmp/cls-demo-$n.pid" ] && kill "$(cat "/tmp/cls-demo-$n.pid")" 2>/dev/null || true; rm -f "/tmp/cls-demo-$n.pid"; done

SITE_ROOT="$ROOT" WC_ZIP="$WC_ZIP" "$REPO/tests/setup-site.sh"
"$REPO/tests/server.sh" stop
STORE="$ROOT/site"; CLIENT="$ROOT/client"
rm -rf "$CLIENT"; cp -R "$STORE" "$CLIENT"
rm -rf "$CLIENT/wp-content/plugins/woocommerce" "$CLIENT/wp-content/plugins/cielo-license-server"
sed -i "s#http://localhost:8098#http://shop.example.com#g" "$STORE/wp-config.php"
sed -i "s#http://localhost:8098#http://pat-plans.example.com#g; s#$STORE#$CLIENT#g" "$CLIENT/wp-config.php"
sed -i "s#$STORE#$CLIENT#g" "$CLIENT/wp-content/db.php"
sed "s#$STORE#$CLIENT#g" "$ROOT/router.php" > "$ROOT/router-client.php"
for site in "$STORE" "$CLIENT"; do
  rm -f "$site/wp-content/mu-plugins/cls-test-helpers.php"
  cp "$HERE/demo-helpers.php" "$site/wp-content/mu-plugins/"
done

export PHP_CLI_SERVER_WORKERS=4
cd "$ROOT"
setsid nohup php -S 127.0.0.1:80 -t site router.php > store.log 2>&1 < /dev/null & echo $! > /tmp/cls-demo-1.pid
setsid nohup php -S 127.0.0.2:80 -t client router-client.php > client.log 2>&1 < /dev/null & echo $! > /tmp/cls-demo-2.pid
sleep 1
SITE="$STORE" php "$HERE/demo-store.php"
REPO="$REPO" STORE="$STORE" SITE="$CLIENT" php "$HERE/demo-client.php"
echo "Store: http://shop.example.com/wp-admin  Customer: http://pat-plans.example.com/wp-admin  (admin / admin-pass-123)"
