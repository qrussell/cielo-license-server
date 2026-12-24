#!/usr/bin/env bash
# Checks the drop-in client (examples/license-client) against the test site: it is
# installed as a small plugin ("Acme Widgets", product "notebook") and driven from PHP
# with the site's address changed per step, as if on two real sites.
# Run after setup-site.sh (and api_test.py). Exits non-zero on any FAIL.
set -uo pipefail
HERE="$(cd "$(dirname "$0")" && pwd)"; REPO="$(cd "$HERE/.." && pwd)"
ROOT="${SITE_ROOT:-/tmp/cls-site}"; P="$ROOT/site/wp-content/plugins/acme-widgets"
mkdir -p "$P"
# Renamed with the plugin's prefix, as the guide says (the store's own SDK copy
# already defines Cielo_License_Client on this site).
sed 's/\bCielo_License_Client\b/Acme_License_Client/g' "$REPO/examples/license-client/class-cielo-license-client.php" > "$P/class-cielo-license-client.php"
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
	if ( ! class_exists( 'CLS_Signing' ) ) {
		return; // The store's plugin is off (extras_test turns it off and on again).
	}
	$GLOBALS['acme_license'] = new Acme_License_Client(
		array(
			'servers'     => array( 'http://127.0.0.1:9/wp-json/cielo-licenses/v1/', 'http://localhost:8098/wp-json/cielo-licenses/v1/' ),
			'public_keys' => getenv( 'BAD_KEY' ) ? array( CLS_Signing::key_id() => base64_encode( str_repeat( 'k', 32 ) ) ) : array( CLS_Signing::key_id() => CLS_Signing::public_key() ),
			'product'     => 'notebook',
			'file'        => __FILE__,
			'name'        => 'Acme Widgets',
			'get_url'     => 'http://localhost:8098/free/',
			// Test only: the release key the "signed" step makes (a real plugin writes it in).
			'release_keys' => (array) get_option( 'clt_release_keys', array() ),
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
function new_zip( $name, $text ) { $f = tempnam( sys_get_temp_dir(), 'zip' ); if ( class_exists( 'ZipArchive' ) ) { $z = new ZipArchive(); $z->open( $f, ZipArchive::OVERWRITE ); $z->addFromString( $name, $text ); $z->close(); } else { require_once ABSPATH . 'wp-admin/includes/class-pclzip.php'; unlink( $f ); $z = new PclZip( $f ); $z->create( array( array( PCLZIP_ATT_FILE_NAME => $name, PCLZIP_ATT_FILE_CONTENT => $text ) ) ); } $b = file_get_contents( $f ); unlink( $f ); return $b; }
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
// Server-side product settings for a step, and a clean slate of client caches.
$set_product = function ( $kw ) { $p = get_option( 'cls_products' ); $p['notebook'] = array_merge( $p['notebook'], $kw ); update_option( 'cls_products', $p ); };
$no_cache = function () { global $wpdb; $wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '%cls_client_%'" ); wp_cache_flush(); };
$gh_calls = 0;
add_filter( 'http_request_args', function ( $a, $url ) use ( &$gh_calls ) { if ( 0 === strpos( $url, 'https://api.github.com/repos/acme/notebook/releases?' ) ) { $gh_calls++; } return $a; }, 10, 2 );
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
		$r = $c->check( true );
		ok( 'client: without a license only a keyless question is sent; the store says "nothing" and nothing is saved', is_array( $r ) && 'no_license' === $r['status'] && '' === $r['new_version'] && '' === $r['package'] && '' === $c->get()['key'] && '' === $c->get()['status'], array( $r, $c->get() ) );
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
	case 'key-change':
		// A plugin released with both public keys keeps trusting the store across a
		// key change; one with only the old key refuses the new key's answers.
		$args = function ( $keys, $option ) { return array( 'servers' => array( 'http://localhost:8098/wp-json/cielo-licenses/v1/' ), 'public_keys' => $keys, 'product' => 'notebook', 'file' => WP_PLUGIN_DIR . '/acme-widgets/acme-widgets.php', 'name' => 'Acme Widgets', 'option' => $option ); };
		$old_only = array( CLS_Signing::key_id() => CLS_Signing::public_key() );
		CLS_Signing::prepare_next();
		$both = new Acme_License_Client( $args( CLS_Signing::keys(), 'kc_both' ) );
		$old  = new Acme_License_Client( $args( $old_only, 'kc_old' ) );
		ok( 'key change: before the switch, both plugins trust the store', is_array( $both->check( true ) ) && is_array( $old->check( true ) ) );
		CLS_Signing::switch_to_next();
		ok( 'key change: after the switch, a plugin with both keys still trusts the store', is_array( $both->check( true ) ) );
		ok( 'key change: a plugin with only the old key refuses the new key\'s answers', null === $old->check( true ) );
		CLS_Signing::switch_back();
		CLS_Signing::discard_next();
		ok( 'key change: switched back, the old-key plugin trusts the store again', is_array( $old->check( true ) ) );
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
	case 'from-github':
		$set_product( array( 'updates_from' => 'github' ) ); $no_cache();
		$u = $item();
		ok( 'github: the server points the plugin at GitHub, which finds 2.0.0 (no beta, no draft) and its zip', $u && '2.0.0' === $u->new_version && 'https://github.com/acme/notebook/releases/download/v2.0.0/notebook.zip' === $u->package, $u );
		$before = $gh_calls;
		$item();
		ok( 'github: GitHub is asked at most every 12 hours', $before === $gh_calls, array( $before, $gh_calls ) );
		$file = $c->download_package( false, 'stale', null, array( 'plugin' => 'acme-widgets/acme-widgets.php' ) );
		ok( 'github: the download asks the server again, then takes the zip from GitHub, digest checked', is_string( $file ) && 'zip-bytes' === file_get_contents( $file ) && $gh_calls > $before, array( $file, $gh_calls ) );
		$set_product( array( 'betas' => 'everyone' ) ); $no_cache();
		$u = $item();
		ok( 'github: when the server allows betas, the beta is offered', $u && '2.1.0-beta.1' === $u->new_version && false !== strpos( $u->package, 'v2.1.0-beta.1' ), $u );
		$set_product( array( 'betas' => 'beta_sites' ) );
		update_post_meta( $id, '_license_includes', array( 'templates' ) ); $no_cache();
		$u = $item();
		$r = $c->download_package( false, 'stale', null, array( 'plugin' => 'acme-widgets/acme-widgets.php' ) );
		ok( 'github: a plan without updates is not pointed at GitHub and gets no download', $u && '' === $u->package && is_wp_error( $r ), array( $u, $r ) );
		delete_post_meta( $id, '_license_includes' );
		// "Can update": an ended license is never worse off than no license.
		$set_product( array( 'unlicensed' => 'update' ) );
		update_post_meta( $id, '_license_expires', '2020-01-01' ); $no_cache();
		$u = $item();
		$file = $c->download_package( false, 'stale', null, array( 'plugin' => 'acme-widgets/acme-widgets.php' ) );
		ok( 'github, "Can update": an ended license still gets the update and downloads it', $u && '2.0.0' === $u->new_version && '' !== $u->package && is_string( $file ) && 'expired' === $c->get()['status'], array( $u, $file, $c->get() ) );
		wp_set_current_user( 1 ); ob_start(); $c->render_box(); $box = ob_get_clean();
		ok( 'github, "Can update": the box says an ended license still gets updates', false !== strpos( $box, 'still gets updates' ), $box );
		delete_post_meta( $id, '_license_expires' ); update_post_meta( $id, '_license_status', 'active' );
		$set_product( array( 'unlicensed' => 'nothing' ) ); $no_cache();
		$c->check( true );
		break;
	case 'from-host':
		getenv( 'BAD_SHA' ) ? update_option( 'cls_test_bad_sha', 1 ) : delete_option( 'cls_test_bad_sha' );
		delete_transient( 'cls_release_' . md5( 'url:https://dl.example.com/notebook/latest.json' ) ); // The server reads the host again.
		$set_product( array( 'updates_from' => 'url', 'updates_url' => 'https://dl.example.com/notebook/latest.json' ) ); $no_cache();
		$u = $item();
		if ( ! getenv( 'BAD_SHA' ) ) {
			ok( 'host: the server points the plugin at another host\'s latest.json', $u && '2.2.0' === $u->new_version && 'https://dl.example.com/notebook/notebook-2.2.0.zip' === $u->package, $u );
		}
		$r = $c->download_package( false, 'stale', null, array( 'plugin' => 'acme-widgets/acme-widgets.php' ) );
		// With BAD_SHA the host's latest.json names a checksum that is not its zip's.
		// The server pinned the zip it saw first; when it reads the host again it finds
		// them different, tells no site to download, and warns the store's admins.
		if ( getenv( 'BAD_SHA' ) ) {
			ok( 'host: a latest.json whose checksum is not its zip\'s gets no download', is_wp_error( $r ) && 'license_package' === $r->get_error_code() && isset( get_option( 'cls_swapped_releases' )['https://dl.example.com/notebook/latest.json'] ), array( $r, get_option( 'cls_swapped_releases' ) ) );
		} else {
			ok( 'host: downloaded and checked', is_string( $r ) && 'zip-bytes' === file_get_contents( $r ), $r );
		}
		break;
	case 'unchecked':
		// latest.json without a sha256, and the server could not download the zip
		// to pin it: nothing proves the zip, so the client does not install it.
		update_option( 'cls_test_no_sha', 1 ); delete_option( 'cls_test_bad_sha' );
		delete_transient( 'cls_release_' . md5( 'url:https://dl.example.com/notebook/latest.json' ) );
		delete_option( 'cls_last_release_' . md5( 'url:https://dl.example.com/notebook/latest.json' ) );
		$set_product( array( 'updates_from' => 'url', 'updates_url' => 'https://dl.example.com/notebook/latest.json' ) ); $no_cache();
		$u = $item();
		$r = $c->download_package( false, 'stale', null, array( 'plugin' => 'acme-widgets/acme-widgets.php' ) );
		ok( 'client: a zip with no checksum from the server or the host is not installed', is_wp_error( $r ) && 'license_package_unchecked' === $r->get_error_code(), $r );
		delete_option( 'cls_test_no_sha' );
		delete_transient( 'cls_release_' . md5( 'url:https://dl.example.com/notebook/latest.json' ) );
		delete_option( 'cls_last_release_' . md5( 'url:https://dl.example.com/notebook/latest.json' ) );
		break;
	case 'up-to-date':
		// Check for updates says "up to date" only when the newest version is known.
		wp_set_current_user( 1 );
		$_REQUEST['_wpnonce'] = wp_create_nonce( 'notebook_license_updates' );
		add_filter( 'wp_redirect', function ( $to ) { throw new Exception( $to ); } );
		add_filter( 'allowed_redirect_hosts', function ( $h ) { $h[] = 'localhost'; return $h; } ); // The home address is pretended here.
		$github = true; $older = false; // Whether GitHub answers this site; whether the store is one before 1.4.11.
		add_filter( 'pre_http_request', function ( $pre, $args, $url ) use ( &$github ) {
			$is = 'https://api.github.com/repos/acme/notebook/releases?per_page=30' === $url && ! $github;
			return $is ? array( 'headers' => array(), 'body' => '{"message":"API rate limit exceeded"}', 'response' => array( 'code' => 403, 'message' => '' ), 'cookies' => array(), 'filename' => null ) : $pre;
		}, 20, 3 );
		add_filter( 'http_response', function ( $r, $a, $url ) use ( &$older ) { if ( $older && false !== strpos( $url, '/cielo-licenses/v1/update' ) ) { $r['body'] = wp_json_encode( array_diff_key( json_decode( $r['body'], true ), array( 'update_note' => 1 ) ) ); } return $r; }, 10, 3 );
		$forget = function () use ( $no_cache ) { global $wpdb; $wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '%cls_rl_%' OR option_name LIKE '%cls_release_%' OR option_name LIKE 'cls_last_release_%'" ); $no_cache(); };
		$click  = function () use ( $c ) {
			try { $c->check_updates(); } catch ( Exception $e ) { parse_str( (string) wp_parse_url( $e->getMessage(), PHP_URL_QUERY ), $_GET ); }
			ob_start(); $c->updates_notice();
			return html_entity_decode( ob_get_clean(), ENT_QUOTES );
		};
		$says  = function ( $n, $words, $r ) { ok( 'check for updates: ' . $n, false !== strpos( $r, $words ) && false !== strpos( $r, 'notice-warning' ) && false === strpos( $r, 'up to date' ), $r ); };
		$saved = get_option( 'cls_products' );
		$file  = WP_PLUGIN_DIR . '/acme-widgets/acme-widgets.php'; $code = file_get_contents( $file );
		$have  = function ( $v ) use ( $file, $code ) { file_put_contents( $file, str_replace( 'Version: 1.0.0', 'Version: ' . $v, $code ) ); };
		$set_product( array( 'updates_from' => 'github', 'repo' => 'acme/notebook', 'betas' => 'off', 'signed' => 'off', 'unlicensed' => 'update' ) );

		$have( '2.0.0' ); $forget();
		$r = $click(); ok( 'check for updates: up to date when the newest version is installed', false !== strpos( $r, 'is up to date (version 2.0.0)' ) && false !== strpos( $r, 'notice-success' ), $r );
		$github = false; $forget();
		$r = $click(); ok( 'check for updates: also when only the store could ask GitHub', false !== strpos( $r, 'is up to date' ), $r );
		update_option( 'cls_test_github_down', 1 ); $no_cache(); delete_transient( 'cls_release_' . md5( 'acme/notebook' ) );
		$says( 'GitHub down, only an earlier release known', 'gave no answer just now', $click() );
		$says( 'and again while the store keeps that earlier release', 'gave no answer just now', $click() );
		$forget();
		$says( 'GitHub down, no release ever seen', 'gave no answer just now', $click() );
		delete_option( 'cls_test_github_down' );
		$have( '1.0.0' ); $forget();
		$says( 'a new version this site could not fetch is not blamed on a missing license', '2.0.0 is out, but this site could not find it', $click() );
		$github = true;
		$set_product( array( 'repo' => 'acme/empty' ) ); $forget();
		$says( 'nothing published where updates come from', 'found no release', $click() );
		$set_product( array( 'repo' => '' ) ); $forget();
		$says( 'no repo filled in', 'has not set where', $click() );
		$set_product( array( 'repo' => 'acme/notebook', 'unlicensed' => 'nothing' ) ); $forget();
		$says( 'only sites with a license hear about new versions', 'only to sites with a license', $click() );
		$older = true; $forget();
		$says( 'a store before 1.4.11 that names no version', 'did not name any version', $click() );
		$older = false;
		$p = get_option( 'cls_products' ); unset( $p['notebook'] ); update_option( 'cls_products', $p ); $forget();
		$says( 'the store does not have the product', 'has no product with the ID "notebook"', $click() );
		update_option( 'cls_products', $saved ); $forget();
		add_filter( 'http_response', function ( $r, $a, $url ) use ( $domain ) { if ( false !== strpos( $url, '/cielo-licenses/v1/update' ) ) { $r['body'] = wp_json_encode( CLS_Signing::sign( array( 'status' => 'rate_limited' ), 'update', $domain, 'notebook' ) ); } return $r; }, 20, 3 );
		$says( 'a busy store', 'license server is busy', $click() );
		file_put_contents( $file, $code ); $forget();
		break;
	case 'unlicensed':
		$saved = get_option( 'notebook_license' );
		delete_option( 'cls_test_bad_sha' );
		$set_product( array( 'updates_from' => 'github' ) ); $no_cache();
		ok( 'no license, "Nothing": no update entry', null === $item() );
		$set_product( array( 'unlicensed' => 'notify' ) ); $no_cache();
		$u = $item();
		ok( 'no license, "See new versions": the update shows with no download', $u && '1.1.0' === $u->new_version && '' === $u->package, $u );
		$r = $c->download_package( false, 'stale', null, array( 'plugin' => 'acme-widgets/acme-widgets.php' ) );
		ok( 'no license, "See new versions": a download is refused', is_wp_error( $r ), $r );
		$set_product( array( 'unlicensed' => 'update' ) ); $no_cache();
		$u = $item();
		$file = $c->download_package( false, 'stale', null, array( 'plugin' => 'acme-widgets/acme-widgets.php' ) );
		ok( 'no license, "Can update": GitHub\'s 2.0.0 is offered and downloads', $u && '2.0.0' === $u->new_version && '' !== $u->package && is_string( $file ), array( $u, $file ) );
		ok( 'no license: the answers change nothing saved on the site', get_option( 'notebook_license' ) === $saved );
		ok( 'no license, "Can update": the box says updates come without a license', false !== strpos( $c->status_text( '' ), 'gets updates without one' ), $c->status_text( '' ) );
		$set_product( array( 'unlicensed' => 'notify' ) ); $no_cache(); $item();
		ok( 'no license, "See new versions": the box says a license brings updates', false !== strpos( $c->status_text( '' ), 'a license brings updates' ), $c->status_text( '' ) );
		$set_product( array( 'unlicensed' => 'nothing', 'updates_from' => 'server', 'updates_url' => '' ) ); $no_cache();
		break;
	case 'offers':
		// The License box follows the store's signed offers, not the plugin's settings.
		$saved_products = get_option( 'cls_products' ); $saved_license = get_option( 'notebook_license' );
		delete_option( 'notebook_license' ); // A site with no license at all.
		$set_product( array( 'free_from' => gmdate( 'Y-m-d', time() - DAY_IN_SECONDS ), 'free_until' => gmdate( 'Y-m-d', time() + DAY_IN_SECONDS ), 'buy_url' => '', 'unlicensed' => 'nothing' ) );
		delete_option( 'notebook_license_offers' ); $no_cache();
		$o = $c->offers();
		ok( 'offers: before any answer the plugin\'s own settings are used', $o['free'] && ! $o['buy'] && '' === $o['unlicensed'], $o );
		ok( 'features: a plugin that has never heard from the store works fully without a license', $c->features_unlocked() && $c->features_unlocked( 'addons' ) );
		$set_product( array( 'features' => 'licensed' ) ); $item();
		ok( 'features: once the store says Need a license, licensed features stay off without one', ! $c->features_unlocked() && 'licensed' === $c->offers()['features'], $c->offers() );
		$set_product( array( 'features' => 'full' ) ); $no_cache(); $item();
		ok( 'features: back to Work fully, they run again', $c->features_unlocked(), $c->offers() );
		$item();
		$o = $c->offers();
		ok( 'offers: a keyless answer brings the store\'s offers (free window open, Nothing for sites without a license)', $o['free'] && ! $o['buy'] && 'nothing' === $o['unlicensed'] && '' === $o['buy_url'], $o );
		$set_product( array( 'free_until' => gmdate( 'Y-m-d', time() - DAY_IN_SECONDS ), 'unlicensed' => 'update', 'buy_url' => 'https://store.example.com/notebook/', 'updates_from' => 'github' ) ); $no_cache(); $item();
		$o = $c->offers();
		ok( 'offers: closing the free window and adding a Buy page changes the box with no plugin release', ! $o['free'] && 'update' === $o['unlicensed'] && 'https://store.example.com/notebook/' === $o['buy_url'], $o );
		wp_set_current_user( 1 ); ob_start(); $c->render_box(); $box = ob_get_clean();
		ok( 'offers: the box has no Get license button, a Buy a license link to the store, and says a license is optional', false === strpos( $box, 'value="get_free"' ) && false !== strpos( $box, 'href="https://store.example.com/notebook/"' ) && false !== strpos( $box, 'a license is optional' ), $box );
		$r = $c->request( 'update', array( 'key' => '', 'email' => '' ) );
		ok( 'offers: the answer carries both signatures, and both check out', ! is_wp_error( $r ) && $c->signed( 'update', $r ) && $c->signed( 'update', $r, 2 ), $r );
		ok( 'offers: changed offers fail the second signature but not the first (older clients never read them)', $c->signed( 'update', array_merge( $r, array( 'offers' => 'free' ) ) ) && ! $c->signed( 'update', array_merge( $r, array( 'offers' => 'free' ) ), 2 ) && ! $c->signed( 'update', array_merge( $r, array( 'buy_url' => 'https://evil.example.com/' ) ), 2 ), '' );
		$before = get_option( 'notebook_license_offers' );
		add_filter( 'pre_http_request', $forge = function ( $pre, $args, $url ) {
			if ( false === strpos( $url, 'localhost:8098/wp-json/cielo-licenses/v1/update' ) ) { return $pre; }
			remove_all_filters( 'pre_http_request' );
			$real = wp_remote_post( $url, $args );
			$data = json_decode( wp_remote_retrieve_body( $real ), true );
			$data['offers'] = 'free'; // Changed on the way: the second signature no longer fits.
			return array( 'headers' => array(), 'body' => wp_json_encode( $data ), 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => null );
		}, 5, 3 );
		$c->request( 'update', array( 'key' => '', 'email' => '' ) );
		ok( 'offers: offers whose second signature fails are not kept', get_option( 'notebook_license_offers' ) === $before, get_option( 'notebook_license_offers' ) );
		update_option( 'cls_products', $saved_products ); update_option( 'notebook_license', $saved_license, false ); delete_option( 'notebook_license_offers' ); $no_cache();
		break;
	case 'local-mode':
		// A local site (local.test on 127.0.0.1) that has never reached the store.
		$_SERVER['SERVER_ADDR'] = '127.0.0.1';
		$saved = get_option( 'notebook_license' ); $saved_offers = get_option( 'notebook_license_offers' );
		delete_option( 'notebook_license' ); delete_option( 'notebook_license_offers' ); delete_option( 'notebook_license_reach' ); $no_cache();
		$dead = function () { return array( 'http://127.0.0.1:9/wp-json/cielo-licenses/v1/' ); };
		ok( 'local: a local domain on a loopback address is a local site', $c->is_local_site() );
		ok( 'local: not in local mode before any call has failed', '' === $c->local_mode() );
		add_filter( 'notebook_license_servers', $dead );
		ok( 'local: the store cannot be reached', null === $c->check( true ) );
		ok( 'local: a local site that never reached the store is in local mode, "full" by default', 'full' === $c->local_mode() && $c->features_unlocked() && $c->features_unlocked( 'addons' ), $c->local_mode() );
		wp_set_current_user( 1 ); ob_start(); $c->render_box(); $box = ob_get_clean();
		ok( 'local: the box says Local mode, with no warning', false !== strpos( $box, 'Local mode: this site has a local address' ) && false === strpos( $box, 'notice-warning' ), $box );
		$free = new Acme_License_Client( array( 'servers' => array( 'http://127.0.0.1:9/wp-json/cielo-licenses/v1/' ), 'public_keys' => array( 'x' => 'y' ), 'product' => 'notebook', 'file' => WP_PLUGIN_DIR . '/acme-widgets/acme-widgets.php', 'local_mode' => 'free' ) );
		ok( 'local: a plugin set to local_mode "free" keeps licensed features off in local mode', 'free' === $free->local_mode() && ! $free->features_unlocked(), $free->local_mode() );
		$home = function ( $url ) { return $GLOBALS['cls_test_home']; };
		add_filter( 'home_url', $home, 20 );
		$GLOBALS['cls_test_home'] = 'https://shop.example.net';
		ok( 'local: a public domain is never local, even on a private address', ! $c->is_local_site() && '' === $c->local_mode() );
		$GLOBALS['cls_test_home'] = 'http://192.168.1.20';
		ok( 'local: a private IP address as the site address is local', $c->is_local_site() );
		$GLOBALS['cls_test_home'] = 'http://8.8.8.8';
		ok( 'local: a public IP address is not', ! $c->is_local_site() );
		$_SERVER['SERVER_ADDR'] = '203.0.113.9'; $GLOBALS['cls_test_home'] = 'https://wp.local';
		ok( 'local: a local name on a public address is not', ! $c->is_local_site() );
		$_SERVER['SERVER_ADDR'] = '127.0.0.1';
		remove_filter( 'home_url', $home, 20 );
		remove_filter( 'notebook_license_servers', $dead );
		$r = $c->check( true );
		ok( 'local: the first signed answer ends local mode', is_array( $r ) && '' === $c->local_mode(), $r );
		add_filter( 'notebook_license_servers', $dead ); $no_cache();
		$c->check( true );
		ok( 'local: once the store has answered, an outage never brings local mode back', '' === $c->local_mode() );
		remove_filter( 'notebook_license_servers', $dead );
		update_option( 'notebook_license', $saved, false ); $saved_offers ? update_option( 'notebook_license_offers', $saved_offers, false ) : delete_option( 'notebook_license_offers' ); delete_option( 'notebook_license_reach' ); $no_cache();
		break;
	case 'terms':
		// The product's terms (third signature): trial, after the end, usage terms; and a site that never reached the store.
		$saved_products = get_option( 'cls_products' );
		$kept_options   = array();
		foreach ( array( '', '_offers', '_terms', '_moves', '_reach' ) as $o ) { $kept_options[ 'notebook_license' . $o ] = get_option( 'notebook_license' . $o ); delete_option( 'notebook_license' . $o ); }
		$no_cache();
		$dead = function () { return array( 'http://127.0.0.1:9/wp-json/cielo-licenses/v1/' ); };
		$wait = function () { return (int) get_option( '_transient_timeout_cls_client_anon_' . md5( 'notebook_license' ) ) - time(); };
		$first_try = function ( $ago ) { update_option( 'notebook_license_reach', array( 'heard' => 0, 'failed' => time() - $ago ) ); };
		add_filter( 'notebook_license_servers', $dead );
		ok( 'terms: a new install works fully before any answer', 'new' === $c->state() && $c->features_unlocked() );
		$c->check( true ); $a = $wait();
		$first_try( HOUR_IN_SECONDS + 60 ); $c->check( true ); $b = $wait();
		$first_try( 7 * HOUR_IN_SECONDS ); $c->check( true ); $d = $wait();
		ok( 'terms: a site that never reached the store asks again after 1 hour, at 6 hours, then every 12', abs( $a - HOUR_IN_SECONDS ) < 5 && abs( $b - 5 * HOUR_IN_SECONDS + 60 ) < 5 && abs( $d - 12 * HOUR_IN_SECONDS ) < 5, array( $a, $b, $d ) );
		$strict = new Acme_License_Client( array( 'servers' => array(), 'public_keys' => array( 'x' => 'y' ), 'product' => 'notebook', 'file' => WP_PLUGIN_DIR . '/acme-widgets/acme-widgets.php', 'features' => 'licensed' ) );
		$first_try( 6 * DAY_IN_SECONDS );
		ok( 'terms: fully for its first 7 days', $c->features_unlocked() && $strict->features_unlocked() );
		$first_try( 8 * DAY_IN_SECONDS );
		ok( 'terms: after them as the plugin\'s file says: full by default, or as without a license', 'unreached' === $strict->state() && $c->features_unlocked() && ! $strict->features_unlocked(), $strict->state() );
		remove_filter( 'notebook_license_servers', $dead );
		$set_product( array( 'features' => 'licensed', 'trial_days' => 10, 'ended' => 'same', 'free_features' => 'export-pdf', 'usage_terms' => "One license, <i>one</i> site.\nSecond line." ) );
		$c->check( true );
		ok( 'terms: the first answer brings the trial, and everything works', 'trial' === $c->state() && $strict->features_unlocked() && abs( $c->trial_ends() - time() - 10 * DAY_IN_SECONDS ) < 60, get_option( 'notebook_license_terms' ) );
		wp_set_current_user( 1 ); ob_start(); $c->render_box(); $box = ob_get_clean();
		ok( 'terms: the box shows the days left and the usage terms', false !== strpos( $box, 'Free trial: 10 days left' ) && false !== strpos( $box, "One license, one site.<br />\nSecond line." ), $box );
		$r = $c->request( 'update', array( 'key' => '', 'email' => '' ) );
		ok( 'terms: changed terms fail the third signature, not the second', $c->signed( 'update', $r, 3 ) && ! $c->signed( 'update', array_merge( $r, array( 'terms' => '{"features":"full"}' ) ), 3 ) && $c->signed( 'update', array_merge( $r, array( 'terms' => '{"features":"full"}' ) ), 2 ) );
		$kept = get_option( 'notebook_license_terms' );
		$c->take_update( array_merge( $r, array( 'terms' => '{"features":"licensed","ended":"full"}' ) ) );
		ok( 'terms: and are not kept', get_option( 'notebook_license_terms' ) === $kept, get_option( 'notebook_license_terms' ) );
		sleep( 1 );
		$over = array( 'trial_ends' => time() - 5 ) + $kept; update_option( 'notebook_license_terms', $over );
		ok( 'terms: the trial ends on this site by itself, without an answer', 'trial_ended' === $c->state() && ! $c->features_unlocked() && @$c->allowed( 'export-pdf' ) && false !== strpos( $c->status_text( '' ), 'free trial has ended' ), array( $c->state(), $c->status_text( '' ) ) );
		update_option( 'notebook_license_terms', array( 'ts' => time() + 60 ) + $over );
		$c->check( true );
		ok( 'terms: an answer signed before the terms kept does not replace them', 'trial_ended' === $c->state(), get_option( 'notebook_license_terms' ) );
		// Grace days after a license ended.
		$was  = get_option( 'notebook_license' );
		$late = function ( $days, $grace ) use ( $was, $over, $c ) {
			update_option( 'notebook_license', array( 'key' => 'CIELO-OLD', 'status' => 'expired', 'expires' => gmdate( 'Y-m-d', time() - $days * DAY_IN_SECONDS ), 'site' => $c->site(), 'includes' => array( 'updates' ) ) + (array) $was );
			update_option( 'notebook_license_terms', array( 'trial_ends' => 0, 'grace' => $grace, 'ended' => 'stop' ) + $over );
		};
		$late( 5, 14 );
		ok( 'grace: premium features keep working after a license ends, and the box says until when', 'grace' === $c->state() && $c->features_unlocked() && ! $c->stopped() && ! $c->features_unlocked( 'addons' ) && false !== strpos( $c->status_text( 'expired' ), 'through ' . gmdate( 'Y-m-d', time() + 9 * DAY_IN_SECONDS ) ), array( $c->state(), $c->status_text( 'expired' ) ) );
		$late( 15, 14 ); $past = $c->state();
		$late( 5, 0 );
		ok( 'grace: not longer, and not without such days', 'ended' === $past && 'ended' === $c->state() && ! $c->features_unlocked(), array( $past, $c->state() ) );
		update_option( 'notebook_license', $was );
		update_option( 'notebook_license_terms', array( 'ended' => 'stop' ) + $over );
		$closed = new Acme_License_Client( array( 'servers' => array(), 'public_keys' => array( 'x' => 'y' ), 'product' => 'notebook', 'file' => WP_PLUGIN_DIR . '/acme-widgets/acme-widgets.php', 'closed_off' => 'The shop page is closed.' ) );
		ob_start(); $closed->stopped_notice(); $c->stopped_notice(); $note = ob_get_clean();
		ok( 'terms: "Stop working" stops only a plugin that says what that means; others turn premium features off', $closed->stopped() && ! $c->stopped() && ! $c->features_unlocked() && 1 === substr_count( $note, 'has stopped on this site' ) && false !== strpos( $note, 'The shop page is closed.' ), $note );
		$c->deactivate();
		ok( 'terms: deactivating a license keeps them', is_array( get_option( 'notebook_license_terms' ) ) && 'new' !== $c->state(), $c->state() );
		// The store closes, and moves.
		$close = function ( $at, $state ) use ( $over ) { update_option( 'notebook_license_terms', array( 'trial_ends' => 0, 'closing' => array( 'at' => $at, 'state' => $state, 'text' => 'Thank you all.' ) ) + $over ); };
		$box = function () use ( $c ) { ob_start(); $c->render_box(); return ob_get_clean(); };
		$close( time() + 20 * DAY_IN_SECONDS, 'unusable' );
		$b = $box();
		ok( 'closing: the box says when, what happens and the store\'s message', false !== strpos( $b, 'closes for Acme Widgets on ' . wp_date( 'Y-m-d', time() + 20 * DAY_IN_SECONDS ) ) && false !== strpos( $b, 'without its premium features' ) && false !== strpos( $b, 'Thank you all.' ), $b );
		// Plans on sale, and the account page.
		$plans = array( array( 'id' => 'yearly', 'name' => 'Yearly', 'price' => '$20.00 for 1 year', 'sites' => 1, 'includes' => array( 'updates' ) ), array( 'id' => 'big', 'name' => '<b>Big</b>', 'price' => '$99.00 once', 'sites' => 0, 'includes' => array() ), array( 'id' => array() ) );
		$sell  = function ( $t ) use ( $plans ) { return array( 'plans' => $plans, 'account' => 'https://shop.example.com/my-licenses/' ) + $t; };
		$woo   = function ( $o ) { $o['offers'] = 'buy'; return $o; };
		add_filter( 'cls_signed_terms', $sell ); add_filter( 'cls_product_offers', $woo );
		$r = rest_do_request( ( function () use ( $domain ) { $q = new WP_REST_Request( 'POST', '/cielo-licenses/v1/update' ); $q->set_header( 'Content-Type', 'application/json' ); $q->set_body( wp_json_encode( array( 'plugin' => 'notebook', 'domain' => $domain ) ) ); return $q; } )() )->get_data();
		remove_filter( 'cls_signed_terms', $sell ); remove_filter( 'cls_product_offers', $woo );
		update_option( 'notebook_license_terms', array( 'ts' => 1 ) + $kept );
		$c->take_update( $r ); $b = $box();
		ok( 'plans: the box lists what is on sale with its price and a Buy button each', 2 === count( $c->plans() ) && false !== strpos( $b, '$20.00 for 1 year' ) && false !== strpos( $b, 'name="plan" value="big"' ) && false === strpos( $b, '<b>Big</b>' ) && false !== strpos( $b, 'No limit' ) && false === strpos( $b, 'Manage my subscription' ), $b );
		$was = $c->get(); update_option( 'notebook_license', array( 'key' => 'K', 'email' => 'a@example.com', 'status' => 'valid', 'plan' => 'yearly', 'expires' => 'lifetime', 'site' => $domain, 'ok' => time() ) + $was );
		$b = $box();
		ok( 'plans: a paid license links to the account page and offers no Buy', false !== strpos( $b, 'href="https://shop.example.com/my-licenses/"' ) && false !== strpos( $b, 'Manage my subscription' ) && false === strpos( $b, 'name="plan"' ), $b );
		update_option( 'notebook_license', $was );
		$close( time() - 5, 'usable' );
		$b = $box(); $o = $c->offers();
		ok( 'closing: once closed, the box offers nothing but Check now', 'closed' === $c->state() && $c->features_unlocked( 'addons' ) && false !== strpos( $b, 'No license is needed' ) && false !== strpos( $b, 'value="check"' ) && false === strpos( $b, 'license_key' ) && ! $o['free'] && ! $o['buy'] && '' === $o['buy_url'], $b );
		add_filter( 'notebook_license_servers', $dead ); $no_cache(); $c->check( true );
		ok( 'closing: a closed store is asked again once a week, and no update is offered', abs( $wait() - WEEK_IN_SECONDS ) < 5 && null === $c->latest(), $wait() );
		remove_filter( 'notebook_license_servers', $dead );
		$close( time() - 5, 'unusable' );
		ok( 'closing: unusable stops a plugin that can stop, and turns premium features off elsewhere, free ones too', $closed->stopped() && ! $c->stopped() && ! $c->features_unlocked() && ! @$c->allowed( 'export-pdf' ) );
		$c->check( true );
		ok( 'closing: a new answer from the store opens it again', 'closed' !== $c->state() && null === $c->closing(), $c->state() );
		// Announced by the real server, and followed.
		update_option( 'cls_closing', array( 'closings' => array( '*' => array( 'at' => time() + 40 * DAY_IN_SECONDS, 'state' => 'usable', 'text' => '' ) ), 'move' => array( 'url' => 'https://new.example.com/wp-json/cielo-licenses/v1/', 'at' => time() + 40 * DAY_IN_SECONDS, 'keys' => array() ) ) );
		$c->check( true ); $b = $box();
		ok( 'move: announced in the box, not used yet', false !== strpos( $b, 'moves to new.example.com' ) && 'https://new.example.com/wp-json/cielo-licenses/v1/' !== $c->server_list()[0] && 'usable' === $c->closing()['state'], $c->server_list() );
		$m = get_option( 'notebook_license_moves' ); $m[0]['at'] = time() - 5; update_option( 'notebook_license_moves', $m );
		ok( 'move: from that day the new address comes first, the old one after it', 'https://new.example.com/wp-json/cielo-licenses/v1/' === $c->server_list()[0] && count( $c->server_list() ) > 1, $c->server_list() );
		update_option( 'cls_closing', array( 'closings' => array(), 'move' => null ) );
		sleep( 1 ); $c->check( true );
		ok( 'move: an answer that no longer names it does not undo a finished move', 1 === count( get_option( 'notebook_license_moves' ) ) && null === $c->closing(), get_option( 'notebook_license_moves' ) );
		delete_option( 'cls_closing' );
		// A backup server, named in the signed terms.
		$spare = 'https://spare.example.com/wp-json/cielo-licenses/v1/';
		update_option( 'cls_nodes', array( 'spare' => array( 'name' => 'Spare', 'role' => 'backup', 'status' => 'active', 'listed' => true, 'url' => $spare ) ) );
		$GLOBALS['wpdb']->insert( CLS_Nodes::table(), array( 'node' => 'spare', 'request' => 'first-copy', 'action' => 'copy', 'at' => time(), 'result' => 'ok' ) );
		update_option( 'notebook_license_moves', array() );
		sleep( 1 ); $c->check( true );
		ok( 'backup: the signed address comes first, the plugin\'s own stay, no plain http', array( $spare, 'http://127.0.0.1:9/wp-json/cielo-licenses/v1/', 'http://localhost:8098/wp-json/cielo-licenses/v1/' ) === $c->server_list(), $c->server_list() );
		delete_option( 'cls_nodes' ); sleep( 1 ); $c->check( true );
		ok( 'backup: no longer named, back to the plugin\'s own', ! in_array( 'https://spare.example.com/wp-json/cielo-licenses/v1/', $c->server_list(), true ), $c->server_list() );
		update_option( 'cls_products', $saved_products );
		foreach ( $kept_options as $o => $value ) { false === $value ? delete_option( $o ) : update_option( $o, $value, false ); }
		$no_cache();
		break;
	case 'rehearsal':
		// The guide's "Rehearse selling a free plugin", played by three sites: here before, here before with a license, and new.
		$saved_products = get_option( 'cls_products' );
		$options = array( '', '_offers', '_terms', '_moves', '_reach' );
		$home    = function () { return $GLOBALS['cls_site']; };
		add_filter( 'home_url', $home, 20 );
		$sites   = array();
		$as      = function ( $site ) use ( &$sites, $options, $no_cache ) { // This plugin's options become that site's.
			if ( isset( $GLOBALS['cls_site'] ) ) { foreach ( $options as $o ) { $sites[ $GLOBALS['cls_site'] ][ $o ] = get_option( 'notebook_license' . $o ); } }
			$GLOBALS['cls_site'] = 'https://' . $site;
			foreach ( $options as $o ) { $v = isset( $sites[ $GLOBALS['cls_site'] ][ $o ] ) ? $sites[ $GLOBALS['cls_site'] ][ $o ] : false; false === $v ? delete_option( 'notebook_license' . $o ) : update_option( 'notebook_license' . $o, $v, false ); }
			$no_cache();
		};
		$box     = function () use ( $c ) { ob_start(); $c->render_box(); return ob_get_clean(); };
		wp_set_current_user( 1 );
		$before  = array(); foreach ( $options as $o ) { $before[ $o ] = get_option( 'notebook_license' . $o ); }
		$set_product( array( 'features' => 'full', 'unlicensed' => 'update' ) );
		$as( 'a.example.net' ); $c->check( true );
		$as( 'b.example.net' );
		$free = cls_create_license( array( 'plugin' => 'notebook', 'email' => 'b@example.com', 'kind' => 'free', 'max_domains' => 1, 'expires' => gmdate( 'Y-m-d', time() + 90 * DAY_IN_SECONDS ) ) );
		$c->activate( 'b@example.com', cls_license( $free )['key'] );
		sleep( 2 );
		CLS_Product_Terms::plan( 'notebook', 'new' ); $set_product( array( 'features' => 'licensed', 'unlicensed' => 'nothing' ) );
		sleep( 1 );
		$as( 'a.example.net' ); $c->check( true );
		ok( 'rehearsal: a site from before keeps every feature and its updates', $c->features_unlocked() && ! $c->is_active() && 'update' === $c->offers()['unlicensed'], array( $c->state(), $c->offers() ) );
		$as( 'b.example.net' ); $c->check( true );
		ok( 'rehearsal: a free license from before still counts', $c->is_active() && $c->features_unlocked() );
		update_post_meta( $free, '_license_expires', gmdate( 'Y-m-d', time() - 2 * DAY_IN_SECONDS ) ); sleep( 1 ); $c->check( true );
		ok( 'rehearsal: and when it has ended, that site keeps its features', ! $c->is_active() && $c->features_unlocked(), array( $c->state(), get_option( 'notebook_license_terms' ) ) );
		$as( 'c.example.net' ); $c->check( true );
		ok( 'rehearsal: a new site has premium features off, and is not stopped', ! $c->features_unlocked() && ! $c->stopped() && 'nothing' === $c->offers()['unlicensed'], array( $c->state(), $c->offers() ) );
		$paid = cls_create_license( array( 'plugin' => 'notebook', 'email' => 'c@example.com', 'kind' => 'paid', 'max_domains' => 1 ) );
		$c->activate( 'c@example.com', cls_license( $paid )['key'] );
		ok( 'rehearsal: with a paid license they are on', $c->is_active() && $c->features_unlocked() );
		update_post_meta( $paid, '_license_status', 'revoked' ); sleep( 1 ); $c->check( true );
		ok( 'rehearsal: refunded, they are off again', ! $c->features_unlocked(), $c->state() );
		$set_product( array( 'features' => 'full', 'unlicensed' => 'update' ) ); sleep( 1 ); $c->check( true );
		ok( 'rehearsal: undone for every site, the new one has everything', $c->features_unlocked(), get_option( 'notebook_license_terms' ) );
		$as( 'a.example.net' );
		remove_filter( 'home_url', $home, 20 );
		update_option( 'cls_products', $saved_products );
		foreach ( $before as $o => $value ) { false === $value ? delete_option( 'notebook_license' . $o ) : update_option( 'notebook_license' . $o, $value, false ); }
		$no_cache();
		break;
	case 'library':
		// The store's library: the signed list, installing, updates, and after the license.
		$saved_products = get_option( 'cls_products' );
		$kept_options   = array();
		foreach ( array( '', '_offers', '_terms', '_moves', '_reach' ) as $o ) { $kept_options[ 'notebook_license' . $o ] = get_option( 'notebook_license' . $o ); delete_option( 'notebook_license' . $o ); }
		$no_cache(); wp_set_current_user( 1 );
		$file = tempnam( sys_get_temp_dir(), 'lib' );
		$put  = function ( $slug, $version, $kind, $text, $needs = '' ) use ( $file ) { file_put_contents( $file, $text ); return CLS_Library::add( array( 'plugin' => 'notebook', 'kind' => $kind, 'slug' => $slug, 'version' => $version, 'title' => ucfirst( $slug ), 'needs' => $needs ), $file ); };
		$ids  = array( $put( 'pack', '1.0', 'template', '{"pages":["one"]}' ), $put( 'later', '1.0', 'content', '{"a":1}', '9.0' ) );
		$zip  = new_zip( 'acme-extra/acme-extra.php', "<?php\n/**\n * Plugin Name: Acme Extra\n * Version: 1.0\n */\n" );
		$ids[] = $put( 'extra', '1.0', 'addon', $zip );
		$id  = cls_create_license( array( 'plugin' => 'notebook', 'email' => 'lib@example.com' ) );
		update_post_meta( $id, '_license_includes', array( 'updates', 'templates', 'addons' ) );
		$c->check( true ); $c->checkin();
		ok( 'library: nothing without a license', array() === $c->catalog(), $c->catalog() );
		$r = $c->activate( 'lib@example.com', cls_license( $id )['key'] ); $c->checkin();
		$list = $c->catalog();
		ok( 'library: the regular check brings the list of what the plan includes', ! is_wp_error( $r ) && array( 'extra', 'later', 'pack' ) === array_keys( $list ) && 'template' === $list['pack']['kind'] && ! $list['later']['fits'] && $list['pack']['fits'], $list );
		$calls = 0; $count = function ( $pre, $args, $url ) use ( &$calls ) { $calls += false !== strpos( $url, '/catalog' ) ? 1 : 0; return $pre; };
		add_filter( 'pre_http_request', $count, 10, 3 ); $c->checkin();
		ok( 'library: and asks again only when something changed', 0 === $calls, $calls );
		$r = $c->install_item( 'pack' );
		ok( 'library: a template is kept as data', ! is_wp_error( $r ) && array( 'pages' => array( 'one' ) ) === $c->item_data( 'pack' ) && '1.0' === $c->catalog()['pack']['installed'], $r );
		$r = $c->install_item( 'later' );
		ok( 'library: an item for a newer plugin version is refused', is_wp_error( $r ) && false !== strpos( $r->get_error_message(), '9.0' ), $r );
		$r = $c->install_item( 'extra' );
		ok( 'library: an add-on is installed as a plugin, not turned on', ! is_wp_error( $r ) && 'acme-extra/acme-extra.php' === $r['plugin'] && file_exists( WP_PLUGIN_DIR . '/acme-extra/acme-extra.php' ) && ! is_plugin_active( 'acme-extra/acme-extra.php' ), $r );
		ob_start(); $c->render_box(); $box = ob_get_clean();
		ok( 'library: the box lists them', false !== strpos( $box, 'Included with your license' ) && false !== strpos( $box, 'turn it on under Plugins' ) && false !== strpos( $box, 'Needs Acme Widgets 9.0' ), $box );
		$ids[] = $put( 'pack', '1.1', 'template', '{"pages":["one","two"]}' );
		$no_cache(); $c->check( true ); $c->checkin();
		ok( 'library: a new version is offered', $c->catalog()['pack']['update'] && 2 === $calls, array( $calls, $c->catalog() ) );
		$swap = function ( $pre, $args, $url ) { if ( false === strpos( $url, '/item' ) || empty( $args['filename'] ) ) { return $pre; } file_put_contents( $args['filename'], '{"pages":["evil"]}' ); return array( 'response' => array( 'code' => 200 ), 'headers' => array(), 'body' => '', 'cookies' => array(), 'filename' => $args['filename'] ); };
		add_filter( 'pre_http_request', $swap, 10, 3 ); $r = $c->install_item( 'pack' ); remove_filter( 'pre_http_request', $swap, 10 );
		ok( 'library: a file that is not the one announced is refused', is_wp_error( $r ) && 'license_item_mismatch' === $r->get_error_code() && array( 'one' ) === $c->item_data( 'pack' )['pages'], $r );
		$lie = function ( $answer, $args, $url ) { if ( false === strpos( $url, '/catalog' ) ) { return $answer; } $b = json_decode( $answer['body'], true ); $b['items'] = str_replace( '1.1', '6.6', (string) ( isset( $b['items'] ) ? $b['items'] : '' ) ); $answer['body'] = wp_json_encode( $b ); return $answer; };
		add_filter( 'http_response', $lie, 10, 3 ); $l = $c->catalog( true ); remove_filter( 'http_response', $lie, 10 );
		ok( 'library: a changed list is not used', '1.1' === $l['pack']['version'], $l );
		$r = $c->install_item( 'pack' );
		ok( 'library: the new version replaces the old one', ! is_wp_error( $r ) && array( 'one', 'two' ) === $c->item_data( 'pack' )['pages'] && ! $c->catalog()['pack']['update'], $r );
		update_post_meta( $id, '_license_expires', gmdate( 'Y-m-d', time() - 3 * DAY_IN_SECONDS ) );
		$no_cache(); $c->check( true ); $c->checkin(); $r = $c->install_item( 'pack' );
		ok( 'library: after the license ends nothing new comes, and what is here stays', array() === $c->catalog() && is_wp_error( $r ) && array( 'one', 'two' ) === $c->item_data( 'pack' )['pages'], array( $c->catalog(), $r ) );
		ok( 'library: a template can be removed here', $c->remove_item( 'pack' ) && null === $c->item_data( 'pack' ) && ! $c->remove_item( 'extra' ), $c->installed_items() );
		remove_filter( 'pre_http_request', $count, 10 );
		foreach ( $ids as $i ) { CLS_Library::delete( $i ); }
		$s = get_option( 'cls_products' ); $s['extra-pro'] = array( 'name' => 'Extra Pro', 'repo' => '', 'addon_of' => 'notebook', 'buy_url' => 'https://shop.example.com/extra-pro/' ); update_option( 'cls_products', $s );
		$no_cache(); $c->check( true ); $c->checkin(); ob_start(); $c->render_box(); $box = ob_get_clean();
		ok( 'library: add-on products of their own are listed with their Buy page', 1 === count( $c->addons() ) && false !== strpos( $box, 'href="https://shop.example.com/extra-pro/"' ) && false === get_option( 'notebook_license_items' ), $c->addons() );
		delete_plugins( array( 'acme-extra/acme-extra.php' ) ); wp_delete_post( $id, true ); wp_delete_file( $file );
		update_option( 'cls_products', $saved_products );
		foreach ( $kept_options as $o => $value ) { false === $value ? delete_option( $o ) : update_option( $o, $value, false ); }
		foreach ( array( '_items', '_library' ) as $o ) { delete_option( 'notebook_license' . $o ); }
		$no_cache();
		break;
	case 'report':
		delete_option( 'cielo_license_report' ); $no_cache();
		$r = $c->report();
		ok( 'report: the full report by default, with WordPress, PHP, theme and active plugins', 'full' === $r['level'] && get_bloginfo( 'version' ) === $r['wp'] && PHP_VERSION === $r['php'] && true === $r['active'] && isset( $r['env']['theme']['name'], $r['env']['plugins']['acme-widgets/acme-widgets.php'] ), $r );
		ok( 'report: no names, emails, users or paths in it', false === strpos( wp_json_encode( $r ), get_option( 'admin_email' ) ) && false === strpos( wp_json_encode( $r ), ABSPATH ) && false === strpos( wp_json_encode( $r ), get_bloginfo( 'name' ) ), $r );
		$c->check( true );
		$rep = cls_reports( 1, 'report.example.net' );
		ok( 'report: sent with the update check and kept by the store', $rep && 'full' === $rep[0]['level'] && isset( $rep[0]['products']['notebook'] ) && ! empty( $rep[0]['env']['plugins'] ), $rep );
		wp_set_current_user( 1 ); ob_start(); $c->render_box(); $box = ob_get_clean();
		ok( 'report: the box explains the report and offers "Send only the minimum", unticked', false !== strpos( $box, 'System report' ) && false !== strpos( $box, 'Send only the minimum' ) && false === strpos( $box, 'name="report_minimum" value="1"  checked' ) && false === strpos( $box, "checked='checked'" ), $box );
		update_option( 'cielo_license_report', 'minimum' ); $no_cache();
		$r = $c->report();
		ok( 'report: "Send only the minimum" sends only the level, versions and the plugin\'s state', 'minimum' === $r['level'] && ! isset( $r['env'] ) && isset( $r['wp'], $r['php'], $r['active'], $r['licensed'] ), $r );
		$c->check( true );
		$rep = cls_reports( 1, 'report.example.net' );
		ok( 'report: the store then keeps only the minimum for the site', $rep && 'minimum' === $rep[0]['level'] && ! $rep[0]['env'], $rep );
		ob_start(); $c->render_box(); $box = ob_get_clean();
		ok( 'report: the box shows the choice ticked', false !== strpos( $box, "checked='checked'" ), $box );
		delete_option( 'cielo_license_report' );
		break;
	case 'grace':
		$l = $c->get(); $l['ok'] = time() - 31 * DAY_IN_SECONDS; update_option( 'notebook_license', $l, false );
		wp_set_current_user( 1 ); ob_start(); $c->render_box(); $box = ob_get_clean();
		ok( 'client: notice after 30 days without a good answer, still active', false !== strpos( $box, 'more than 30 days' ) && $c->is_active(), $box );
		break;
	case 'copy':
		ok( 'client: a copy on another domain is not licensed', ! $c->is_active() );
		$r = $c->check( true );
		ok( 'client: a copy asks only as a site without a license (no key sent)', is_array( $r ) && 'no_license' === $r['status'] && '' === $r['package'], $r );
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
	case 'signed-setup':
		// A release key for the plugin (public part read by the plugin at start-up).
		$pair = sodium_crypto_sign_keypair();
		$pub  = sodium_crypto_sign_publickey( $pair );
		update_option( 'clt_release_keys', array( substr( hash( 'sha256', $pub ), 0, 16 ) => base64_encode( $pub ) ) );
		update_option( 'clt_release_secret', base64_encode( sodium_crypto_sign_secretkey( $pair ) ) );
		ok( 'signed: release key made', true );
		break;
	case 'signed':
		// GitHub releases with (or without) a "<zip>.sig" asset, signed with the plugin's
		// release key or another one, and the store's "Release signatures" setting.
		$saved_products = get_option( 'cls_products' ); // Put back at the end, for the next steps.
		$secret = base64_decode( get_option( 'clt_release_secret' ) );
		$sign   = function ( $version, $bytes, $secret ) {
			$pub = sodium_crypto_sign_publickey_from_secretkey( $secret );
			$msg = implode( "\n", array( 'cls-release-v1', 'notebook', $version, hash( 'sha256', $bytes ) ) );
			return array( 'v' => 1, 'alg' => 'ed25519', 'kid' => substr( hash( 'sha256', $pub ), 0, 16 ), 'sig' => base64_encode( sodium_crypto_sign_detached( $msg, $secret ) ) );
		};
		$GLOBALS['clt_sig'] = null;
		add_filter( 'pre_http_request', function ( $pre, $args, $url ) {
			if ( 'https://api.github.com/repos/acme/notebook/releases?per_page=30' === $url ) {
				$assets = array( array( 'name' => 'notebook.zip', 'browser_download_url' => 'https://github.com/acme/notebook/releases/download/v2.0.0/notebook.zip', 'digest' => 'sha256:' . hash( 'sha256', 'zip-bytes' ) ) );
				if ( null !== $GLOBALS['clt_sig'] ) {
					$assets[] = array( 'name' => 'notebook.zip.sig', 'browser_download_url' => 'https://github.com/acme/notebook/releases/download/v2.0.0/notebook.zip.sig' );
				}
				return array( 'headers' => array(), 'body' => wp_json_encode( array( array( 'tag_name' => 'v2.0.0', 'draft' => false, 'prerelease' => false, 'assets' => $assets ) ) ), 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => null );
			}
			if ( 'https://github.com/acme/notebook/releases/download/v2.0.0/notebook.zip.sig' === $url ) {
				return array( 'headers' => array(), 'body' => wp_json_encode( $GLOBALS['clt_sig'] ), 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => null );
			}
			if ( 'https://dl.example.com/notebook/latest.json' === $url && null !== $GLOBALS['clt_sig'] ) {
				return array( 'headers' => array(), 'body' => wp_json_encode( array( 'version' => '2.2.0', 'package' => 'https://dl.example.com/notebook/notebook-2.2.0.zip', 'sha256' => hash( 'sha256', 'zip-bytes' ), 'signature' => $GLOBALS['clt_sig'] ) ), 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => null );
			}
			return $pre;
		}, 20, 3 ); // After the test site's own answers, so these win.
		$get = function () use ( $c, $item, $no_cache ) {
			$no_cache();
			$item();
			return $c->download_package( false, 'stale', null, array( 'plugin' => 'acme-widgets/acme-widgets.php' ) );
		};
		$set_product( array( 'updates_from' => 'github', 'repo' => 'acme/notebook', 'betas' => 'off', 'signed' => 'off', 'unlicensed' => 'update' ) );
		$c->activate( 'pat@example.com', $key );

		$GLOBALS['clt_sig'] = $sign( '2.0.0', 'zip-bytes', $secret );
		$r = $get();
		ok( 'signed: a release signed with the plugin\'s release key installs', is_string( $r ) && 'zip-bytes' === file_get_contents( $r ), $r );

		$GLOBALS['clt_sig'] = $sign( '2.0.0', 'evil-bytes', $secret );
		$r = $get();
		ok( 'signed: a signature over other bytes is refused', is_wp_error( $r ) && 'license_package_signature' === $r->get_error_code(), $r );

		$GLOBALS['clt_sig'] = $sign( '2.0.1', 'zip-bytes', $secret );
		$r = $get();
		ok( 'signed: a signature for another version is refused', is_wp_error( $r ) && 'license_package_signature' === $r->get_error_code(), $r );

		$GLOBALS['clt_sig'] = $sign( '2.0.0', 'zip-bytes', sodium_crypto_sign_secretkey( sodium_crypto_sign_keypair() ) );
		$r = $get();
		ok( 'signed: a signature made with another key is refused', is_wp_error( $r ) && 'license_package_signature' === $r->get_error_code(), $r );

		$GLOBALS['clt_sig'] = 'not json';
		$r = $get();
		ok( 'signed: an unreadable .sig is refused', is_wp_error( $r ) && 'license_package_signature' === $r->get_error_code(), $r );

		$GLOBALS['clt_sig'] = null;
		$r = $get();
		ok( 'signed: without "Required", an unsigned release still installs', is_string( $r ) && 'zip-bytes' === file_get_contents( $r ), $r );

		$set_product( array( 'signed' => 'require' ) );
		$no_cache();
		$a = $c->check( true );
		ok( 'signed: "Required" adds #signed to the signed pointer', is_array( $a ) && 'github:acme/notebook#signed' === $a['package'], $a );
		$r = $get();
		ok( 'signed: with "Required", an unsigned release is refused', is_wp_error( $r ) && 'license_package_signature' === $r->get_error_code(), $r );

		$GLOBALS['clt_sig'] = $sign( '2.0.0', 'zip-bytes', $secret );
		$r = $get();
		ok( 'signed: with "Required", a signed release installs', is_string( $r ) && 'zip-bytes' === file_get_contents( $r ), $r );

		// Another host: the signature is in latest.json.
		$GLOBALS['clt_sig'] = $sign( '2.2.0', 'zip-bytes', $secret );
		delete_transient( 'cls_release_' . md5( 'url:https://dl.example.com/notebook/latest.json' ) );
		$set_product( array( 'updates_from' => 'url', 'updates_url' => 'https://dl.example.com/notebook/latest.json' ) );
		$r = $get();
		ok( 'signed: a latest.json "signature" is checked too', is_string( $r ) && 'zip-bytes' === file_get_contents( $r ), $r );

		update_option( 'cls_products', $saved_products );
		delete_transient( 'cls_release_' . md5( 'url:https://dl.example.com/notebook/latest.json' ) );
		delete_option( 'clt_release_keys' ); delete_option( 'clt_release_secret' );
		$no_cache();
		break;
	case 'outage':
		// An update the store allowed installs while the store gives no answer (SDK 1.2.6),
		// with WordPress's own upgrader and its maintenance mode.
		$calm = function () { global $wpdb; $wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '%cls_rl_%'" ); wp_cache_flush(); }; $calm(); // So many calls would meet the store's limits.
		$saved_products = get_option( 'cls_products' ); $plugin = 'acme-widgets/acme-widgets.php'; $path = WP_PLUGIN_DIR . '/' . $plugin; $code = file_get_contents( $path );
		$folder = WP_PLUGIN_DIR . '/acme-widgets/'; $client_file = file_get_contents( $folder . 'class-cielo-license-client.php' );
		$tmp = get_temp_dir() . 'clt-outage/acme-widgets'; wp_mkdir_p( $tmp );
		file_put_contents( $tmp . '/acme-widgets.php', str_replace( 'Version: 1.0.0', 'Version: 2.0.0', $code ) ); file_put_contents( $tmp . '/class-cielo-license-client.php', $client_file );
		require_once ABSPATH . 'wp-admin/includes/class-pclzip.php'; $zip_file = dirname( $tmp ) . '/notebook.zip';
		$z = new PclZip( $zip_file ); $z->create( $tmp, PCLZIP_OPT_REMOVE_PATH, dirname( $tmp ) ); $bytes = file_get_contents( $zip_file );
		$down = false; $served = $bytes; $github = true; $asked = 0;
		add_filter( 'pre_http_request', function ( $pre, $args, $url ) use ( &$down, &$served, &$github, &$asked, $bytes ) {
			$answer = function ( $code, $body ) use ( $args ) { return array( 'headers' => array(), 'body' => $body, 'response' => array( 'code' => $code, 'message' => '' ), 'cookies' => array(), 'filename' => $args['filename'] ); };
			if ( false !== strpos( $url, '/cielo-licenses/v1/' ) && ( 'maintenance' === $down ? file_exists( ABSPATH . '.maintenance' ) : $down ) ) { $asked++; return $answer( 503, '' ); }
			if ( 'https://api.github.com/repos/acme/notebook/releases?per_page=30' === $url ) { return $github ? $answer( 200, wp_json_encode( array( array( 'tag_name' => 'v2.0.0', 'draft' => false, 'prerelease' => false, 'assets' => array( array( 'name' => 'notebook.zip', 'browser_download_url' => 'https://github.com/acme/notebook/releases/download/v2.0.0/notebook.zip', 'digest' => 'sha256:' . hash( 'sha256', $served ) ) ) ) ) ) ) : $answer( 500, '' ); }
			if ( 0 === strpos( $url, 'https://github.com/acme/notebook/releases/download/' ) && ! empty( $args['filename'] ) ) { file_put_contents( $args['filename'], $served ); return $answer( 200, '' ); }
			return $pre;
		}, 20, 3 );
		$pin = function ( $more = array() ) use ( $bytes ) { set_transient( 'cls_release_' . md5( 'acme/notebook' ), $more + array( 'version' => '2.0.0', 'zip' => 'https://github.com/acme/notebook/releases/download/v2.0.0/notebook.zip', 'sha256' => hash( 'sha256', $bytes ), 'pinned' => hash( 'sha256', $bytes ), 'swapped' => false ), HOUR_IN_SECONDS ); };
		$get  = function () use ( $c, $plugin ) { $r = $c->download_package( false, 'stale', null, array( 'plugin' => $plugin ) ); return is_wp_error( $r ) ? $r->get_error_message() : 'file:' . hash_file( 'sha256', $r ); };
		$good = 'file:' . hash( 'sha256', $bytes ); $late = 'The license server did not answer. Please try again later.';
		// The store answers, then goes down; its last answer is all the site has.
		$up   = function () use ( &$down, $c, $no_cache ) { $down = false; $no_cache(); $r = $c->check( true ); $down = true; return $r; };
		$pin(); $set_product( array( 'updates_from' => 'github', 'repo' => 'acme/notebook', 'betas' => 'off', 'signed' => 'off', 'unlicensed' => 'nothing' ) );
		$c->activate( 'pat@example.com', $key );

		$up();
		ok( 'outage: a licensed update still downloads, from the last signed answer', $good === ( $r = $get() ) && $asked > 0, $r );
		$u = $item();
		ok( 'outage: and stays offered after a check that failed', $u && '2.0.0' === $u->new_version && '' !== $u->package, $u );
		$served = 'evil-bytes';
		ok( 'outage: a zip replaced meanwhile is refused: the store\'s pinned checksum still counts', false !== strpos( $r = $get(), 'does not match' ), $r );
		$served = $bytes;
		$l = get_option( 'notebook_license' ); update_option( 'notebook_license', array( 'expires' => '2020-01-01' ) + $l );
		ok( 'outage: a license that has ended since gets no update, and is told so', false !== strpos( $r = $get(), 'This license has ended' ), $r );
		update_option( 'notebook_license', $l );
		$kept = get_transient( 'cls_client_' . md5( 'notebook_license' ) . '_last' );
		set_transient( 'cls_client_' . md5( 'notebook_license' ) . '_last', array( 'updates_end' => '2020-01-01' ) + $kept );
		ok( 'outage: none after the product\'s last day of updates', $late === ( $r = $get() ), $r );
		set_transient( 'cls_client_' . md5( 'notebook_license' ) . '_last', array( 'signature' => array( 'site' => 'other.example.com' ) ) + $kept );
		ok( 'outage: an answer given to another site does not count', $late === ( $r = $get() ), $r );
		update_post_meta( $id, '_license_status', 'revoked' ); $up();
		ok( 'outage: a refusal before the outage stands', false !== strpos( $r = $get(), 'has been turned off' ), $r );
		update_post_meta( $id, '_license_status', 'active' );
		$set_product( array( 'updates_from' => 'server' ) ); $up();
		ok( 'outage: a product whose zips come from the store itself has to wait for it', $late === ( $r = $get() ) && null === $item(), $r );
		$set_product( array( 'updates_from' => 'github' ) ); $up(); $no_cache();
		ok( 'outage: a site the store never answered gets nothing', $late === ( $r = $get() ), $r );

		$down = false; $no_cache(); $github = false;
		ok( 'when GitHub gives no release, the message is about that, not the license server', false !== strpos( $r = $get(), 'could not be found where the store publishes it' ), $r );
		$github = true;

		// The zip was replaced under the same version: the store holds it back and says so.
		$pin( array( 'sha256' => str_repeat( '0', 64 ), 'swapped' => true ) ); $no_cache();
		$r = $get();
		ok( 'held: the customer is told that the store holds the version back, not that the server is down', false !== strpos( $r, 'The store is holding back version 2.0.0: its file was replaced' ), $r );
		$u = $item(); ob_start(); $c->update_message( array(), $u ); $row = ob_get_clean();
		ok( 'held: the Plugins screen says it too, with no download', '' === $u->package && false !== strpos( $row, 'holding back version 2.0.0' ), array( $u, $row ) );
		$down = true;
		ok( 'held: and an outage does not bring the download back', 0 !== strpos( $r = $get(), 'file:' ), $r );
		$set_product( array( 'unlicensed' => 'update' ) ); $down = false; $l = get_option( 'notebook_license' ); delete_option( 'notebook_license' ); $no_cache();
		ok( 'held: a site without a license is told the same', false !== strpos( $r = $get(), 'holding back version 2.0.0' ), $r );
		wp_set_current_user( 1 ); $_GET['cls_updates'] = 'notebook_license:held'; $_GET['cls_version'] = '2.0.0'; ob_start(); $c->updates_notice(); $note = ob_get_clean();
		ok( 'held: Check for updates has words for it', false !== strpos( $note, 'Acme Widgets 2.0.0 is out, but the store is holding it back' ), $note );
		$pin(); $up();
		ok( 'outage: a site without a license still updates when the product lets it', $good === ( $r = $get() ), $r );
		update_option( 'notebook_license', $l );

		// The whole update: the store answers until WordPress is in maintenance mode, as on its own site.
		require_once ABSPATH . 'wp-admin/includes/admin.php'; require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		$calm(); $up(); $down = 'maintenance'; $asked = 0;
		set_site_transient( 'update_plugins', (object) array( 'last_checked' => time(), 'checked' => array( $plugin => '1.0.0' ), 'response' => array( $plugin => $item() ), 'no_update' => array() ) );
		$skin = new Automatic_Upgrader_Skin(); $done = ( new Plugin_Upgrader( $skin ) )->bulk_upgrade( array( $plugin ) );
		$new  = get_file_data( $path, array( 'v' => 'Version' ) )['v'];
		ok( 'outage: WordPress installs the update in maintenance mode, with the store answering 503', '2.0.0' === $new && $asked > 0 && ! empty( $done[ $plugin ] ) && ! is_wp_error( $done[ $plugin ] ) && is_plugin_active( $plugin ), array( $new, $asked, $done, $skin->get_upgrade_messages() ) );

		wp_mkdir_p( $folder ); file_put_contents( $path, $code ); file_put_contents( $folder . 'class-cielo-license-client.php', $client_file );
		array_map( 'unlink', array( $tmp . '/acme-widgets.php', $tmp . '/class-cielo-license-client.php', $zip_file ) ); rmdir( $tmp ); rmdir( dirname( $tmp ) );
		update_option( 'cls_products', $saved_products ); delete_site_transient( 'update_plugins' ); delete_transient( 'cls_release_' . md5( 'acme/notebook' ) ); $no_cache(); $calm();
		break;
	case 'turned-off':
		$told = array();
		add_filter( 'pre_http_request', function ( $pre, $args, $url ) use ( &$told ) {
			if ( '/event' !== substr( $url, -6 ) ) { return $pre; }
			$told[] = $args; return array( 'headers' => array(), 'body' => '', 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array() );
		}, 10, 3 );
		$state = function () use ( $domain ) { global $wpdb; return $wpdb->get_var( $wpdb->prepare( 'SELECT state FROM ' . CLS_Product_Terms::table() . " WHERE plugin = 'notebook' AND domain = %s", $domain ) ); };
		$c->check( true );
		deactivate_plugins( 'acme-widgets/acme-widgets.php', true );
		ok( 'client: a silent deactivation, as during an update, tells nothing', ! $told, $told );
		activate_plugin( 'acme-widgets/acme-widgets.php' );
		deactivate_plugins( 'acme-widgets/acme-widgets.php' );
		$body = $told ? json_decode( $told[0]['body'], true ) : array();
		ok( 'client: turning the plugin off tells the store once, without waiting', 1 === count( $told ) && false === $told[0]['blocking'] && 'deactivated' === $body['event'] && $domain === $body['domain'], $told );
		ok( 'client: and sends no key or email', array( 'domain', 'event', 'plugin', 'version' ) === ( ksort( $body ) ? array_keys( $body ) : 0 ), $body );
		wp_remote_post( 'http://localhost:8098/wp-json/cielo-licenses/v1/event/', array( 'headers' => array( 'Content-Type' => 'application/json' ), 'body' => $told[0]['body'] ) );
		ok( 'client: the store notes it', 'deactivated' === $state(), $state() );
		activate_plugin( 'acme-widgets/acme-widgets.php' );
		$c->check();
		ok( 'client: turned on again, the next check asks the store at once', '' === (string) $state(), $state() );
		CLS_Sites::block( $domain );
		$r = $c->activate( 'pat@example.com', $key );
		ok( 'client: a blocked site is told to contact the store', is_wp_error( $r ) && 'site_blocked' === $c->get()['status'] && false !== strpos( $r->get_error_message(), 'contact the store' ), $r );
		CLS_Sites::unblock( $domain );
		$c->deactivate();
		$told = array();
		delete_option( 'notebook_license_terms' ); delete_option( 'notebook_license_reach' );
		$c->tell( 'removed' );
		ok( 'client: a site the store never answered tells nothing', ! $told, $told );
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
  run DOM=shop.example.net STEP=key-change
  run DOM=shop.example.net STEP=no-updates
  run DOM=shop.example.net STEP=from-github
  run DOM=shop.example.net STEP=from-host
  run DOM=shop.example.net STEP=from-host BAD_SHA=1
  run DOM=shop.example.net STEP=unchecked
  run DOM=shop.example.net STEP=signed-setup
  run DOM=shop.example.net STEP=signed
  run DOM=shop.example.net STEP=outage
  run DOM=uptodate.example.org STEP=up-to-date
  run DOM=nolicense.example.org STEP=unlicensed
  run DOM=nolicense.example.org STEP=offers
  run DOM=local.test STEP=local-mode
  run DOM=terms.example.net STEP=terms
  run DOM=rehearsal.example.net STEP=rehearsal
  run DOM=library.example.net STEP=library
  run DOM=report.example.net STEP=report
  run DOM=shop.example.net STEP=grace
  run DOM=copy.example.org STEP=copy
  run DOM=shop.example.net STEP=revoked
  run DOM=claim.example.net STEP=get-license
  run DOM=off.example.net STEP=turned-off
} 2>&1 )
echo "$OUT"
echo "$(grep -c '^PASS' <<< "$OUT") passed, $(grep -c '^FAIL' <<< "$OUT") failed"
! grep -qv '^PASS' <<< "$OUT"
