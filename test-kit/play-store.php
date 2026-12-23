<?php
/**
 * Cielo License conformance test kit, part 2: a pretend store that plays every
 * license state and every outage of the integration standard (docs/STANDARD.md,
 * sections 7 and 8) against a plugin installed on a TEST site.
 *
 *     php test-kit/play-store.php --wp=/path/to/wordpress --plugin=acme-widgets --test-site
 *
 * --wp         Folder with wp-load.php.
 * --plugin     The plugin's folder in wp-content/plugins (activated if needed).
 * --test-site  Needed: this changes the plugin's saved license while it runs and,
 *              at the end, runs its uninstall.php, which may delete the plugin's data.
 * --keep-data  Skip the uninstall.php step.
 * --probes     A PHP file returning feature key => function, each saying whether that
 *              feature really works now (default <plugin>/cielo-license-probes.php).
 *
 * Nothing leaves the computer: every web request the site makes meanwhile is
 * answered here. The pretend store signs with a key made for this run, which only
 * this kit's own PHP processes trust. The plugin's saved license is put back after.
 *
 * Prints PASS, WARN or FAIL per check and exits 1 when anything fails.
 *
 * @package Cielo_License_Test_Kit
 */

// phpcs:disable -- A command-line tool, not WordPress code.
if ( 'cli' !== PHP_SAPI ) {
	exit;
}
if ( ! function_exists( 'sodium_crypto_sign_keypair' ) ) {
	fwrite( STDERR, "PHP's sodium extension is needed.\n" );
	exit( 2 );
}

if ( getenv( 'CIELO_KIT_JOB' ) ) {
	cielo_kit_child( json_decode( (string) file_get_contents( getenv( 'CIELO_KIT_JOB' ) ), true ) );
	exit;
}

$opt = getopt( '', array( 'wp:', 'plugin:', 'test-site', 'keep-data', 'probes:' ) );
if ( empty( $opt['wp'] ) || empty( $opt['plugin'] ) || ! is_readable( $opt['wp'] . '/wp-load.php' ) ) {
	fwrite( STDERR, "usage: php play-store.php --wp=<folder with wp-load.php> --plugin=<plugin folder> --test-site [--keep-data] [--probes=<file>]\n" );
	exit( 2 );
}
if ( ! isset( $opt['test-site'] ) ) {
	fwrite( STDERR, "This changes the plugin's saved license and runs its uninstall.php. Use a test site, and say so with --test-site.\n" );
	exit( 2 );
}

$pair  = sodium_crypto_sign_keypair();
$other = sodium_crypto_sign_keypair();
$moved = sodium_crypto_sign_keypair(); // The key of the server the pretend store moves to.
$base  = array(
	'wp'     => realpath( $opt['wp'] ),
	'plugin' => $opt['plugin'],
	'probes' => isset( $opt['probes'] ) ? (string) realpath( $opt['probes'] ) : '',
	'secret' => base64_encode( sodium_crypto_sign_secretkey( $pair ) ),
	'public' => base64_encode( sodium_crypto_sign_publickey( $pair ) ),
	'forged' => base64_encode( sodium_crypto_sign_secretkey( $other ) ),
	'moved'  => base64_encode( sodium_crypto_sign_secretkey( $moved ) ),
	'domain' => 'shop.example.com',
	'local'  => false,
	'store'  => array( 'down' ),
);
$fails = 0;
$total = 0;
function report( $ok, $name, $why = '' ) {
	global $fails, $total;
	$total++;
	$fails += $ok ? 0 : 1;
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $name . ( $ok || '' === $why ? '' : ': ' . $why ) . "\n";
}

/** Runs one job in its own PHP process, as one request to the site. */
function run( array $job ) {
	global $base;
	$file        = tempnam( sys_get_temp_dir(), 'cielo-kit' );
	$job         = array_merge( $base, $job );
	$job['out']  = $file . '.out';
	file_put_contents( $file, json_encode( $job ) );
	$env     = array_merge( getenv(), array( 'CIELO_KIT_JOB' => $file ) );
	$process = proc_open( array( PHP_BINARY, __FILE__ ), array( 1 => array( 'pipe', 'w' ), 2 => array( 'redirect', 1 ) ), $pipes, null, $env );
	$text    = stream_get_contents( $pipes[1] );
	fclose( $pipes[1] );
	proc_close( $process );
	$out = is_readable( $job['out'] ) ? json_decode( (string) file_get_contents( $job['out'] ), true ) : null;
	@unlink( $file );
	@unlink( $job['out'] );
	return is_array( $out ) ? $out : array( 'error' => 'the site stopped: ' . trim( substr( strip_tags( $text ), -500 ) ) );
}

