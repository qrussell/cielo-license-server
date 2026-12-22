#!/usr/bin/env bash
# Runs the conformance test kit (test-kit/) the way a plugin's CI would: against a
# small plugin that follows the standard (must pass), then against copies that break
# one rule each (must fail on that rule). Also checks that no page waits for the
# store (SDK 1.2.4). Run after setup-site.sh. Exits non-zero on any FAIL.
set -uo pipefail
HERE="$(cd "$(dirname "$0")" && pwd)"; REPO="$(cd "$HERE/.." && pwd)"
ROOT="${SITE_ROOT:-/tmp/cls-site}"; PLUGINS="$ROOT/site/wp-content/plugins"; URL=http://localhost:8098
P="$PLUGINS/acme-kit"; PASS=0; FAIL=0
ok() { if [ "$2" = 0 ]; then echo "PASS $1"; PASS=$((PASS+1)); else echo "FAIL $1"; [ -n "${3:-}" ] && echo "$3"; FAIL=$((FAIL+1)); fi; }
wp() { SITE="$ROOT/site" php -r '$_SERVER["HTTP_HOST"]="localhost:8098"; $_SERVER["REQUEST_URI"]="/"; require getenv("SITE")."/wp-load.php"; require_once ABSPATH."wp-admin/includes/plugin.php"; '"$1"; }
play() { php "$REPO/test-kit/play-store.php" --wp="$ROOT/site" --plugin=acme-kit --test-site "$@" 2>&1; }

make_plugin() {
  rm -rf "$P"; mkdir -p "$P"; "$REPO/bin/copy-sdk.sh" "$P/cielo-license"
  cat > "$P/acme-kit.php" <<'PHP'
<?php
/**
 * Plugin Name: Acme Kit
 * Version: 1.0.0
 * Update URI: https://shop.example.com/acme-kit
 */
require_once __DIR__ . '/cielo-license/cielo-license.php';
cielo_license_register( __FILE__ );
function acme_kit_export() {
	return cielo_license_allowed( 'acme-kit', 'export-pdf' ) ? 'pdf' : '';
}
function acme_kit_templates() {
	return cielo_license_allowed( 'acme-kit', 'templates' ) ? array( 'one', 'two' ) : array();
}
PHP
  cat > "$P/uninstall.php" <<'PHP'
<?php
require_once __DIR__ . '/cielo-license/cielo-license.php';
cielo_license_uninstall( 'acme-kit' );
PHP
  cat > "$P/cielo-license-probes.php" <<'PHP'
<?php
return array(
	'export-pdf' => function () { return 'pdf' === acme_kit_export(); },
	'templates'  => function () { return array() !== acme_kit_templates(); },
);
PHP
  cat > "$P/readme.txt" <<'TXT'
=== Acme Kit ===
Requires at least: 6.2
Requires PHP: 7.4
Tested up to: 6.8

== External services ==
This plugin contacts licenses.example.com for licenses and updates and sends a system report.
TXT
  python3 - "$P/cielo-license.json" <<'PY'
import base64, hashlib, json, sys
raw = bytes(range(32))
json.dump({'slug': 'acme-kit', 'name': 'Acme Kit', 'client': {
    'servers': ['https://licenses.example.com/wp-json/cielo-licenses/v1/', 'https://shop.example.com/wp-json/cielo-licenses/v1/'],
    'public_keys': {hashlib.sha256(raw).hexdigest()[:16]: base64.b64encode(raw).decode()},
    'premium_features': ['export-pdf', 'templates'], 'premium_off': 'PDF export is hidden.', 'local_mode': 'full'}}, open(sys.argv[1], 'w'), indent=2)
PY
}

# Only acme-kit is on trial: the site's other plugins are off meanwhile, and back on whatever happens.
OTHERS=$(wp 'echo base64_encode( serialize( array_values( array_diff( (array) get_option( "active_plugins" ), array( "acme-kit/acme-kit.php" ) ) ) ) ); update_option( "active_plugins", array() );')
HANG=""
cleanup() {
  [ -n "$HANG" ] && kill "$HANG" 2>/dev/null
  rm -rf "$ROOT/site/wp-content/mu-plugins/cls-conformance.php" "$P"
  OTHERS="$OTHERS" wp 'update_option( "active_plugins", unserialize( base64_decode( getenv( "OTHERS" ) ) ) ); delete_option( "acme_kit_license" ); delete_option( "acme_kit_license_reach" ); wp_clear_scheduled_hook( "acme_kit_license_checkin" );'
}
trap cleanup EXIT

