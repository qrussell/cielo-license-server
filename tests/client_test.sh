#!/usr/bin/env bash
# Checks the drop-in client (examples/license-client) against the test site: it is
# installed as a small plugin ("Acme Widgets", product "notebook") and driven from PHP
# with the site's address changed per step, as if on two real sites.
# Run after setup-site.sh (and api_test.py). Exits non-zero on any FAIL.
set -uo pipefail
HERE="$(cd "$(dirname "$0")" && pwd)"; REPO="$(cd "$HERE/.." && pwd)"
ROOT="${SITE_ROOT:-/tmp/cls-site}"; P="$ROOT/site/wp-content/plugins/acme-widgets"
mkdir -p "$P"
cp "$REPO/examples/license-client/class-cielo-license-client.php" "$P/"
cat > "$P/acme-widgets.php" <<'PHP'
<?php
/**
 * Plugin Name: Acme Widgets
 * Version: 1.0.0
 * Update URI: http://localhost:8098/acme-widgets
 */
require_once __DIR__ . '/class-cielo-license-client.php';
// A real plugin writes the public key in as text; the test reads it from the store
// on the same site (so it waits for the store's plugin to load). The first address
// is dead, so every call uses the fallback.
function acme_license_start() {
	$GLOBALS['acme_license'] = new Cielo_License_Client(
		array(
			'servers'     => array( 'http://127.0.0.1:9/wp-json/cielo-licenses/v1/', 'http://localhost:8098/wp-json/cielo-licenses/v1/' ),
			'public_keys' => getenv( 'BAD_KEY' ) ? array( CLS_Signing::key_id() => base64_encode( str_repeat( 'k', 32 ) ) ) : array( CLS_Signing::key_id() => CLS_Signing::public_key() ),
			'product'     => 'notebook',
			'file'        => __FILE__,
			'name'        => 'Acme Widgets',
			'get_url'     => 'http://localhost:8098/free/',
		)
	);
}
did_action( 'plugins_loaded' ) ? acme_license_start() : add_action( 'plugins_loaded', 'acme_license_start' );
PHP
T=$(mktemp -d)/t.php
cat > "$T" <<'PHP'
<?php
$_SERVER['HTTP_HOST'] = 'localhost:8098'; $_SERVER['REQUEST_URI'] = '/';
require getenv( 'ROOT' ) . '/site/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';
activate_plugin( 'acme-widgets/acme-widgets.php' );
require_once WP_PLUGIN_DIR . '/acme-widgets/acme-widgets.php';
$c = $GLOBALS['acme_license'];
function ok( $n, $c, $i = '' ) { echo ( $c ? 'PASS ' : 'FAIL ' ) . $n . ( $c ? '' : ' ' . print_r( $i, true ) ) . "\n"; }
function fresh( $id ) { wp_cache_flush(); return cls_license( $id ); }
// A release as GitHub would give it, so no network is needed.
$zip_sha = hash( 'sha256', 'zip-bytes' );
set_transient( 'cls_release_' . md5( 'acme/notebook' ), array( 'version' => '1.1.0', 'zip' => 'https://github.com/acme/notebook/releases/download/v1.1.0/notebook.zip', 'sha256' => getenv( 'WRONG_SHA' ) ? str_repeat( '0', 64 ) : $zip_sha ), HOUR_IN_SECONDS );
// The zip itself: answered here, so the hash check runs without GitHub.
add_filter( 'pre_http_request', function ( $pre, $args, $url ) {
	if ( false === strpos( $url, '/cielo-licenses/v1/download' ) || empty( $args['filename'] ) ) { return $pre; }
	file_put_contents( $args['filename'], 'zip-bytes' );
	return array( 'headers' => array(), 'body' => '', 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => $args['filename'] );
}, 10, 3 );
if ( getenv( 'TAMPER' ) ) {
	// Someone between the site and the store changes "expired" into "valid".
	add_filter( 'http_response', function ( $r ) { $r['body'] = str_replace( '"status":"expired"', '"status":"valid"', $r['body'] ); return $r; } );
}
$domain = getenv( 'DOM' );
add_filter( 'home_url', function () use ( $domain ) { return 'https://' . $domain; } );
$id = (int) get_option( 'clt_license' );
if ( ! $id ) { $id = cls_create_license( array( 'plugin' => 'notebook', 'email' => 'pat@example.com' ) ); update_option( 'clt_license', $id ); }
$key  = cls_license( $id )['key'];
$item = function () use ( $c ) {
	delete_transient( 'cls_client_' . md5( 'notebook_license' ) );
	$t = $c->add_update( (object) array( 'checked' => array( 'acme-widgets/acme-widgets.php' => '1.0.0' ), 'response' => array(), 'no_update' => array() ) );
	return isset( $t->response['acme-widgets/acme-widgets.php'] ) ? $t->response['acme-widgets/acme-widgets.php'] : null;
};
switch ( getenv( 'STEP' ) ) {
	case 'first-site':
		ok( 'client: nothing is sent while no license is saved', null === $c->check( true ) );
		ok( 'client: no update entry without a license', null === $item() );
		$r = $c->activate( 'pat@example.com', 'CIELO-WRONG' );
		ok( 'client: unknown key refused', is_wp_error( $r ) && 'invalid' === $c->get()['status'], $r );
		$r = $c->activate( 'other@example.com', $key );
		ok( 'client: wrong email refused', is_wp_error( $r ) && 'email_mismatch' === $c->get()['status'], $r );
		$r = $c->activate( 'Pat@Example.com', $key );
		ok( 'client: activates (email in any case)', true === $r && $c->is_active(), $r );
		ok( 'client: server records the site', in_array( 'shop.example.net', fresh( $id )['domains'], true ), fresh( $id ) );
		$u = $item();
		ok( 'client: update 1.1.0 offered with a signed link', $u && '1.1.0' === $u->new_version && false !== strpos( $u->package, '/cielo-licenses/v1/download' ), $u );
		$code = $u ? (int) wp_remote_retrieve_response_code( wp_remote_get( $u->package, array( 'redirection' => 0 ) ) ) : 0;
		ok( 'client: the link redirects to the zip', 302 === $code, $code );
		$file = $c->download_package( false, 'stale', null, array( 'plugin' => 'acme-widgets/acme-widgets.php' ) );
		ok( 'client: update downloaded from a fresh signed answer, hash checked', is_string( $file ) && 'zip-bytes' === file_get_contents( $file ), $file );
		ok( 'client: other plugins\' downloads left alone', false === $c->download_package( false, 'x', null, array( 'plugin' => 'other/other.php' ) ) );
		ok( 'client: last signed answer time saved', time() - $c->get()['ok'] < 60, $c->get() );
		ok( 'client: plan and includes saved from the signed answer', '' !== $c->get()['plan'] && $c->includes( 'updates' ) && ! $c->includes( 'addons' ), $c->get() );
		break;
	case 'wrong-sha':
		$r = $c->download_package( false, 'stale', null, array( 'plugin' => 'acme-widgets/acme-widgets.php' ) );
		ok( 'client: zip that does not match package_sha256 refused', is_wp_error( $r ) && 'license_package_mismatch' === $r->get_error_code(), $r );
		break;
	case 'bad-key':
		$before = $c->get();
		ok( 'client: answers signed by another key are refused like an unreachable server', null === $c->check( true ) && $before['status'] === $c->get()['status'] );
		break;
	case 'tampered':
		update_post_meta( $id, '_license_expires', '2020-01-01' );
		ok( 'client: a changed answer fails its signature', null === $c->check( true ) && 'valid' === $c->get()['status'], $c->get() );
		delete_post_meta( $id, '_license_expires' );
		update_post_meta( $id, '_license_status', 'active' );
		break;
	case 'no-updates':
		update_post_meta( $id, '_license_includes', array( 'templates' ) ); // A templates-only license.
		$u = $item();
		ok( 'client: a plan without updates sees the update but gets no download', $u && '' === $u->package && $c->includes( 'templates' ) && ! $c->includes( 'updates' ), array( $u, $c->get() ) );
		delete_post_meta( $id, '_license_includes' );
		break;
	case 'grace':
		$l = $c->get(); $l['ok'] = time() - 31 * DAY_IN_SECONDS; update_option( 'notebook_license', $l, false );
		wp_set_current_user( 1 ); ob_start(); $c->render_box(); $box = ob_get_clean();
		ok( 'client: notice after 30 days without a good answer, still active', false !== strpos( $box, 'more than 30 days' ) && $c->is_active(), $box );
		break;
	case 'copy':
		ok( 'client: a copy on another domain is not licensed', ! $c->is_active() );
		ok( 'client: a copy sends nothing', null === $c->check( true ) );
		$r = $c->activate( 'pat@example.com', $key );
		ok( 'client: a second real site gets domain_limit naming the first', is_wp_error( $r ) && 'domain_limit' === $c->get()['status'] && false !== strpos( $r->get_error_message(), 'shop.example.net' ), $r );
		break;
	case 'get-license':
		global $wpdb; $wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '%cls_rl_%'" );
		$p = get_option( 'cls_products' ); $p['notebook']['free_until'] = gmdate( 'Y-m-d', time() + 30 * DAY_IN_SECONDS ); update_option( 'cls_products', $p ); // api_test.py closes it.
		ok( 'client: nothing waits before Get license is clicked', 'none' === $c->poll_claim() );
		$r = $c->claim( 'free', 'not-an-email' );
		ok( 'client: Get license needs an email', is_wp_error( $r ) );
		$r = $c->claim( 'free', 'Cl@Example.com', 'https://claim.example.net/wp-admin/options-general.php' );
		ok( 'client: Get license asks the server and waits', ! is_wp_error( $r ) && 'pending' === $r['status'] && $c->pending_claim() && 'cl@example.com' === $c->pending_claim()['email'], $r );
		ok( 'client: still waiting before the email link is confirmed', 'pending' === $c->poll_claim() && ! $c->is_active() );
		wp_set_current_user( 1 ); ob_start(); $c->render_box(); $box = ob_get_clean();
		ok( 'client: the box says to open the emailed link and checks by itself', false !== strpos( $box, 'We emailed a link to cl@example.com' ) && false !== strpos( $box, '_poll' ), $box );
		$mails = array_reverse( array_map( 'json_decode', file( WP_CONTENT_DIR . '/mail.log' ) ) );
		$link  = '';
		foreach ( $mails as $m ) { if ( 'cl@example.com' === $m->to && preg_match( '#(http\S+/claim/verify\S+)#', $m->message, $mm ) ) { $link = $mm[1]; break; } }
		parse_str( (string) wp_parse_url( $link, PHP_URL_QUERY ), $q );
		wp_remote_post( strtok( $link, '?' ), array( 'body' => $q ) );
		ok( 'client: once confirmed, the next check activates the key by itself', 'active' === $c->poll_claim() && $c->is_active() && 'cl@example.com' === $c->get()['email'] && ! $c->pending_claim(), $c->get() );
		ok( 'client: the server has the site on that free license', in_array( 'claim.example.net', cls_license( cls_find_license( $c->get()['key'] ) )['domains'], true ) );
		$c->deactivate();
		$r = $c->claim( 'free', 'someone-else@example.com' );
		ok( 'client: once the site is deactivated, Get license works there with another email', ! is_wp_error( $r ), $r );
		$c->forget_claim();
		ok( 'client: Cancel forgets the request', null === $c->pending_claim() && 'none' === $c->poll_claim() );
		$r = $c->claim( 'buy', 'cl@example.com' );
		ok( 'client: Buy without a plan sold in WooCommerce says so', is_wp_error( $r ) && 'license_no_checkout' === $r->get_error_code(), $r );
		break;
	case 'revoked':
		update_post_meta( $id, '_license_status', 'revoked' );
		$c->activate( 'pat@example.com', $key );
		$u = $item();
		ok( 'client: revoked license sees the update without a download', $u && '' === $u->package, $u );
		update_post_meta( $id, '_license_status', 'active' );
		$c->activate( 'pat@example.com', $key );
		ok( 'client: deactivate', true === $c->deactivate() );
		ok( 'client: site freed on the server', ! in_array( 'shop.example.net', fresh( $id )['domains'], true ), fresh( $id ) );
		ok( 'client: key forgotten on the site', '' === $c->get()['key'] );
		break;
}
PHP
run() { env ROOT="$ROOT" "$@" php "$T"; }
OUT=$( {
  run DOM=shop.example.net STEP=first-site
  run DOM=shop.example.net STEP=wrong-sha WRONG_SHA=1
  run DOM=shop.example.net STEP=bad-key BAD_KEY=1
  run DOM=shop.example.net STEP=tampered TAMPER=1
  run DOM=shop.example.net STEP=no-updates
  run DOM=shop.example.net STEP=grace
  run DOM=copy.example.org STEP=copy
  run DOM=shop.example.net STEP=revoked
  run DOM=claim.example.net STEP=get-license
} 2>&1 )
echo "$OUT"
echo "$(grep -c '^PASS' <<< "$OUT") passed, $(grep -c '^FAIL' <<< "$OUT") failed"
! grep -qv '^PASS' <<< "$OUT"
