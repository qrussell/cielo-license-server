#!/usr/bin/env bash
# Checks the SDK (sdk/) and Licenses > Integrate against the test site. Two plugins
# ship the SDK: "Acme Widgets" (product notebook, settings from the cielo-license.json
# the Integrate page makes) and "Beta Gadgets" (product later, settings as arguments,
# with a newer copy of the SDK, which must be the one loaded).
# Run after setup-site.sh. Exits non-zero on any FAIL.
set -uo pipefail
HERE="$(cd "$(dirname "$0")" && pwd)"; REPO="$(cd "$HERE/.." && pwd)"
ROOT="${SITE_ROOT:-/tmp/cls-site}"; PLUGINS="$ROOT/site/wp-content/plugins"; URL=http://localhost:8098
A="$PLUGINS/acme-sdk"; B="$PLUGINS/beta-gadgets"
rm -rf "$A" "$B"; mkdir -p "$A" "$B"
"$REPO/bin/copy-sdk.sh" "$A/cielo-license" > /dev/null
"$REPO/bin/copy-sdk.sh" "$B/cielo-license" > /dev/null
# Beta Gadgets ships a "newer" SDK: same code, version 9.9.9, and a marker.
sed -i "s/'1\.[0-9]\.[0-9]'/'9.9.9'/g" "$B/cielo-license/cielo-license.php"
printf "\ndefine( 'CLS_TEST_SDK_FROM', 'beta-gadgets' );\n" >> "$B/cielo-license/class-cielo-license-sdk.php"
cat > "$A/acme-sdk.php" <<'PHP'
<?php
/**
 * Plugin Name: Acme Widgets (SDK)
 * Version: 1.0.0
 * Update URI: http://localhost:8098/acme-widgets
 */
require_once __DIR__ . '/cielo-license/cielo-license.php';
cielo_license_register( __FILE__ );
PHP
cat > "$A/uninstall.php" <<'PHP'
<?php
require_once __DIR__ . '/cielo-license/cielo-license.php';
cielo_license_uninstall( 'notebook' );
PHP
cat > "$B/beta-gadgets.php" <<'PHP'
<?php
/**
 * Plugin Name: Beta Gadgets
 * Version: 2.0.0
 */