make_plugin
OUT=$(php "$REPO/test-kit/check-files.php" "$P"); ok "files: a plugin that follows the standard passes" $? "$OUT"
grep -q ' 0 warnings, 0 failed' <<< "$OUT"; ok "files: and without a warning" $? "$OUT"
OUT=$(play); ok "store: a plugin that follows the standard passes every state" $? "$OUT"
grep -q '^53 passed, 0 failed' <<< "$OUT"; ok "store: 51 states and the two uninstall checks ran" $? "$OUT"
grep -q " passed, " <<< "$OUT" && ! grep -q WARN <<< "$OUT"; ok "store: every feature was probed" $? "$OUT"
python3 - "$P/cielo-license.json" <<'PY'
import json, sys
c = json.load(open(sys.argv[1])); c['features'] = 'licensed'; c['client']['closed_off'] = 'The shop page is closed; your data can still be exported.'
json.dump(c, open(sys.argv[1], 'w'), indent=2)
PY
OUT=$(play --keep-data); [ $? = 0 ] && grep -q '^PASS free trial over, the store stops the plugin => the plugin stops' <<< "$OUT" && grep -q '^PASS public site that never reached the store, after 8 days (features licensed) => premium features off' <<< "$OUT" && grep -q '^PASS store closed, premium features off, also with a license => the plugin stops' <<< "$OUT"; ok "store: a plugin with no free use stops when its trial or license ends, or the store closes" $? "$OUT"
make_plugin
php "$REPO/test-kit/play-store.php" --wp="$ROOT/site" --plugin=acme-kit > /dev/null 2>&1; [ $? = 2 ]; ok "store: refuses to run without --test-site" $?

# breaks <name> <expected FAIL line> <command that breaks it>
breaks() {
  make_plugin; ( cd "$P" && eval "$3" )
  OUT=$(php "$REPO/test-kit/check-files.php" "$P"); local code=$?
  [ $code = 1 ] && grep -q "^FAIL $2" <<< "$OUT" && [ "$(grep -c '^FAIL' <<< "$OUT")" = 1 ]; ok "files: finds $1" $? "$OUT"
}
breaks "an edited SDK" "SDK .* is unchanged" "echo '// mine' >> cielo-license/class-cielo-license-sdk.php"
breaks "an undeclared feature key" "every feature asked about" "echo \"cielo_license_allowed( 'acme-kit', 'secret' );\" >> acme-kit.php"
breaks "a declared feature nobody asks about" "every declared feature" "sed -i 's/\"templates\"/\"templates\", \"bulk-edit\"/' cielo-license.json"
breaks "a plugin that stops without saying so" "a plugin that can stop" "echo \"if ( cielo_license_stopped( 'acme-kit' ) ) { return; }\" >> acme-kit.php"
breaks "a missing Update URI" "Update URI" "sed -i '/Update URI/d' acme-kit.php"
breaks "an uninstall.php that keeps the license" "uninstall.php" "echo '<?php // cielo_license_uninstall( 1 )' > uninstall.php"
breaks "code that reads the saved license" "no other code reads" "echo \"<?php get_option( 'acme_kit_license' );\" > x.php"
breaks "code that calls the store" "no other code calls" "echo \"<?php \\\$u = 'https://licenses.example.com/wp-json/cielo-licenses/v1/verify';\" > x.php"
breaks "a readme.txt without the license server" "readme.txt names" "sed -i 's/licenses.example.com/our server/' readme.txt"
breaks "a public key under the wrong id" "client.public_keys" "sed -i 's/\"[0-9a-f]\\{16\\}\"/\"0000000000000000\"/' cielo-license.json"

make_plugin; sed -i "s/return cielo_license_allowed( 'acme-kit', 'export-pdf' ) ? 'pdf' : '';/cielo_license_allowed( 'acme-kit', 'export-pdf' ); return 'pdf';/" "$P/acme-kit.php"
OUT=$(play --keep-data); CODE=$?
[ $CODE = 1 ] && grep -q "^FAIL license revoked.*the plugin's export-pdf works, it should not" <<< "$OUT" && grep -q "^PASS no license, features free" <<< "$OUT"; ok "store: finds a feature that is not gated where it runs" $? "$OUT"
make_plugin; echo "add_action( 'init', function () { cielo_license( 'acme-kit' )->check( true ); } );" >> "$P/acme-kit.php"
OUT=$(play --keep-data); grep -q "^FAIL new install, no answer yet.*opening a page called the license server" <<< "$OUT"; ok "store: finds a plugin that calls the store on a page load" $? "$OUT"