$info = run( array( 'do' => 'info' ) );
if ( ! empty( $info['error'] ) ) {
	fwrite( STDERR, 'Could not start: ' . $info['error'] . "\n" );
	exit( 2 );
}
echo "{$info['name']} ({$info['product']}), SDK {$info['sdk']}, premium features: " . ( $info['features'] ? implode( ', ', $info['features'] ) : 'none' ) . "\n";
$unprobed = array_diff( $info['features'], $info['probes'] );
if ( $unprobed ) {
	echo 'WARN no probe for ' . implode( ', ', $unprobed ) . ": only the SDK's answer is checked, not what the plugin does (see README.md)\n";
}
$unknown = array_diff( $info['probes'], $info['features'] );
if ( $unknown ) {
	report( false, 'probes are for declared features', implode( ', ', $unknown ) );
}

/*
 * The states. Each: name, steps, expected (on, off, or plan: only what the plan
 * includes), and settings. A step is [what, store answers]: activate and ask call
 * the pretend store (with two or three answers: the fallback's and the first
 * address's, or the new server's, the first address's and the fallback's); age makes the saved answer older; past moves its end date to
 * yesterday; never moves the first failed call back that many days. "store" is how the store behaves while the plugin is then used.
 */
$valid   = array( 'status' => 'valid', 'expires' => 'lifetime', 'includes' => 'updates,templates,addons' );
$need    = array( 'features' => 'licensed' );
$none    = array( 'status' => 'no_license' );
$paid    = $valid + $need;
$ended   = array( 'status' => 'expired', 'expires' => gmdate( 'Y-m-d', time() - 86400 ) );
$free    = 'free' === $info['local_mode'];
// What the store adds in its signed "terms" (SDK 1.2.5): a trial running, or over.
$terms   = function ( array $more = array() ) {
	return array( 'features' => 'licensed', 'terms' => json_encode( $more + array( 'features' => 'licensed', 'ended' => 'same' ) ) );
};
$running = array( 'trial_ends' => time() + 5 * 86400 );
$over    = array( 'trial_ends' => time() - 86400 );
$closing = function ( $state, $at ) {
	return array( 'closing' => array( 'at' => time() + $at * 86400, 'state' => $state, 'text' => '' ) );
};
$new_key = sodium_crypto_sign_publickey( $moved );
$new_id  = substr( hash( 'sha256', $new_key ), 0, 16 );
$move    = array( 'successor' => array( 'at' => time() - 60, 'url' => 'https://store-three.invalid/wp-json/cielo-licenses/v1/', 'keys' => array( $new_id => base64_encode( $new_key ) ) ) );
$later   = array( 'successor' => array( 'at' => time() + 86400 ) + $move['successor'] );
$there   = array( '_sign' => 'moved', '_kid' => $new_id );
$first   = $info['features'] ? $info['features'][0] : '';
$states  = array(
	array( 'new install, no answer yet', array(), 'on' ),
	array( 'new install, store unreachable', array( array( 'ask', 'down' ) ), 'on' ),
	array( 'no license, features free', array( array( 'ask', $none ) ), 'on' ),
	array( 'no license, features need one', array( array( 'ask', $none + $need ) ), 'off' ),
	array( 'valid license, features need one', array( array( 'activate', $paid ) ), 'on' ),
	array( 'valid license on a plan without templates or add-ons', array( array( 'activate', array( 'includes' => 'updates' ) + $paid ) ), 'plan' ),
	array( 'license ended, features free', array( array( 'activate', $valid ), array( 'ask', array( 'status' => 'expired', 'expires' => gmdate( 'Y-m-d', time() - 86400 ) ) ) ), 'on' ),
	array( 'license ended, features need one', array( array( 'activate', $paid ), array( 'ask', array( 'status' => 'expired', 'expires' => gmdate( 'Y-m-d', time() - 86400 ) ) + $need ) ), 'off' ),
	array( 'license revoked, features need one', array( array( 'activate', $paid ), array( 'ask', array( 'status' => 'revoked' ) + $need ) ), 'off' ),
	array( 'store switches features to "need a license"', array( array( 'ask', $none ), array( 'ask', $none + $need ) ), 'off' ),
	array( 'store switches features back to free', array( array( 'ask', $none + $need ), array( 'ask', $none ) ), 'on' ),
	array( 'licensed, then the store can\'t be reached', array( array( 'activate', $paid ), array( 'ask', 'down' ) ), 'on' ),
	array( 'licensed, then the store answers HTTP 500', array( array( 'activate', $paid ), array( 'ask', '500' ) ), 'on' ),
	array( 'licensed, unreachable for 40 days', array( array( 'activate', $paid ), array( 'age', 40 ), array( 'ask', 'down' ) ), 'on' ),
	array( 'licensed, end date passes while unreachable', array( array( 'activate', $paid ), array( 'past' ), array( 'ask', 'down' ) ), 'off' ),
	array( 'features need a license, then the store can\'t be reached', array( array( 'ask', $none + $need ), array( 'ask', 'down' ) ), 'off' ),
	array( 'first address down, the fallback answers', array( array( 'activate', $paid, 'down' ) ), 'on' ),
	array( 'first address refuses, the fallback is not asked', array( array( 'ask', $none + $need ), array( 'activate', array( 'status' => 'invalid' ) + $need ) ), 'off', array( 'one_address' => true ) ),
	array( 'unsigned "revoked" is ignored', array( array( 'activate', $paid ), array( 'ask', array( 'status' => 'revoked', '_sign' => 'none' ) + $need ) ), 'on' ),
	array( '"revoked" signed with another key is ignored', array( array( 'activate', $paid ), array( 'ask', array( 'status' => 'revoked', '_sign' => 'forged' ) + $need ) ), 'on' ),
	array( 'forged "valid" is ignored', array( array( 'ask', $none + $need ), array( 'activate', array( '_sign' => 'forged' ) + $paid ) ), 'off' ),
	array( 'an answer for another site is ignored', array( array( 'ask', $none + $need ), array( 'activate', array( '_site' => 'other.example.com' ) + $paid ) ), 'off' ),
	array( 'an old answer sent again is ignored', array( array( 'ask', $none + $need ), array( 'activate', array( '_age' => 2 * 86400 ) + $paid ) ), 'off' ),
	array( 'the site copied to another domain', array( array( 'activate', $paid ) ), 'off', array( 'then_domain' => 'copy.example.com' ) ),
	array( 'local site that never reached the store (local_mode ' . $info['local_mode'] . ')', array( array( 'ask', 'down' ) ), $free ? 'off' : 'on', array( 'domain' => 'acme.test', 'local' => true ) ),
	array( 'free trial running', array( array( 'ask', $none + $terms( $running ) ) ), 'on' ),
	array( 'free trial running, then the store can\'t be reached', array( array( 'ask', $none + $terms( $running ) ), array( 'ask', 'down' ) ), 'on' ),
	array( 'free trial running, then an answer without its terms', array( array( 'ask', $none + $terms( $running ) ), array( 'ask', $none + $need ) ), 'on' ),
	array( 'free trial over', array( array( 'ask', $none + $terms( $over ) ) ), 'off' ),
	array( 'free trial over, the store lets the plugin keep working', array( array( 'ask', $none + $terms( $over + array( 'ended' => 'full' ) ) ) ), 'on' ),
	array( 'free trial over, the store stops the plugin', array( array( 'ask', $none + $terms( $over + array( 'ended' => 'stop' ) ) ) ), 'stop' ),
	array( 'free trial over, then a license', array( array( 'ask', $none + $terms( $over + array( 'ended' => 'stop' ) ) ), array( 'activate', $valid + $terms( $over + array( 'ended' => 'stop' ) ) ) ), 'on' ),
	array( 'license ended, the store lets the plugin keep working', array( array( 'activate', $valid + $terms() ), array( 'ask', $ended + $terms( array( 'ended' => 'full' ) ) ) ), 'on' ),
	array( 'license ended, the store stops the plugin', array( array( 'activate', $valid + $terms() ), array( 'ask', $ended + $terms( array( 'ended' => 'stop' ) ) ) ), 'stop' ),
	array( 'license ended, grace days running', array( array( 'activate', $valid + $terms() ), array( 'ask', $ended + $terms( array( 'ended' => 'stop', 'grace' => 5 ) ) ) ), 'on' ),
	array( 'license ended, grace days over', array( array( 'activate', $valid + $terms() ), array( 'ask', array( 'expires' => gmdate( 'Y-m-d', time() - 9 * 86400 ) ) + $ended + $terms( array( 'grace' => 5 ) ) ) ), 'off' ),
	array( 'no license, the store leaves one feature free', array( array( 'ask', $none + $terms( array( 'free' => array( $first ) ) ) ) ), 'first' ),
	array( 'forged free trial is ignored', array( array( 'ask', $none + $need ), array( 'ask', array( '_sign' => 'forged' ) + $none + $terms( $running ) ) ), 'off' ),
	array( 'public site that never reached the store, after 6 days', array( array( 'ask', 'down' ), array( 'never', 6 ) ), 'on' ),
	array( 'public site that never reached the store, after 8 days (features ' . $info['default'] . ')', array( array( 'ask', 'down' ), array( 'never', 8 ) ), 'licensed' === $info['default'] ? 'off' : 'on' ),
	array( 'closing announced for later, features turned off then', array( array( 'activate', $valid + $terms( $closing( 'unusable', 20 ) ) ) ), 'on' ),
	array( 'store closed, everything keeps working', array( array( 'ask', $none + $terms( $closing( 'usable', -1 ) ) ), array( 'ask', 'down' ) ), 'on' ),
	array( 'store closed, premium features off, also with a license', array( array( 'activate', $valid + $terms( $closing( 'unusable', -1 ) ) ), array( 'ask', 'down' ) ), 'stop' ),
	array( 'store closed over an ended trial', array( array( 'ask', $none + $terms( $closing( 'usable', -1 ) + $over ) ) ), 'on' ),
	array( 'store closed, an answer without terms does not open it', array( array( 'activate', $valid + $terms( $closing( 'unusable', -1 ) ) ), array( 'ask', $paid ) ), 'stop' ),
	array( 'store closed, a forged opening is ignored', array( array( 'activate', $valid + $terms( $closing( 'unusable', -1 ) ) ), array( 'ask', array( '_sign' => 'forged' ) + $valid + $terms() ) ), 'stop' ),
	array( 'store opens again', array( array( 'activate', $valid + $terms( $closing( 'unusable', -1 ) ) ), array( 'ask', $valid + $terms() ) ), 'on' ),
	array( 'store moved, the new server answers with its own key', array( array( 'ask', $none + $terms( $move ) ), array( 'activate', $there + $valid + $terms(), 'down', 'down' ) ), 'on' ),
	array( 'store moved, the new server is asked first', array( array( 'activate', $valid + $terms( $move ) ), array( 'ask', $there + $valid + $terms(), $valid, $valid ) ), 'on', array( 'one_address' => true, 'last_asked' => 'https://store-three.invalid' ) ),
	array( 'store moved, the old key no longer counts', array( array( 'activate', $valid + $terms( $move ) ), array( 'ask', 'down', array( 'status' => 'revoked' ) + $terms(), array( 'status' => 'revoked' ) + $terms() ) ), 'on' ),
	array( 'move announced for later, the new server is not asked yet', array( array( 'ask', $none + $terms( $later ) ), array( 'activate', $there + $valid + $terms(), 'down', 'down' ) ), 'off' ),
	array( 'move cancelled before its day', array( array( 'ask', $none + $terms( $later ) ), array( 'ask', $none + $terms() ) ), 'off', array( 'moves' => 0 ) ),
	array( 'local site, once the store has answered', array( array( 'ask', $none + $need ), array( 'ask', 'down' ) ), 'off', array( 'domain' => 'acme.test', 'local' => true ) ),
);