require_once __DIR__ . '/cielo-license/cielo-license.php';
cielo_license_register(
	__FILE__,
	array(
		'product'      => 'later',
		'name'         => 'Beta Gadgets',
		'servers'      => array( 'http://localhost:8098/wp-json/cielo-licenses/v1/' ),
		'public_keys'  => array( 'k' => 'placeholder' ), // Replaced in the test, below.
		'license_page' => false,
	)
);
PHP
T=$(mktemp -d)/t.php
cat > "$T" <<'PHP'
<?php
$_SERVER['HTTP_HOST'] = 'localhost:8098'; $_SERVER['REQUEST_URI'] = '/';
define( 'WP_ADMIN', true );
require getenv( 'ROOT' ) . '/site/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';
require_once ABSPATH . 'wp-admin/includes/admin.php';
function ok( $n, $c, $i = '' ) { echo ( $c ? 'PASS ' : 'FAIL ' ) . $n . ( $c ? '' : ' ' . print_r( $i, true ) ) . "\n"; }
wp_set_current_user( 1 );
if ( 'setup' !== getenv( 'STEP' ) ) {
	add_filter( 'home_url', function () { return 'https://' . ( getenv( 'DOM' ) ? getenv( 'DOM' ) : 'sdk.example.net' ); } );
}
switch ( getenv( 'STEP' ) ) {
	case 'setup':
		// The JSON exactly as Licenses > Integrate hands it out.
		file_put_contents( WP_PLUGIN_DIR . '/acme-sdk/cielo-license.json', CLS_Integrate::config_json( 'notebook' ) );
		$b = file_get_contents( WP_PLUGIN_DIR . '/beta-gadgets/beta-gadgets.php' );
		file_put_contents( WP_PLUGIN_DIR . '/beta-gadgets/beta-gadgets.php', str_replace( "array( 'k' => 'placeholder' )", var_export( array( CLS_Signing::key_id() => CLS_Signing::public_key() ), true ), $b ) );
		activate_plugin( 'acme-sdk/acme-sdk.php' );
		activate_plugin( 'beta-gadgets/beta-gadgets.php' );
		$c = cls_create_license( array( 'plugin' => 'notebook', 'email' => 'sdk@example.com' ) );
		update_option( 'sdk_test_license', $c );
		$cfg = json_decode( file_get_contents( WP_PLUGIN_DIR . '/acme-sdk/cielo-license.json' ), true );
		ok( 'integrate: JSON has the product, the License API address first and the public key', 'notebook' === $cfg['slug'] && cls_api_url() === $cfg['client']['servers'][0] && array( CLS_Signing::key_id() => CLS_Signing::public_key() ) === $cfg['client']['public_keys'], $cfg );
		ok( 'integrate: get_url is the product\'s sign-up page; Get license on (free window set), Buy off (no WooCommerce product)', home_url( '/free/' ) === $cfg['client']['get_url'] && true === $cfg['client']['free_button'] && false === $cfg['client']['buy_button'], $cfg['client'] );
		$rows = CLS_Import::rows( $cfg, 'acme/notebook' );
		ok( 'integrate: Set up a product from GitHub reads the same file back to the same row', ! is_wp_error( $rows ) && 'notebook' === $rows['slug'] && 'server' === $rows['product']['updates_from'], $rows );
		// Premium features: read from the plugin's file, kept with the product, and handed out again.
		$cfg['client']['premium_features'] = array( 'Export PDF', 'templates', 'templates', 7 => array( 'x' ) );
		$cfg['client']['premium_off']      = 'PDF export is <b>hidden</b>.';
		$cfg['client']['local_mode']       = 'free';
		$rows = CLS_Import::rows( $cfg, 'acme/notebook' );
		ok( 'integrate: premium features, their "off" text and local mode are read from the file and cleaned', 'export-pdf, templates' === $rows['product']['premium_features'] && 'PDF export is hidden.' === $rows['product']['premium_off'] && 'free' === $rows['product']['local_mode'], $rows['product'] );
		$was = get_option( 'cls_products' );
		$new = $was;
		$new['notebook'] = array_merge( $new['notebook'], $rows['product'], array( 'updates_from' => $was['notebook']['updates_from'] ) );
		update_option( 'cls_products', $new );
		$again = CLS_Integrate::config( 'notebook' )['client'];
		ok( 'integrate: the next download still has them', array( 'export-pdf', 'templates' ) === $again['premium_features'] && 'PDF export is hidden.' === $again['premium_off'] && 'free' === $again['local_mode'], $again );
		update_option( 'cls_products', $was );
		$code = file_get_contents( CLS_Integrate::sdk_files()['class-cielo-license-client.php'] );
		ok( 'sdk: the loader and the client carry the same version', '' !== CLS_Integrate::sdk_version() && false !== strpos( $code, "const VERSION = '" . CLS_Integrate::sdk_version() . "'" ), CLS_Integrate::sdk_version() );
		ok( 'integrate: SDK zip has its four files', 4 === count( CLS_Integrate::sdk_files() ), CLS_Integrate::sdk_files() );
		ok( 'integrate: unknown product has no JSON', '' === CLS_Integrate::config_json( 'nope' ) );
		break;
	case 'loaded':
		global $cielo_license_sdk;
		$a = cielo_license( 'notebook' );
		$b = cielo_license( 'later' );
		ok( 'sdk: both plugins have a client', $a instanceof Cielo_License_Client && $b instanceof Cielo_License_Client );
		ok( 'sdk: the newest copy (9.9.9, Beta Gadgets) is the one loaded, once', '9.9.9' === $cielo_license_sdk['version'] && defined( 'CLS_TEST_SDK_FROM' ) && false !== strpos( ( new ReflectionClass( 'Cielo_License_SDK' ) )->getFileName(), '/beta-gadgets/' ) );
		// The client class too, unless another plugin (client_test.sh's) already loaded its own copy.
		ok( 'sdk: the client class comes from the newest copy', is_plugin_active( 'acme-widgets/acme-widgets.php' ) || false !== strpos( ( new ReflectionClass( 'Cielo_License_Client' ) )->getFileName(), '/beta-gadgets/' ) );
		ok( 'sdk: unknown product gives null', null === cielo_license( 'nope' ) );
		$links = apply_filters( 'plugin_action_links_acme-sdk/acme-sdk.php', array(), 'acme-sdk/acme-sdk.php' );
		ok( 'sdk: "Add license" link on the Plugins screen, to the License page', isset( $links['cielo-license'] ) && false !== strpos( $links['cielo-license'], 'options.php?page=notebook-license' ) && false !== strpos( $links['cielo-license'], 'Add license' ), $links );
		$links = apply_filters( 'plugin_action_links_beta-gadgets/beta-gadgets.php', array(), 'beta-gadgets/beta-gadgets.php' );
		ok( 'sdk: license_page false adds no link', ! isset( $links['cielo-license'] ), $links );
		wp_set_current_user( 0 );
		$links = apply_filters( 'plugin_action_links_acme-sdk/acme-sdk.php', array(), 'acme-sdk/acme-sdk.php' );
		ok( 'sdk: no link for someone who can\'t manage options', ! isset( $links['cielo-license'] ) );
		wp_set_current_user( 1 );
		$id  = (int) get_option( 'sdk_test_license' );
		$key = cls_license( $id )['key'];
		$r   = $a->activate( 'sdk@example.com', $key );
		ok( 'sdk: activate through the SDK client (signed answer accepted with the JSON\'s key)', ! is_wp_error( $r ) && $a->is_active(), $r );
		$links = apply_filters( 'plugin_action_links_acme-sdk/acme-sdk.php', array(), 'acme-sdk/acme-sdk.php' );
		ok( 'sdk: link reads "License" once active', false !== strpos( $links['cielo-license'], '>License<' ), $links );
		ok( 'sdk: cielo_license_allowed() says yes while features are free, and for a product that did not register', cielo_license_allowed( 'nope', 'x' ) );
		ok( 'sdk: includes() works through cielo_license()', cielo_license( 'notebook' )->includes( 'updates' ) );
		wp_cache_flush();
		ok( 'sdk: server has the site', in_array( 'sdk.example.net', cls_license( $id )['domains'], true ) );
		ok( 'sdk: settings kept for uninstall (no secret, just addresses, key, slug, file)', is_array( get_option( 'cielo_license_sdk_notebook' ) ) && WP_PLUGIN_DIR . '/acme-sdk/acme-sdk.php' === get_option( 'cielo_license_sdk_notebook' )['file'] );
		break;
	case 'page':
		global $submenu;
		do_action( 'admin_menu' );
		$found = false;
		foreach ( isset( $submenu['options.php'] ) ? $submenu['options.php'] : array() as $item ) {
			$found = $found || 'notebook-license' === $item[2];
		}
		ok( 'sdk: License page registered (hidden, under options.php)', $found, isset( $submenu['options.php'] ) ? $submenu['options.php'] : null );
		$_GET['page'] = 'notebook-license';
		ob_start();
		Cielo_License_SDK::render_page();
		$html = ob_get_clean();
		ok( 'sdk: License page shows the box with Deactivate', false !== strpos( $html, 'id="notebook_license"' ) && false !== strpos( $html, 'Deactivate on this site' ), substr( $html, 0, 400 ) );
		break;
	case 'batch':
		// Release notes and requirements as the server would read them from GitHub.
		set_transient( 'cls_release_' . md5( 'acme/notebook' ), array( 'version' => '1.1.0', 'zip' => 'https://github.com/acme/notebook/releases/download/v1.1.0/notebook.zip', 'sha256' => str_repeat( 'a', 64 ), 'notes' => "## 1.1.0\n- **New:** [docs](https://example.com/docs) <script>x</script>", 'date' => '2026-12-01', 'requires' => '6.2', 'requires_php' => '99.0', 'tested' => '6.9' ), HOUR_IN_SECONDS );
		global $wpdb;
		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '%cls_client_%'" );
		wp_cache_flush();
		$calls = array();
		$bodies = array();
		// A slow CI runner can take longer than the 5 seconds the SDK waits for a background check.
		add_filter( 'http_request_args', function ( $a, $url ) use ( &$calls, &$bodies ) { $a['timeout'] = 30; $calls[] = preg_replace( '#^.*/cielo-licenses/v1/#', '', $url ); $bodies[ end( $calls ) ] = isset( $a['body'] ) ? $a['body'] : ''; return $a; }, 10, 2 );
		$t = apply_filters( 'pre_set_site_transient_update_plugins', (object) array( 'checked' => array( 'acme-sdk/acme-sdk.php' => '1.0.0', 'beta-gadgets/beta-gadgets.php' => '2.0.0' ), 'response' => array(), 'no_update' => array() ) );
		ok( 'batch: one update-many call for both plugins, no single update calls', 1 === count( array_keys( $calls, 'update-many', true ) ) && 0 === count( array_keys( $calls, 'update', true ) ), $calls );
		ok( 'batch: both answers kept by their clients', is_array( get_transient( 'cls_client_' . md5( 'notebook_license' ) ) ) && is_array( get_transient( 'cls_client_anon_' . md5( 'later_license' ) ) ) );
		$sent = isset( $bodies['update-many'] ) ? json_decode( $bodies['update-many'], true ) : array();
		ok( 'batch: the call carries one system report for the site, and each item says whether it is licensed', isset( $sent['report']['env']['plugins'], $sent['items'][0]['licensed'] ) && 'full' === $sent['report']['level'] && $sent['report']['wp'] === get_bloginfo( 'version' ), $sent );
		$rep = cls_reports( 1, Cielo_License_SDK::client( 'notebook' )->site() );
		ok( 'batch: the store keeps the site\'s report with both products', $rep && isset( $rep[0]['products']['notebook'], $rep[0]['products']['later'] ) && ! empty( $rep[0]['env']['plugins'] ), $rep );
		ok( 'batch: each item says which SDK its plugin ships', isset( $sent['items'][1]['sdk'] ) && array( '1.', '9.9.9' ) === array( substr( $sent['items'][0]['sdk'], 0, 2 ), $sent['items'][1]['sdk'] ), $sent );
		$use = CLS_Integrate::sdk_in_use( 'later' );
		ok( 'integrate: knows the SDK versions in use', array( '2.0.0' => array( '9.9.9' => 1 ) ) === $use, $use );
		update_option( 'cielo_license_report', 'minimum' );
		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '%cls_client_%'" );
		wp_cache_flush();
		$one = Cielo_License_SDK::client( 'later' )->update_item();
		ok( 'batch: "Send only the minimum" leaves the SDK version out', $one && ! isset( $one['sdk'] ), $one );
		delete_option( 'cielo_license_report' );
		Cielo_License_SDK::ask_together();
		$item = isset( $t->response['acme-sdk/acme-sdk.php'] ) ? $t->response['acme-sdk/acme-sdk.php'] : null;
		ok( 'requirements reach WordPress\'s update list (it holds back what the site can\'t run)', $item && '99.0' === $item->requires_php && '6.2' === $item->requires && '6.9' === $item->tested, $item );
		$d = apply_filters( 'plugins_api', false, 'plugin_information', (object) array( 'slug' => 'acme-sdk' ) );
		ok( 'View details: version, requirements and the release notes from the server', is_object( $d ) && '1.1.0' === $d->version && '99.0' === $d->requires_php && false !== strpos( $d->sections['changelog'], '<strong>New:</strong>' ) && false !== strpos( $d->sections['changelog'], 'href="https://example.com/docs"' ) && false === strpos( $d->sections['changelog'], '<script' ), $d );
		ok( 'View details: other plugins untouched', false === apply_filters( 'plugins_api', false, 'plugin_information', (object) array( 'slug' => 'hello-dolly' ) ) );
		delete_transient( 'cls_release_' . md5( 'acme/notebook' ) );
		break;
	case 'staging':
		// The site was copied to copy.example.net: the saved license is for sdk.example.net.
		$a  = cielo_license( 'notebook' );
		$id = (int) get_option( 'sdk_test_license' );
		ok( 'copy: not active here', ! $a->is_active() );
		wp_set_current_user( 1 );
		ob_start();
		$a->render_box();
		$html = ob_get_clean();
		ok( 'copy: the License box offers Move and Staging', false !== strpos( $html, 'value="move"' ) && false !== strpos( $html, 'value="staging"' ), substr( $html, 0, 300 ) );
		$saved = $a->get();
		$r     = $a->activate( $saved['email'], $saved['key'], 'staging' );
		wp_cache_flush();
		ok( 'staging: active here for 14 days, the real site keeps the license', true === $r && $a->is_active() && '' !== $a->get()['staging'] && array( 'sdk.example.net' ) === cls_license( $id )['domains'], array( $r, $a->get(), cls_license( $id ) ) );
		$r = $a->activate( $saved['email'], $saved['key'], 'move' );
		wp_cache_flush();
		ok( 'move: the license is here now, the old site freed', true === $r && $a->is_active() && '' === $a->get()['staging'] && array( 'copy.example.net' ) === cls_license( $id )['domains'], array( $r, cls_license( $id ) ) );
		break;
	case 'move-back':
		$a     = cielo_license( 'notebook' );
		$saved = $a->get();
		$r     = $a->activate( $saved['email'], $saved['key'], 'move' );
		wp_cache_flush();
		ok( 'move back to the first site', true === $r && in_array( 'sdk.example.net', cls_license( (int) get_option( 'sdk_test_license' ) )['domains'], true ), $r );
		break;
	case 'uninstall':
		$id   = (int) get_option( 'sdk_test_license' );
		$told = array();
		add_filter( 'http_request_args', function ( $a, $url ) use ( &$told ) { if ( '/event' === substr( $url, -6 ) ) { $told[] = json_decode( $a['body'], true )['event']; } return $a; }, 10, 2 );
		// As WordPress runs it: the plugin's main file is not loaded, uninstall.php is.
		include WP_PLUGIN_DIR . '/acme-sdk/uninstall.php';
		wp_cache_flush();
		ok( 'sdk: uninstall frees the site on the server', ! in_array( 'sdk.example.net', cls_license( $id )['domains'], true ), cls_license( $id )['domains'] );
		ok( 'sdk: uninstall tells the store the plugin was removed', array( 'removed' ) === $told, $told );
		ok( 'sdk: uninstall forgets the saved settings', false === get_option( 'cielo_license_sdk_notebook' ) );
		break;
	case 'missing':
		// A plugin with neither cielo-license.json nor settings: licensing is off, no error.
		$r = Cielo_License_SDK::start( WP_PLUGIN_DIR . '/nothing-here/nothing.php' );
		ok( 'sdk: missing settings give no client and no error', null === $r && null === cielo_license( 'nothing' ) );
		break;
	case 'self':
		// The server updates itself through its own SDK copy, from cielocloud.org, with no License page.
		$c    = cielo_license( 'cielo-license-server' );
		$json = json_decode( file_get_contents( WP_PLUGIN_DIR . '/cielo-license-server/cielo-license.json' ), true );
		ok( 'self: the server registers its own updates', $c instanceof Cielo_License_Client );
		ok( 'self: asks cielocloud.org with its public key', 'https://cielocloud.org/wp-json/cielo-licenses/v1/' === $json['client']['servers'][0] && isset( $json['client']['public_keys']['ad7c779d16052891'] ), $json );
		ok( 'self: License link on a store that is not Cielo Cloud\'s', (bool) has_filter( 'plugin_action_links_cielo-license-server/cielo_license_server.php' ) );
		$data = get_plugin_data( WP_PLUGIN_DIR . '/cielo-license-server/cielo_license_server.php', false, false );
		ok( 'self: Update URI names cielocloud.org', 'https://cielocloud.org/cielo-license-server' === $data['UpdateURI'], $data['UpdateURI'] );
		break;
	case 'self-lock':
		// cielocloud.org has said "Need a license" for cielo-license-server, and this store has none.
		$offers = array( 'offers' => array(), 'unlicensed' => 'update', 'features' => getenv( 'FEATURES' ) );
		update_option( 'cielo_license_server_license_offers', $offers );
		$id     = cls_create_license( array( 'plugin' => 'notebook', 'email' => 'lock@example.com' ) );
		$locked = 'licensed' === getenv( 'FEATURES' ) && ! in_array( getenv( 'DOM' ), array( 'licenses.cielocloud.org', 'cielocloud.org', 'www.cielocloud.org' ), true );
		ob_start();
		CLS_Self_License::notice();
		$notice = ob_get_clean();
		$what   = getenv( 'FEATURES' ) . ' on ' . getenv( 'DOM' );
		if ( $locked ) {
			ok( "self-lock: $what makes no new license", 0 === $id && CLS_Self_License::locked(), $id );
			ok( "self-lock: $what tells the admin, with the License page", false !== strpos( $notice, 'needs a license' ) && false !== strpos( $notice, 'options.php?page=cielo-license-server-license' ), $notice );
		} else {
			ok( "self-lock: $what makes licenses as before", $id > 0 && ! CLS_Self_License::locked() && '' === $notice, $id );
		}
		if ( $id ) {
			wp_delete_post( $id, true );
		}
		delete_option( 'cielo_license_server_license_offers' );
		break;
}
PHP
run() { env ROOT="$ROOT" "$@" php "$T"; }
OUT=$( {
  run STEP=setup
  run STEP=loaded
  run STEP=page
  # Licenses > Integrate in the browser's place: admin only, both downloads.
  J=$(mktemp); D=$(mktemp -d)
  curl -s -c "$J" -b "$J" -o /dev/null "$URL/wp-login.php"
  curl -s -c "$J" -b "$J" -o /dev/null --data-urlencode log=admin --data-urlencode pwd=admin-pass-123 --data-urlencode testcookie=1 "$URL/wp-login.php"
  # The first admin page starts WooCommerce's background jobs, which can fail on a locked test database.
  curl -s -b "$J" -o /dev/null "$URL/wp-admin/"; sleep 2
  P=$(curl -s -b "$J" "$URL/wp-admin/edit.php?post_type=cielo_license&page=cls-integrate&product=notebook")
  grep -q "cielo_license_register( __FILE__ );" <<< "$P" && grep -q "cielo_license_uninstall( &#039;notebook&#039; );" <<< "$P" && grep -q "cielo_license_allowed( &#039;notebook&#039;" <<< "$P" && grep -q "test-kit/play-store.php" <<< "$P" && echo "PASS integrate: page shows the two lines and the uninstall line, premium features and the test kit" || echo "FAIL integrate: page"
  SDK=$(grep -o 'admin-post.php?action=cls_integrate_download&#038;what=sdk[^"]*' <<< "$P" | head -1 | sed 's/&#038;/\&/g')
  CFG=$(grep -o 'admin-post.php?action=cls_integrate_download&#038;what=config[^"]*' <<< "$P" | head -1 | sed 's/&#038;/\&/g')
  curl -s -b "$J" -o "$D/sdk.zip" "$URL/wp-admin/$SDK"
  ( cd "$D" && unzip -q sdk.zip ) && [ -f "$D/cielo-license/cielo-license.php" ] && [ -f "$D/cielo-license/class-cielo-license-client.php" ] && [ -f "$D/cielo-license/class-cielo-license-sdk.php" ] && echo "PASS integrate: SDK zip unzips to cielo-license/ with the loader, SDK and client" || echo "FAIL integrate: SDK zip"
  curl -s -b "$J" "$URL/wp-admin/$CFG" | python3 -c 'import json,sys; d=json.load(sys.stdin); print("PASS integrate: cielo-license.json download, with local_mode full" if d["slug"]=="notebook" and d["client"]["public_keys"] and d["client"]["local_mode"]=="full" else "FAIL integrate: json")' 2>/dev/null || echo "FAIL integrate: json download"
  curl -s -o /dev/null -w '%{http_code}' "$URL/wp-admin/$SDK" | grep -qv '^200$' && ! curl -s "$URL/wp-admin/$SDK" | grep -q '"slug"' && echo "PASS integrate: downloads refused when signed out" || echo "FAIL integrate: signed out"
  P=$(curl -s -b "$J" "$URL/wp-admin/options.php?page=notebook-license")
  grep -q '<h1>Notebook license</h1>' <<< "$P" && grep -q 'id="notebook_license"' <<< "$P" && echo "PASS sdk: License page opens from the Plugins link, titled with the plugin's name" || echo "FAIL sdk: License page over HTTP"
  P=$(curl -s -b "$J" "$URL/wp-admin/plugins.php")
  grep -q 'options.php?page=notebook-license' <<< "$P" && echo "PASS sdk: Plugins screen shows the link" || echo "FAIL sdk: Plugins screen link"
  rm -rf "$J" "$D"
  run STEP=batch
  run STEP=staging DOM=copy.example.net
  run STEP=move-back
  run STEP=uninstall
  run STEP=missing
  run STEP=self
  run STEP=self-lock FEATURES=licensed DOM=other-store.example.net
  run STEP=self-lock FEATURES=licensed DOM=licenses.cielocloud.org
  run STEP=self-lock FEATURES=licensed DOM=www.cielocloud.org
  run STEP=self-lock FEATURES=full DOM=other-store.example.net
} 2>&1 )
echo "$OUT"
echo "$(grep -c '^PASS' <<< "$OUT") passed, $(grep -c '^FAIL' <<< "$OUT") failed"
! grep -qv '^PASS' <<< "$OUT"