# The plugin's own license is put back after a run.
make_plugin
wp 'update_option( "acme_kit_license", array( "key" => "MINE", "email" => "me@example.com" ) );'
play --keep-data > /dev/null
[ "$(wp 'echo get_option( "acme_kit_license" )["key"];')" = MINE ]; ok "store: puts the saved license back" $?

# No page waits (SDK 1.2.4): over HTTP, with a last answer that has run out. The
# plugin's store here is an address that takes the connection and never answers.
python3 -c '
import socket, time
s = socket.socket(); s.setsockopt(socket.SOL_SOCKET, socket.SO_REUSEADDR, 1); s.bind(("127.0.0.1", 8099)); s.listen(50); n = 0
s.settimeout(120)
while True:
    try: c, _ = s.accept()
    except Exception: break
    n += 1; open("/tmp/cls-hang.log", "w").write(str(n)); globals().setdefault("k", []).append(c)
' & HANG=$!
echo 0 > /tmp/cls-hang.log
sed -i 's#https://licenses.example.com#http://127.0.0.1:8099#; s#https://shop.example.com#http://127.0.0.1:8099#' "$P/cielo-license.json"
mkdir -p "$ROOT/site/wp-content/mu-plugins"
cat > "$ROOT/site/wp-content/mu-plugins/cls-conformance.php" <<'PHP'
<?php
// Test only: builds the update list on every page, as WordPress does twice a day, without wordpress.org.
add_action( 'init', function () {
	if ( empty( $_GET['cls_list'] ) ) { return; }
	$t = apply_filters( 'pre_set_site_transient_update_plugins', (object) array( 'checked' => array( 'acme-kit/acme-kit.php' => '1.0.0' ), 'response' => array(), 'no_update' => array() ) );
	wp_send_json( array( 'new' => isset( $t->response['acme-kit/acme-kit.php'] ) ? $t->response['acme-kit/acme-kit.php']->new_version : '', 'due' => (int) wp_next_scheduled( 'acme_kit_license_checkin' ) ) );
} );
PHP
wp 'activate_plugin( "acme-kit/acme-kit.php" ); delete_option( "acme_kit_license" ); wp_clear_scheduled_hook( "acme_kit_license_checkin" ); $k = "cls_client_anon_" . md5( "acme_kit_license" ); delete_transient( $k ); set_transient( $k . "_last", array( "status" => "no_license", "new_version" => "1.5.0", "package" => "" ), DAY_IN_SECONDS );'
echo 0 > /tmp/cls-hang.log
R=$(curl -s -m 30 -w ' %{time_total}' "$URL/?cls_list=1")
grep -q '"new":"1.5.0"' <<< "$R"; ok "page: shows the last answer known while a new one is due" $? "$R"
grep -qv '"due":0' <<< "$R"; ok "page: schedules the check for WP-Cron" $? "$R"
[ "$(cat /tmp/cls-hang.log)" = 0 ] && awk '{ exit !( $NF < 4 ) }' <<< "$R"; ok "page: does not call the store, so it is not held up" $? "$R calls $(cat /tmp/cls-hang.log)"
# In WP-Cron the same check does call, for 5 seconds an address at most, and rests for an hour after a failure.
R=$(wp '$t = microtime( true ); do_action( "acme_kit_license_checkin" ); $one = microtime( true ) - $t; $t = microtime( true ); do_action( "acme_kit_license_checkin" ); printf( "%.1f %.1f", $one, microtime( true ) - $t );')
[ "$(cat /tmp/cls-hang.log)" -ge 1 ] && awk '{ exit !( $1 > 4 && $1 < 12 && $2 < 1 ) }' <<< "$R"; ok "cron: gives up after 5 seconds an address, and does not ask again at once" $? "$R"
# WP-Cron that never runs (DISABLE_WP_CRON on the test site): once the event is an hour late, the check runs after the page.
wp 'delete_transient( "cls_client_anon_" . md5( "acme_kit_license" ) ); wp_clear_scheduled_hook( "acme_kit_license_checkin" ); wp_schedule_single_event( time() - 2 * HOUR_IN_SECONDS, "acme_kit_license_checkin" );'
echo 0 > /tmp/cls-hang.log
curl -s -m 30 -o /dev/null "$URL/?cls_list=1"
[ "$(cat /tmp/cls-hang.log)" -ge 1 ]; ok "page: checks in after the page where WP-Cron does not run" $? "calls $(cat /tmp/cls-hang.log)"

echo "$PASS passed, $FAIL failed"
[ "$FAIL" = 0 ]