$saved = run( array( 'do' => 'save' ) );
if ( ! isset( $saved['options'] ) ) {
	fwrite( STDERR, 'Could not read the saved license: ' . ( isset( $saved['error'] ) ? $saved['error'] : '' ) . "\n" );
	exit( 2 );
}
register_shutdown_function(
	function () use ( $saved ) {
		$back = run( array( 'do' => 'restore', 'options' => $saved['options'] ) );
		if ( ! empty( $back['error'] ) ) {
			fwrite( STDERR, 'The saved license could not be put back: ' . $back['error'] . "\n" );
		}
	}
);

foreach ( $states as $state ) {
	list( $name, $steps, $expect ) = $state;
	$settings = isset( $state[3] ) ? $state[3] : array();
	$set      = run( array_merge( $settings, array( 'do' => 'set', 'steps' => $steps ) ) );
	if ( ! empty( $set['error'] ) ) {
		report( false, $name, $set['error'] );
		continue;
	}
	$why = array();
	if ( $set['slow'] ) {
		$why[] = 'a check nobody waits for may take ' . $set['slow'] . ' seconds, not 5';
	}
	if ( $set['extra'] ) {
		$why[] = 'sent more than the standard allows: ' . implode( ', ', $set['extra'] );
	}
	if ( ! empty( $settings['one_address'] ) && $set['addresses'] > 1 ) {
		$why[] = 'asked the fallback after a refusal';
	}
	if ( ! empty( $settings['last_asked'] ) && $set['first'] !== $settings['last_asked'] ) {
		$why[] = 'asked ' . $set['first'] . ' first';
	}
	if ( isset( $settings['moves'] ) && $set['moves'] !== $settings['moves'] ) {
		$why[] = 'still remembers a move';
	}
	if ( ! empty( $settings['then_domain'] ) ) {
		$settings['domain'] = $settings['then_domain'];
	}
	$use = run( array_merge( $settings, array( 'do' => 'use' ) ) );
	if ( ! empty( $use['error'] ) ) {
		report( false, $name, $use['error'] );
		continue;
	}
	if ( $use['calls_on_load'] ) {
		$why[] = 'opening a page called the license server';
	}
	if ( $use['calls_in_box'] ) {
		$why[] = 'showing the License box called the license server';
	}
	if ( $use['stopped'] !== ( 'stop' === $expect && $info['stops'] ) ) {
		$why[] = 'the SDK says the plugin ' . ( $use['stopped'] ? 'has stopped' : 'has not stopped' );
	}
	if ( $use['unlocked'] !== in_array( $expect, array( 'on', 'plan' ), true ) ) {
		$why[] = 'the SDK says features are ' . ( $use['unlocked'] ? 'on' : 'off' );
	}
	foreach ( $use['allowed'] as $key => $on ) {
		$want = 'on' === $expect || ( 'first' === $expect && $key === $first ) || ( 'plan' === $expect && ! in_array( $key, array( 'templates', 'addons' ), true ) );
		if ( $on !== $want ) {
			$why[] = "$key is " . ( $on ? 'allowed' : 'not allowed' );
		}
		if ( array_key_exists( $key, $use['probed'] ) && $use['probed'][ $key ] !== $want ) {
			$why[] = is_bool( $use['probed'][ $key ] ) ? "the plugin's $key " . ( $use['probed'][ $key ] ? 'works' : 'does not work' ) . ', it should' . ( $want ? '' : ' not' ) : "the probe for $key failed: " . $use['probed'][ $key ];
		}
	}
	$words = array( 'plan' => 'only what the plan includes', 'first' => "only $first", 'stop' => $info['stops'] ? 'the plugin stops' : 'premium features off' );
	report( ! $why, $name . ' => ' . ( isset( $words[ $expect ] ) ? $words[ $expect ] : 'premium features ' . $expect ), implode( '; ', $why ) );
}

