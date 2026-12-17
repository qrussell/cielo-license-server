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
$GLOBALS['acme_license'] = new Cielo_License_Client(
	array(
		'server'  => 'http://localhost:8098/wp-json/cielo-licenses/v1/',
		'product' => 'notebook',
		'file'    => __FILE__,
		'name'    => 'Acme Widgets',
		'get_url' => 'http://localhost:8098/free/',
	)
);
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
set_transient( 'cls_release_' . md5( 'acme/notebook' ), array( 'version' => '1.1.0', 'zip' => 'https://github.com/acme/notebook/releases/download/v1.1.0/notebook.zip' ), HOUR_IN_SECONDS );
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
		break;
	case 'copy':
		ok( 'client: a copy on another domain is not licensed', ! $c->is_active() );
		ok( 'client: a copy sends nothing', null === $c->check( true ) );
		$r = $c->activate( 'pat@example.com', $key );
		ok( 'client: a second real site gets domain_limit naming the first', is_wp_error( $r ) && 'domain_limit' === $c->get()['status'] && false !== strpos( $r->get_error_message(), 'shop.example.net' ), $r );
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
OUT=$( { ROOT="$ROOT" DOM=shop.example.net STEP=first-site php "$T"; ROOT="$ROOT" DOM=copy.example.org STEP=copy php "$T"; ROOT="$ROOT" DOM=shop.example.net STEP=revoked php "$T"; } 2>&1 )
echo "$OUT"
echo "$(grep -c '^PASS' <<< "$OUT") passed, $(grep -c '^FAIL' <<< "$OUT") failed"
! grep -qv '^PASS' <<< "$OUT"