if ( isset( $opt['keep-data'] ) ) {
	echo "WARN uninstall.php not checked (--keep-data)\n";
} else {
	$set = run( array( 'do' => 'set', 'steps' => array( array( 'activate', $paid ) ) ) );
	$end = empty( $set['error'] ) ? run( array( 'do' => 'uninstall', 'store' => array( array( 'status' => 'deactivated' ) ) ) ) : $set;
	report( empty( $end['error'] ) && $end['freed'], 'deleting the plugin frees the license on the store', isset( $end['error'] ) ? $end['error'] : 'no deactivate call from uninstall.php' );
	report( empty( $end['error'] ) && ! $end['left'], 'deleting the plugin forgets the license', isset( $end['error'] ) ? '' : 'left behind: ' . implode( ', ', $end['left'] ) );
}

echo "\n" . ( $total - $fails ) . ' passed, ' . $fails . " failed\n";
exit( $fails ? 1 : 0 );

/* ---------- Inside the site ---------- */

/** One request to the site, with the pretend store in front of the network. */
function cielo_kit_child( array $job ) {
	global $wp_filter;
	$GLOBALS['cielo_kit'] = $job + array( 'calls' => array() );
	$plugins              = $job['wp'] . '/wp-content/plugins/';
	$folder               = $plugins . $job['plugin'];
	$json                 = is_readable( $folder . '/cielo-license.json' ) ? json_decode( (string) file_get_contents( $folder . '/cielo-license.json' ), true ) : null;
	if ( ! is_array( $json ) || empty( $json['slug'] ) ) {
		cielo_kit_out( array( 'error' => "no cielo-license.json with a slug in $folder" ) );
	}
	$_SERVER['HTTP_HOST']       = $job['domain'];
	$_SERVER['REQUEST_URI']     = '/';
	$_SERVER['REQUEST_METHOD']  = 'GET';
	$_SERVER['SERVER_PROTOCOL'] = 'HTTP/1.1';
	if ( $job['local'] ) {
		$_SERVER['SERVER_ADDR'] = '127.0.0.1';
	}
	// Hooks in place before WordPress and the plugins load.
	$site = function () use ( $job ) {
		return 'https://' . $job['domain'];
	};
	foreach ( array( 'pre_option_home', 'pre_option_siteurl' ) as $hook ) {
		$wp_filter[ $hook ][10][] = array( 'function' => $site, 'accepted_args' => 0 );
	}
	$wp_filter['pre_http_request'][1][] = array( 'function' => 'cielo_kit_http', 'accepted_args' => 3 );
	// The SDK starts its clients at priority 1; before the plugin asks (2 or later), trust this run's key.
	$wp_filter['plugins_loaded'][2][] = array(
		'function'      => function () use ( $json ) {
			cielo_kit_trust( $json['slug'] );
		},
		'accepted_args' => 0,
	);
	ob_start();
	require $job['wp'] . '/wp-load.php';
	require_once ABSPATH . 'wp-admin/includes/plugin.php';
	$file = '';
	foreach ( array_keys( get_plugins( '/' . $job['plugin'] ) ) as $name ) {
		$file = $job['plugin'] . '/' . $name;
		break;
	}
	if ( 'info' === $job['do'] && '' !== $file && ! is_plugin_active( $file ) ) {
		$done = activate_plugin( $file );
		if ( is_wp_error( $done ) ) {
			cielo_kit_out( array( 'error' => 'the plugin does not activate: ' . $done->get_error_message() ) );
		}
		cielo_kit_trust( $json['slug'] );
	}
	$client = function_exists( 'cielo_license' ) ? cielo_license( $json['slug'] ) : null;
	if ( ! $client ) {
		cielo_kit_out( array( 'error' => "cielo_license( '{$json['slug']}' ) gives nothing: the plugin did not register" ) );
	}
	if ( ! function_exists( 'cielo_license_stopped' ) || ! method_exists( $client, 'stopped' ) ) {
		cielo_kit_out( array( 'error' => 'the SDK is older than 1.2.5' ) );
	}
	$args   = cielo_kit_args( $client )->getValue( $client );
	$option = $args['option'];
	$names  = array( $option, $option . '_offers', $option . '_terms', $option . '_moves', $option . '_reach' );
	$forget = function () use ( $names, $option ) {
		array_map( 'delete_option', $names );
		foreach ( array( 'cls_client_', 'cls_client_anon_' ) as $cache ) {
			delete_transient( $cache . md5( $option ) );
			delete_transient( $cache . md5( $option ) . '_last' );
		}
		wp_clear_scheduled_hook( $option . '_checkin' );
	};
	$probes = array();
	$path   = '' !== $job['probes'] ? $job['probes'] : $folder . '/cielo-license-probes.php';
	if ( is_readable( $path ) ) {
		$probes = (array) require $path;
	}

	switch ( $job['do'] ) {
		case 'info':
			cielo_kit_out(
				array(
					'name'       => $args['name'],
					'product'    => $args['product'],
					'sdk'        => $client->sdk_version(),
					'features'   => $client->premium_features(),
					'local_mode' => $args['local_mode'],
					'default'    => $args['features'],
					'stops'      => '' !== $args['closed_off'],
					'probes'     => array_keys( $probes ),
				)
			);
			break;

		case 'save':
			$options = array();
			foreach ( $names as $name ) {
				$options[ $name ] = base64_encode( serialize( get_option( $name, null ) ) );
			}
			cielo_kit_out( array( 'options' => $options ) );
			break;

		case 'restore':
			$forget();
			foreach ( $job['options'] as $name => $value ) {
				$value = unserialize( base64_decode( $value ) );
				if ( null !== $value ) {
					update_option( $name, $value, false );
				}
			}
			cielo_kit_out( array( 'ok' => true ) );
			break;

		case 'set':
			$forget();
			$GLOBALS['cielo_kit']['calls'] = array();
			$slow      = 0;
			$addresses = 0;
			foreach ( $job['steps'] as $step ) {
				$before                        = count( $GLOBALS['cielo_kit']['calls'] );
				// What the first address answers, the fallback, and the server the store moves to.
				$GLOBALS['cielo_kit']['store'] = isset( $step[3] ) ? array( $step[2], $step[3], $step[1] ) : ( isset( $step[2] ) ? array( $step[2], $step[1] ) : array( isset( $step[1] ) ? $step[1] : 'down' ) );
				if ( 'activate' === $step[0] ) {
					$client->activate( 'kit@example.com', 'CIELO-TESTKITTESTKITTEST' );
				} elseif ( 'ask' === $step[0] ) {
					delete_transient( 'cls_client_' . md5( $option ) );
					delete_transient( 'cls_client_anon_' . md5( $option ) );
					$client->check();
				} elseif ( 'never' === $step[0] ) {
					$reach = get_option( $option . '_reach' );
					update_option( $option . '_reach', array( 'failed' => $reach['failed'] - $step[1] * DAY_IN_SECONDS ) + $reach, false );
				} else {
					$license = get_option( $option );
					if ( 'age' === $step[0] ) {
						$license['ok']      -= $step[1] * DAY_IN_SECONDS;
						$license['checked'] -= $step[1] * DAY_IN_SECONDS;
					} else {
						$license['expires'] = gmdate( 'Y-m-d', time() - DAY_IN_SECONDS );
					}
					update_option( $option, $license, false );
				}
				$calls     = array_slice( $GLOBALS['cielo_kit']['calls'], $before );
				$addresses = count( array_unique( array_column( $calls, 'server' ) ) );
				foreach ( $calls as $call ) {
					$slow = 'update' === $call['action'] && $call['timeout'] > 5 ? max( $slow, $call['timeout'] ) : $slow;
				}
			}
			$sent = array();
			foreach ( $GLOBALS['cielo_kit']['calls'] as $call ) {
				$sent = array_merge( $sent, $call['fields'] );
			}
			$allowed = array( 'license_key', 'email', 'domain', 'plugin', 'version', 'network', 'mode', 'report', 'sdk', 'fresh' );
			$first   = ! empty( $calls ) ? $calls[0]['server'] : '';
			cielo_kit_out( array( 'slow' => $slow, 'addresses' => $addresses, 'first' => $first, 'moves' => count( (array) get_option( $option . '_moves', array() ) ), 'extra' => array_values( array_diff( array_unique( $sent ), $allowed ) ) ) );
			break;

		case 'use':
			$on_load = count( $GLOBALS['cielo_kit']['calls'] ); // WordPress is loaded: init and wp_loaded have run.
			$admin   = get_users( array( 'role' => 'administrator', 'number' => 1 ) );
			wp_set_current_user( $admin ? $admin[0]->ID : 0 );
			ob_start();
			$client->render_box();
			ob_end_clean();
			$in_box  = count( $GLOBALS['cielo_kit']['calls'] ) - $on_load;
			$allowed = array();
			$probed  = array();
			foreach ( $client->premium_features() as $key ) {
				$allowed[ $key ] = cielo_license_allowed( $args['product'], $key );
				if ( isset( $probes[ $key ] ) ) {
					try {
						$probed[ $key ] = (bool) call_user_func( $probes[ $key ] );
					} catch ( Throwable $e ) {
						$probed[ $key ] = $e->getMessage();
					}
				}
			}
			cielo_kit_out(
				array(
					'calls_on_load' => $on_load,
					'calls_in_box'  => $in_box,
					'unlocked'      => $client->features_unlocked(),
					'stopped'       => cielo_license_stopped( $args['product'] ),
					'allowed'       => (object) $allowed,
					'probed'        => (object) $probed,
				)
			);
			break;

		case 'uninstall':
			$GLOBALS['cielo_kit']['calls'] = array();
			if ( is_readable( $folder . '/uninstall.php' ) ) {
				define( 'WP_UNINSTALL_PLUGIN', $file );
				include $folder . '/uninstall.php';
			}
			$left = array();
			foreach ( $names as $name ) {
				if ( null !== get_option( $name, null ) ) {
					$left[] = $name;
				}
			}
			cielo_kit_out( array( 'freed' => in_array( 'deactivate', array_column( $GLOBALS['cielo_kit']['calls'], 'action' ), true ), 'left' => $left ) );
			break;
	}
}

/** Ends the request with its result, in a file so that nothing the site prints gets in the way. */
function cielo_kit_out( array $data ) {
	file_put_contents( $GLOBALS['cielo_kit']['out'], json_encode( $data ) );
	while ( ob_get_level() ) {
		ob_end_clean();
	}
	exit;
}

function cielo_kit_args( $client ) {
	$args = new ReflectionProperty( get_class( $client ), 'args' );
	if ( PHP_VERSION_ID < 80100 ) {
		$args->setAccessible( true );
	}
	return $args;
}

/** Has the plugin's client, in this process only, trust the pretend store, at two addresses. */
function cielo_kit_trust( $slug ) {
	$client = function_exists( 'cielo_license' ) ? cielo_license( $slug ) : null;
	if ( ! $client ) {
		return;
	}
	$args                  = cielo_kit_args( $client );
	$value                 = $args->getValue( $client );
	$value['public_keys']  = array( 'cielo-kit' => $GLOBALS['cielo_kit']['public'] );
	$value['servers']      = array( 'https://store-one.invalid/wp-json/cielo-licenses/v1/', 'https://store-two.invalid/wp-json/cielo-licenses/v1/' );
	$args->setValue( $client, $value );
}

/** Every web request the site makes: the pretend store answers its own, nothing else gets out. */
function cielo_kit_http( $pre, $request, $url ) {
	$kit = &$GLOBALS['cielo_kit'];
	if ( ! preg_match( '#^(https?://[^/]+)/.*cielo-licenses/v1/([a-z/\-]+)#', $url, $m ) ) {
		return new WP_Error( 'http_request_failed', 'No network during the conformance test.' );
	}
	$body           = json_decode( isset( $request['body'] ) && is_string( $request['body'] ) ? $request['body'] : '', true );
	$body           = is_array( $body ) ? $body : array();
	$kit['calls'][] = array( 'server' => $m[1], 'action' => $m[2], 'timeout' => isset( $request['timeout'] ) ? $request['timeout'] : 5, 'fields' => array_keys( $body ) );
	// One way to behave, or one for the first address and one for the second.
	$which = false !== strpos( $m[1], 'store-two' ) ? 1 : ( false !== strpos( $m[1], 'store-three' ) ? 2 : 0 );
	$how   = isset( $kit['store'][ $which ] ) ? $kit['store'][ $which ] : ( 2 === $which ? 'down' : $kit['store'][0] );
	if ( 'down' === $how ) {
		return new WP_Error( 'http_request_failed', 'Connection refused (pretend store).' );
	}
	if ( '500' === $how ) {
		return array( 'headers' => array(), 'body' => 'Internal Server Error', 'response' => array( 'code' => 500, 'message' => '' ), 'cookies' => array(), 'filename' => null );
	}
	$answer = array_filter(
		$how,
		function ( $key ) {
			return '_' !== $key[0];
		},
		ARRAY_FILTER_USE_KEY
	) + array( 'new_version' => '', 'package' => '', 'offers' => '', 'unlicensed' => 'notify', 'buy_url' => '', 'features' => 'full' );
	$site   = isset( $how['_site'] ) ? $how['_site'] : ( isset( $body['domain'] ) ? $body['domain'] : '' );
	$ts     = time() - ( isset( $how['_age'] ) ? $how['_age'] : 0 );
	$secret = base64_decode( isset( $how['_sign'] ) && in_array( $how['_sign'], array( 'forged', 'moved' ), true ) ? $kit[ $how['_sign'] ] : $kit['secret'] );
	$fields = array( 'status', 'expires', 'updates_end', 'new_version', 'package', 'package_sha256', 'includes' );
	foreach ( isset( $how['_sign'] ) && 'none' === $how['_sign'] ? array() : array( 1, 2, 3 ) as $v ) {
		if ( 3 === $v && ! isset( $answer['terms'] ) ) {
			continue; // A store from before the terms.
		}
		$lines = array( 'cls-sig-v' . $v, $m[2], $site, isset( $body['plugin'] ) ? $body['plugin'] : '' );
		$more  = array( 1 => array(), 2 => array( 'offers', 'unlicensed', 'buy_url', 'features' ), 3 => array( 'offers', 'unlicensed', 'buy_url', 'features', 'terms' ) );
		foreach ( array_merge( $fields, $more[ $v ] ) as $field ) {
			$lines[] = isset( $answer[ $field ] ) ? $answer[ $field ] : '';
		}
		$lines[] = (string) $ts;
		$signed  = array( 'v' => $v, 'alg' => 'ed25519', 'kid' => isset( $how['_kid'] ) ? $how['_kid'] : 'cielo-kit', 'site' => $site, 'ts' => $ts, 'sig' => base64_encode( sodium_crypto_sign_detached( implode( "\n", $lines ), $secret ) ) );
		$answer[ 1 === $v ? 'signature' : 'signature' . $v ] = $signed;
	}
	return array( 'headers' => array(), 'body' => json_encode( $answer ), 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => null );
}
